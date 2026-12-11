<?php

namespace EvoSC\Classes;


use Composer\CaBundle\CaBundle;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\RequestOptions;

/**
 * Class RestClient
 *
 * REST-Client for get/post-requests.
 *
 * @see     http://docs.guzzlephp.org/en/stable/request-options.html
 *
 * @package EvoSC\Classes
 */
class RestClient
{
    /**
     * Default timeouts in seconds, used when a request does not set its own.
     */
    const DEFAULT_CONNECT_TIMEOUT = 5;
    const DEFAULT_TIMEOUT = 15;

    public static $serverName;

    /**
     * @var Client
     */
    private static Client $client;

    private static CurlMultiHandler $curl;

    /**
     * Initialize the client
     *
     * @param string $serverName
     */
    public static function init(string $serverName)
    {
        Log::info('Initializing RestClient -> ' . $serverName, isVerbose());

        self::$curl = new CurlMultiHandler();
        $handler = HandlerStack::create(self::$curl);

        self::$client = new Client([
            'handler' => $handler,
            RequestOptions::VERIFY => CaBundle::getSystemCaRootBundlePath()
        ]);
        self::$serverName = stripAll($serverName);
    }

    /**
     * Get the client-instance.
     *
     * @return Client
     */
    public static function getClient(): Client
    {
        return self::$client;
    }

    public static function curlTick()
    {
        self::$curl->tick();
    }

    /**
     * Create a get-request.
     *
     * @param string $url
     * @param array|null $options
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public static function get(string $url, ?array $options = null): \Psr\Http\Message\ResponseInterface
    {
        if(isVeryVerbose()){
            Log::write('GET: ' . $url);
        }

        return self::$client->request('GET', $url, self::addUserAgentAndDefaultTimeout($options));
    }

    /**
     * @param string $url
     * @param array|null $options
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    public static function getAsync(string $url, ?array $options = null)
    {
        if(isVeryVerbose()){
            Log::write('ASYNC GET: ' . $url);
        }

        return self::$client->getAsync($url, self::addUserAgentAndDefaultTimeout($options));
    }

    /**
     * Create a post-request.
     *
     * @param string $url
     * @param array|null $options
     * @return \Psr\Http\Message\ResponseInterface
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public static function post(string $url, ?array $options = null): \Psr\Http\Message\ResponseInterface
    {
        if(isVeryVerbose()){
            Log::write('POST: ' . $url);
        }

        return self::$client->request('POST', $url, self::addUserAgentAndDefaultTimeout($options));
    }

    /**
     * @param string $url
     * @param array|null $options
     * @return \GuzzleHttp\Promise\PromiseInterface
     */
    public static function postAsync(string $url, ?array $options = null)
    {
        if(isVeryVerbose()){
            Log::write('ASYNC POST: ' . $url);
        }

        return self::$client->postAsync($url, self::addUserAgentAndDefaultTimeout($options));
    }

    /**
     * @param array|null $options
     *
     * @return array
     */
    private static function addUserAgentAndDefaultTimeout(?array $options = null): array
    {
        if (!$options) {
            $options = [];
        }

        if (!array_key_exists('headers', $options)) {
            $options['headers'] = [];
        }

        //Guzzle waits forever by default. A request without a timeout would block the main loop (sync)
        //or never resolve (async), so always set defaults unless the caller passed its own values.
        if (!array_key_exists(RequestOptions::CONNECT_TIMEOUT, $options)) {
            $options[RequestOptions::CONNECT_TIMEOUT] = self::DEFAULT_CONNECT_TIMEOUT;
        }

        if (!array_key_exists(RequestOptions::TIMEOUT, $options)) {
            $options[RequestOptions::TIMEOUT] = self::DEFAULT_TIMEOUT;
        }

        $options[RequestOptions::VERIFY] = CaBundle::getSystemCaRootBundlePath();
        $options['headers']['User-Agent'] = sprintf('EvoSC/%s PHP/%s', getEvoSCVersion(), phpversion());

        return $options;
    }
}