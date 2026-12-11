<?php

namespace EvoSC\Modules\ServerHopper;


use EvoSC\Classes\Hook;
use EvoSC\Classes\Log;
use EvoSC\Classes\ManiaLinkEvent;
use EvoSC\Classes\Module;
use EvoSC\Classes\Template;
use EvoSC\Classes\Timer;
use EvoSC\Interfaces\ModuleInterface;
use EvoSC\Models\Player;
use Exception;
use Illuminate\Support\Collection;
use Maniaplanet\DedicatedServer\Connection;

class ServerHopper extends Module implements ModuleInterface
{
    /**
     * @var Collection
     */
    private static Collection $connections;

    /**
     * @var Collection
     */
    private static Collection $serverData;

    /**
     * @inheritDoc
     */
    public static function start(string $mode, bool $isBoot = false)
    {
        self::$connections = collect();
        self::$serverData = collect();
        self::connectToToServers();

        Hook::add('PlayerConnect', [self::class, 'showWidget']);

        ManiaLinkEvent::add('server_hopper_join', [self::class, 'mleShowJoinWindow']);

        Timer::create('refresh_server_list', [self::class, 'sendUpdatedServerInformation'], '1m', true);
    }

    /**
     * @throws \Maniaplanet\DedicatedServer\InvalidArgumentException
     */
    public static function connectToToServers()
    {
        foreach (config('server-hopper.servers') as $server) {
            $id = $server->rpc->host . ':' . $server->rpc->port;

            if (self::$connections->has($id)) {
                continue;
            }

            //Connection::factory() caches connections by host:port. Using the address of the server EvoSC controls
            //would re-authenticate EvoSC's own connection with the hopper's (lower privileged) login.
            if (self::isOwnServer($server->rpc->host, $server->rpc->port)) {
                Log::warning("ServerHopper: $id is the server EvoSC controls itself, skipping it.");
                continue;
            }

            try {
                //Short connect timeout, this runs inside the main loop
                $connection = Connection::factory($server->rpc->host, $server->rpc->port, 2, $server->rpc->login, $server->rpc->pw);
                self::$connections->put($id, $connection);
                self::updateServerInfo($connection);
            } catch (\Throwable $e) {
                Log::errorWithCause('Failed to connect to server ' . $id, $e);
                self::dropConnection($id);
            }
        }
    }

    /**
     * @param string $host
     * @param $port
     * @return bool
     */
    private static function isOwnServer(string $host, $port): bool
    {
        if ((int)$port !== (int)config('server.port')) {
            return false;
        }

        $ownHost = (string)config('server.ip');

        return $host === $ownHost || gethostbyname($host) === gethostbyname($ownHost);
    }

    /**
     * @param string $id
     */
    private static function dropConnection(string $id)
    {
        self::$connections->forget($id);

        $separator = strrpos($id, ':');
        if ($separator !== false) {
            try {
                //Removes the cached instance, so the next attempt opens a fresh socket
                Connection::delete(substr($id, 0, $separator), (int)substr($id, $separator + 1));
            } catch (\Throwable $e) {
                Log::warningWithCause("ServerHopper: failed to close connection $id", $e);
            }
        }
    }

    /**
     * @param Connection $connection
     * @throws \Maniaplanet\DedicatedServer\InvalidArgumentException
     */
    public static function updateServerInfo(Connection $connection)
    {
        $systemInfo = $connection->getSystemInfo();
        $id = $systemInfo->publishedIp . ':' . $systemInfo->port;

        if (self::$serverData->has($id)) {
            $data = self::$serverData->get($id);
        } else {
            $data = (object)[
                'login'         => $connection->getMainServerPlayerInfo()->login,
                'ip'            => $systemInfo->publishedIp,
                'port'          => $systemInfo->port,
                'player_counts' => array_fill(0, 61, 0)
            ];
        }

        $data->name = $connection->getServerName();
        $data->players = count($connection->getPlayerList());
        $data->max = $connection->getMaxPlayers()['CurrentValue'];
        $data->pw = $connection->getServerPassword() != (isManiaPlanet() ? false : 'No password');
        $data->map = $connection->getCurrentMapInfo()->name;
        $data->player_counts = array_slice($data->player_counts, 1);

        if (isManiaPlanet()) {
            $data->title = $connection->getSystemInfo()->titleId;
        }

        array_push($data->player_counts, $data->players);

        self::$serverData->put($id, $data);
    }

    /**
     * @param Player|null $player
     * @throws \EvoSC\Exceptions\InvalidArgumentException
     * @throws Exception
     */
    public static function sendUpdatedServerInformation(?Player $player = null)
    {
        //Reconnect servers that dropped out earlier
        self::connectToToServers();

        foreach (self::$connections as $id => $connection) {
            try {
                self::updateServerInfo($connection);
            } catch (\Throwable $e) {
                //One unreachable server must not break the timer (and with it the other timers)
                Log::warningWithCause("ServerHopper: failed to update $id", $e);
                self::dropConnection($id);
            }
        }

        $serversJson = self::$serverData
            ->sortByDesc('players')
            ->values()
            ->toJson();

        if ($player != null) {
            Template::show($player, 'ServerHopper.update', compact('serversJson'), false, 5);
        } else {
            Template::showAll('ServerHopper.update', compact('serversJson'));
        }
    }

    /**
     * @param Player $player
     * @throws \EvoSC\Exceptions\InvalidArgumentException
     */
    public static function showWidget(Player $player)
    {
        self::sendUpdatedServerInformation($player);
        Template::show($player, 'ServerHopper.widget');
    }

    /**
     * @param Player $player
     * @param string $serverLogin
     * @throws \EvoSC\Exceptions\InvalidArgumentException
     */
    public static function mleShowJoinWindow(Player $player, string $serverLogin)
    {
        Template::show($player, 'ServerHopper.join', [
            'server' => self::$serverData->where('login', $serverLogin)->first()
        ]);
    }
}
