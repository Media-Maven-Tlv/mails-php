<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests\Laravel;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use MediaMaven\Mails\Laravel\VerifyMailsWebhook;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class VerifyMailsWebhookTest extends TestCase
{
    /** Laravel's config repository, as far as the middleware reads it. */
    private static function config(array $values): object
    {
        return new class ($values) {
            public function __construct(private readonly array $values) {}

            public function get(string $key, mixed $default = null): mixed
            {
                return \Illuminate\Support\Arr::get($this->values, $key, $default);
            }
        };
    }

    /** @return array<string, mixed> */
    private static function server(): array
    {
        $fixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/webhook-signatures.json'), true, 512, JSON_THROW_ON_ERROR);
        return $fixture['server'];
    }

    private static function request(string $body, array $headers): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return Request::create('/webhooks/mails', 'POST', [], [], [], $server + ['CONTENT_TYPE' => 'application/json'], $body);
    }

    /** @param array<string, string> $headers */
    private static function headersAt(array $s, int $timestamp): array
    {
        return ['webhook-id' => $s['id'], 'webhook-timestamp' => (string) $timestamp, 'webhook-signature' => $s['signature']];
    }

    protected function setUp(): void
    {
        $container = new Container();
        $container->instance('config', self::config(['mails' => ['webhook_secret' => self::server()['secrets'][0]]]));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
    }

    public function testPassesAVerifiedRequestOnWithTheEventOnTheRequest(): void
    {
        $s = self::server();
        // The fixture's timestamp is in the past: a middleware with a wide tolerance accepts it.
        $middleware = new VerifyMailsWebhook(toleranceSeconds: PHP_INT_MAX);
        $seen = null;
        $response = $middleware->handle(self::request($s['body'], self::headersAt($s, $s['timestamp'])), function (Request $request) use (&$seen) {
            $seen = $request->attributes->get('mails_webhook');
            return new Response('ok');
        });
        self::assertSame('ok', $response->getContent());
        self::assertSame('email.bounced', $seen['type']);
    }

    public function testAnswers400WithTheReasonAndDoesNotCallTheApp(): void
    {
        $s = self::server();
        $called = false;
        $response = (new VerifyMailsWebhook())->handle(
            self::request($s['body'], self::headersAt($s, $s['timestamp'])),
            function () use (&$called) {
                $called = true;
                return new Response('ok');
            },
        );
        self::assertFalse($called);
        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['error' => 'timestamp_out_of_range'], json_decode((string) $response->getContent(), true));
    }

    public function testAMissingSecretIsAConfigurationErrorNotA400(): void
    {
        Container::getInstance()->instance('config', self::config(['mails' => []]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MAILS_WEBHOOK_SECRET');
        $s = self::server();
        (new VerifyMailsWebhook())->handle(self::request($s['body'], self::headersAt($s, time())), fn () => new Response('ok'));
    }
}
