<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests;

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\NativeCurlExecutor;
use MediaMaven\Mails\TransportException;
use PHPUnit\Framework\TestCase;

/** The real ext-curl path, against PHP's built-in web server on a loopback port. */
final class NativeCurlExecutorTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/echo.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::$server = is_resource($process) ? $process : null;
        for ($i = 0; $i < 50 && self::$server; $i++) {
            if (@fsockopen('127.0.0.1', self::$port) !== false) {
                return;
            }
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private function client(): MailsClient
    {
        return new MailsClient('http://127.0.0.1:' . self::$port, 'live_key', 'user@example.com');
    }

    public function testItSendsMethodHeadersAndBodyOverRealCurl(): void
    {
        $result = (new NativeCurlExecutor())->execute('POST', 'http://127.0.0.1:' . self::$port . '/v1/emails', [
            'authorization' => 'Bearer live_key',
            'idempotency-key' => 'order-42',
            'content-type' => 'application/json',
        ], '{"a":1}');

        $this->assertSame(200, $result->status);
        $this->assertSame('application/json', $result->headers['content-type']);
        $echo = json_decode($result->body, true)['echo'];
        $this->assertSame(['method' => 'POST', 'uri' => '/v1/emails', 'authorization' => 'Bearer live_key', 'idempotencyKey' => 'order-42', 'body' => '{"a":1}'], $echo);
    }

    public function testClientRoundTripBuildsTheQueryString(): void
    {
        $page = $this->client()->listMessages(['status' => 'sent', 'limit' => 10]);

        $this->assertSame([], $page['data']);
        $this->assertNull($page['nextCursor']);
    }

    public function testAnErrorStatusAndItsHeadersReachTheException(): void
    {
        try {
            $this->client()->get('limited');
            $this->fail('Expected a MailsApiException.');
        } catch (MailsApiException $e) {
            $this->assertSame('rate_limited', $e->errorCode);
            $this->assertSame(429, $e->httpStatus);
            $this->assertSame('req_live', $e->requestId);
            $this->assertSame(7, $e->retryAfterSeconds);
            $this->assertTrue($e->retryable);
        }
    }

    public function testAClosedPortIsATransportExceptionWithTheCurlErrno(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) parse_url('tcp://' . stream_socket_get_name($socket, false), PHP_URL_PORT);
        fclose($socket);

        try {
            (new NativeCurlExecutor(connectTimeoutSeconds: 2, timeoutSeconds: 2))->execute('GET', "http://127.0.0.1:$port/", [], null);
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertSame(CURLE_COULDNT_CONNECT, $e->curlErrno);
        }

        $this->expectException(MailsApiException::class);
        (new MailsClient("http://127.0.0.1:$port", 'k'))->listDomains();
    }
}
