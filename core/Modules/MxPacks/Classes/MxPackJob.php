<?php


namespace EvoSC\Modules\MxPacks\Classes;

use EvoSC\Classes\Exchange;
use EvoSC\Classes\File;
use EvoSC\Classes\Hook;
use EvoSC\Classes\Log;
use EvoSC\Classes\RestClient;
use EvoSC\Classes\Server;
use EvoSC\Classes\Template;
use EvoSC\Controllers\MapController;
use EvoSC\Controllers\MatchSettingsController;
use EvoSC\Models\Map;
use EvoSC\Models\Player;
use EvoSC\Modules\MxPacks\MxPacks;
use Exception;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7;
use Psr\Http\Message\ResponseInterface;

class MxPackJob
{
    private int $id;
    private string $name;
    private string $path;
    private string $packsDir;
    private $info;
    private $tracks;
    private string $secret;
    private bool $finished = false;

    /**
     * @var Player
     */
    private Player $issuer;

    public function __construct(Player $player, int $packId, string $secret)
    {
        infoMessage('Downloading map pack ', secondary($packId), ' from Exchange.')->sendAdmin();

        $this->packsDir = MapController::getMapsPath('MXPacks');

        if (!is_dir($this->packsDir)) {
            mkdir($this->packsDir);
        }

        $this->info = MxPacks::getPackInfo($packId, $secret);
        $this->tracks = MxPacks::getPackMapInfos($packId, $secret);
        $this->name = $this->info->ID;
        $this->path = "MXPacks" . DIRECTORY_SEPARATOR . $this->name . DIRECTORY_SEPARATOR;
        $this->issuer = $player;
        $this->id = $packId;
        $this->secret = $secret;

        try {
            $this->loadFiles();
        } catch (Exception $e) {
            $this->finished = true;
            Log::errorWithCause('Failed to download map pack', $e);
            warningMessage('Failed to download map pack: ', secondary($e->getMessage()))->send($player);
        }
    }

    private function updateStatus(array $info)
    {
        Template::show($this->issuer, 'MxPacks.update', [
            'info' => json_encode((object)$info)
        ]);
    }

    /**
     * @throws Exception
     */
    private function loadFiles()
    {
        $this->updateStatus([
            'packId'   => $this->id,
            'total'    => $this->info->TrackCount,
            'current'  => 0,
            'message'  => 'Downloading map pack...',
            'finished' => false
        ]);

        $this->downloadFiles();
    }

    /**
     * Downloads all maps of the pack asynchronously (max. 4 at a time), so the main loop keeps running.
     * The downloads are driven by RestClient::curlTick() in the main loop; addFiles() runs once all are done.
     */
    private function downloadFiles()
    {
        $url = isManiaPlanet() ? Exchange::MANIAPLANET_MX_URL : Exchange::TRACKMANIA_MX_URL;
        $tracks = array_values((array)$this->tracks);
        $files = array();

        $requests = function () use ($url, $tracks) {
            foreach ($tracks as $i => $track) {
                yield $i => function () use ($url, $track) {
                    return RestClient::getAsync($url . '/tracks/download/' . $track->TrackID);
                };
            }
        };

        $pool = new Pool(RestClient::getClient(), $requests(), [
            'concurrency' => 4,
            'fulfilled'   => function (ResponseInterface $download, $i) use ($tracks, &$files) {
                $track = $tracks[$i];

                try {
                    $files[$i] = $this->saveDownloadedMap($track, $download);
                } catch (\Throwable $ex) {
                    Log::errorWithCause("Failed to save map $track->TrackID", $ex);
                }
            },
            'rejected'    => function ($reason, $i) use ($tracks) {
                $trackId = $tracks[$i]->TrackID ?? $i;
                if ($reason instanceof \Throwable) {
                    Log::errorWithCause("Download $trackId failed", $reason);
                } else {
                    Log::error("Download $trackId failed");
                }
            },
        ]);

        $pool->promise()->then(function () use (&$files) {
            try {
                ksort($files);
                $this->addFiles($files);
            } catch (\Throwable $e) {
                Log::errorWithCause('Failed to add map pack', $e);
                warningMessage('Failed to add map pack: ', secondary($e->getMessage()))->send($this->issuer);
            } finally {
                $this->finished = true;
            }
        }, function ($reason) {
            $this->finished = true;
            if ($reason instanceof \Throwable) {
                Log::errorWithCause('Failed to download map pack', $reason);
            }
        });
    }

    /**
     * @param $track
     * @param ResponseInterface $download
     * @return object
     * @throws Exception
     */
    private function saveDownloadedMap($track, ResponseInterface $download)
    {
        if ($download->getStatusCode() != 200) {
            throw new Exception("Download $track->TrackID failed: " . $download->getReasonPhrase());
        }

        Log::write("Request $track->TrackID finished.", true);

        if (($download->getHeader('Content-Type')[0] ?? '') != 'application/x-gbx') {
            throw new Exception('File is not a valid GBX.');
        }

        //Never trust the file name sent by the server: no directories, only safe characters
        $parsedHeader = Psr7\Header::parse($download->getHeader('content-disposition'));
        $headerFilename = basename(str_replace('\\', '/', (string)($parsedHeader[0]['filename'] ?? '')));
        $headerFilename = preg_replace('/[^a-zA-Z0-9\-\._]/', '_', str_replace(' ', '_', $headerFilename));
        $headerFilename = ltrim($headerFilename, '.');

        if ($headerFilename == '') {
            $filename = $this->path . $track->TrackID . '.Map.Gbx';
        } else {
            $filename = $this->path . $track->TrackID . "_$headerFilename";
        }

        Log::write('Saving map as ' . MapController::getMapsPath($filename), true);
        File::put(MapController::getMapsPath($filename), $download->getBody()->getContents());

        if (!File::exists(MapController::getMapsPath($filename))) {
            throw new Exception('Map download failed, map does not exist.');
        }

        return (object)array("filename" => $filename, "mxid" => $track->TrackID);
    }

    /**
     * @return bool
     */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    /**
     * @param array $files
     */
    private function addFiles(array $files)
    {
        $mapInfos = collect(MxPacks::getPackMapInfos($this->id, $this->secret))
            ->keyBy('GbxMapName');

        foreach ($files as $i => $value) {
            $name = basename($value->filename);
            $mx_id = $value->mxid;
            $filename = 'MXPacks' . DIRECTORY_SEPARATOR . $this->name . DIRECTORY_SEPARATOR . $name;

            $gbx = MapController::getGbxInformation($filename, false);
            $uid = $gbx->MapUid;
            $authorLogin = $gbx->AuthorLogin;

            $this->updateStatus([
                'packId'   => $this->id,
                'total'    => $this->info->TrackCount,
                'current'  => $i + 1,
                'message'  => 'Adding ' . stripAll($gbx->Name),
                'finished' => false
            ]);

            if (!Map::whereUid($uid)->exists()) {
                $exchangeMapInfo = $mapInfos->get($gbx->Name);
                $authorName = $exchangeMapInfo->Username ?? $gbx->AuthorLogin;

                if (Player::whereLogin($authorLogin)->exists()) {
                    $authorId = Player::find($authorLogin)->id;
                } else {
                    $authorId = Player::insertGetId([
                        'NickName' => $authorName,
                        'Login'    => $authorLogin
                    ]);
                }

                Map::create([
                    'uid'         => $uid,
                    'filename'    => $filename,
                    'folder'      => 'MXPacks'.DIRECTORY_SEPARATOR. $this->name,
                    'author'      => $authorId,
                    'mx_id'       => $mx_id,
                    'enabled'     => 1,
                    'cooldown'    => 999,
                    'name'        => $gbx->Name,
                    'environment' => $gbx->Environment,
                    'title_id'    => $gbx->TitleId
                ]);
            }

            $map = Map::whereUid($uid)->first();

            $map->update([
                'enabled' => 1
            ]);

            MatchSettingsController::addMapToCurrentMatchSettings($filename, $map->uid);

            try {
                Server::addMap($filename);
            } catch (Exception $e) {
                Log::errorWithCause("Failed to add map $filename", $e);
            }
        }

        Hook::fire('MapPoolUpdated');
        $url = isManiaPlanet() ? Exchange::MANIAPLANET_MX_URL : Exchange::TRACKMANIA_MX_URL;

        $this->updateStatus([
            'packId'   => $this->id,
            'total'    => $this->info->TrackCount,
            'current'  => $this->info->TrackCount,
            'message'  => 'Map pack added',
            'finished' => true
        ]);

        infoMessage($this->issuer, ' added map-pack ',
            '$l[' . $url . '/mappack/view/' . $this->id . ']' . secondary($this->info->Name),
            '$l from Exchange.')->sendAll();
    }
}
