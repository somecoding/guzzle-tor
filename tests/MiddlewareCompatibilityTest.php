<?php

namespace GuzzleTor\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleTor\Middleware;
use GuzzleTor\TorNewIdentityException;
use PHPUnit\Framework\TestCase;

class MiddlewareCompatibilityTest extends TestCase
{
    public function testAsyncRequestPreservesResponseAndProxyDefaults()
    {
        $response = new Response(201, [], 'response body');
        $mock = new MockHandler([$response]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $client->getConfig('handler')->push(Middleware::tor('localhost:9150'));

        $promise = $client->getAsync('http://example.onion/');

        $this->assertInstanceOf(PromiseInterface::class, $promise);
        $this->assertSame($response, $promise->wait());
        $this->assertSame('localhost:9150', $mock->getLastOptions()['proxy']);
        $this->assertSame(CURLPROXY_SOCKS5_HOSTNAME, $mock->getLastOptions()['curl'][CURLOPT_PROXYTYPE]);
    }

    public function testRequestOptionsOverrideDefaults()
    {
        $mock = new MockHandler([new Response()]);
        $handler = Middleware::tor()($mock);
        $handler(new Request('GET', 'http://example.onion/'), [
            'proxy' => 'localhost:1080',
            'curl' => [CURLOPT_PROXYTYPE => CURLPROXY_SOCKS5, CURLOPT_CONNECTTIMEOUT => 2],
            'custom_option' => 'preserved'
        ])->wait();

        $this->assertSame('localhost:1080', $mock->getLastOptions()['proxy']);
        $this->assertSame(CURLPROXY_SOCKS5, $mock->getLastOptions()['curl'][CURLOPT_PROXYTYPE]);
        $this->assertSame(2, $mock->getLastOptions()['curl'][CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame('preserved', $mock->getLastOptions()['custom_option']);
    }

    public function testIdentityFailureIsIgnoredByDefault()
    {
        $response = new Response();
        $mock = new MockHandler([$response]);
        $handler = Middleware::tor('localhost:9050', '127.0.0.1:0')($mock);

        $this->assertSame($response, $handler(new Request('GET', 'http://example.onion/'), [
            'tor_new_identity' => true,
            'tor_new_identity_timeout' => 1
        ])->wait());
    }

    public function testIdentityFailureCanBeRethrown()
    {
        $mock = new MockHandler([new Response()]);
        $handler = Middleware::tor('localhost:9050', '127.0.0.1:0')($mock);
        $this->expectException(TorNewIdentityException::class);

        $handler(new Request('GET', 'http://example.onion/'), [
            'tor_new_identity' => true,
            'tor_new_identity_timeout' => 1,
            'tor_new_identity_exception' => true
        ]);
    }

    public function testTransportFailureRemainsRejected()
    {
        $request = new Request('GET', 'http://example.onion/');
        $exception = new ConnectException('Connection failed', $request);
        $mock = new MockHandler([$exception]);
        $handler = Middleware::tor()($mock);
        $this->expectExceptionObject($exception);

        $handler($request, [])->wait();
    }

    /**
     * @dataProvider controlResponses
     */
    public function testControlProtocol($authenticate, $newIdentity, $error)
    {
        $script = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0');
echo stream_socket_get_name($server, false) . "\n";
flush();
$socket = stream_socket_accept($server, 5);
if (!$socket) {
    exit(1);
}
stream_set_timeout($socket, 5);
$commands = [fgets($socket)];
fwrite($socket, $argv[1] . "\r\n");
if ($argv[1] === '250 OK') {
    $commands[] = fgets($socket);
    fwrite($socket, $argv[2] . "\r\n");
}
fclose($socket);
fclose($server);
echo json_encode($commands);
PHP;
        $process = proc_open([PHP_BINARY, '-r', $script, $authenticate, $newIdentity], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w']
        ], $pipes);

        try {
            $control = trim(fgets($pipes[1]));
            $response = new Response();
            $mock = new MockHandler([$response]);
            $handler = Middleware::tor('localhost:9050', $control)($mock);
            $request = new Request('GET', 'http://example.onion/');

            try {
                $result = $handler($request, [
                    'tor_new_identity' => true,
                    'tor_control_password' => 'secret',
                    'tor_new_identity_exception' => true
                ])->wait();
                $this->assertNull($error);
                $this->assertSame($response, $result);
            } catch (TorNewIdentityException $exception) {
                $this->assertNotNull($error);
                $this->assertStringContainsString($error, $exception->getMessage());
                $this->assertSame($request, $exception->getRequest());
                $this->assertSame(1, count($mock));
            }

            $commands = ["AUTHENTICATE \"secret\"\r\n"];
            if ($authenticate === '250 OK') {
                $commands[] = "signal NEWNYM\r\n";
            }
            $this->assertSame($commands, json_decode(stream_get_contents($pipes[1]), true));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }

    public static function controlResponses()
    {
        return [
            ['250 OK', '250 OK', null],
            ['515 Authentication failed', '250 OK', 'Could not authenticate'],
            ['250 OK', '552 Unrecognized signal', 'Could not get new identity']
        ];
    }
}