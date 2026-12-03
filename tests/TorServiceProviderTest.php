<?php

namespace GuzzleTor\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use GuzzleTor\TorServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;

class TorServiceProviderTest extends TestCase
{
    public function testPublishesConfigurationAndDeclaresAutoDiscovery()
    {
        $application = new Application(dirname(__DIR__));
        $application->instance('config', new Repository());
        $application->useConfigPath(dirname(__DIR__) . '/config');
        $provider = new TorServiceProvider($application);
        $provider->boot();

        $this->assertSame([
            dirname(__DIR__) . '/src/../config/guzzle-tor.php' =>
                dirname(__DIR__) . '/config/guzzle-tor.php'
        ], TorServiceProvider::pathsToPublish(TorServiceProvider::class, 'guzzle-tor-config'));
        $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
        $this->assertContains(TorServiceProvider::class, $composer['extra']['laravel']['providers']);
    }

    public function testUsesPackageDefaultsWhenNoConfigIsProvided()
    {
        $application = new Application(dirname(__DIR__));
        $application->instance('config', new Repository());

        $provider = new TorServiceProvider($application);
        $provider->register();
        $client = $application->make('guzzle-tor.client');

        $mock = new MockHandler([new Response(200)]);
        $client->getConfig('handler')->setHandler($mock);
        $client->get('http://example.onion/');

        $this->assertSame('127.0.0.1:9050', $mock->getLastOptions()['proxy']);
        $this->assertSame(
            CURLPROXY_SOCKS5_HOSTNAME,
            $mock->getLastOptions()['curl'][CURLOPT_PROXYTYPE]
        );
    }

    public function testRegistersConfiguredSingletonClientWithTorMiddleware()
    {
        $application = new Application(dirname(__DIR__));
        $application->instance('config', new Repository([
            'guzzle-tor' => [
                'proxy' => '127.0.0.1:9150',
                'tor_control' => '127.0.0.1:9151',
                'client' => ['timeout' => 4]
            ]
        ]));
        $existingClient = new Client();
        $application->instance(Client::class, $existingClient);

        $provider = new TorServiceProvider($application);
        $provider->register();

        $client = $application->make('guzzle-tor.client');
        $this->assertSame($client, $application->make('guzzle-tor.client'));
        $this->assertSame($existingClient, $application->make(Client::class));
        $this->assertSame(4, $client->getConfig('timeout'));

        $mock = new MockHandler([new Response(200), new Response(200)]);
        $client->getConfig('handler')->setHandler($mock);

        $client->get('http://example.onion/');
        $this->assertSame('127.0.0.1:9150', $mock->getLastOptions()['proxy']);
        $this->assertSame(
            CURLPROXY_SOCKS5_HOSTNAME,
            $mock->getLastOptions()['curl'][CURLOPT_PROXYTYPE]
        );

        $client->get('http://example.onion/', [
            'proxy' => 'localhost:1080',
            'curl' => [CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5]
        ]);
        $this->assertSame('localhost:1080', $mock->getLastOptions()['proxy']);
        $this->assertSame(CURLPROXY_SOCKS5, $mock->getLastOptions()['curl'][CURLOPT_PROXYTYPE]);
    }
}