<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests;

use MediaMaven\Mails\CurlResponse;
use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailsClientTest extends TestCase
{
    private const EMAIL = [
        'to' => ['user@example.com'],
        'replyTo' => ['user@example.com'],
        'subject' => 'Hello',
        'text' => 'Hi',
        'headers' => ['List-Unsubscribe' => '<https://x.test/u>'],
        'tags' => ['campaignId' => 'welcome'],
        'attachments' => [['filename' => 'a.pdf', 'content' => 'JVBERi0=', 'contentType' => 'application/pdf']],
    ];

    private function client(FakeExecutor $executor, ?string $from = 'Acme <user@example.com>', string $url = 'https://mails.test', ?string $sender = null): MailsClient
    {
        return new MailsClient($url, 'mmail_live_key', $from, $executor, $sender);
    }

    // send

    public function testSendPostsSnakeCaseJsonWithBearerKeyAndReturnsTheResult(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);

        $result = $this->client($executor)->send(self::EMAIL);

        $this->assertSame(['id' => 'msg_1', 'status' => 'queued'], $result);
        $request = $executor->last();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://mails.test/v1/emails', $request['url']);
        $this->assertSame('Bearer mmail_live_key', $request['headers']['authorization']);
        $this->assertSame('application/json', $request['headers']['content-type']);
        $this->assertSame([
            'to' => ['user@example.com'],
            'subject' => 'Hello',
            'text' => 'Hi',
            'headers' => ['List-Unsubscribe' => '<https://x.test/u>'],
            'tags' => ['campaignId' => 'welcome'], // sender data: keys are not rewritten
            'from' => 'Acme <user@example.com>',
            'reply_to' => ['user@example.com'],
            'attachments' => [['filename' => 'a.pdf', 'content' => 'JVBERi0=', 'content_type' => 'application/pdf']],
        ], $executor->lastJson());
    }

    public function testSendOmitsFromWhenNeitherGivenNorConfigured(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->client($executor, from: null)->send(['to' => ['user@example.com'], 'subject' => 's']);
        $this->assertSame(['to' => ['user@example.com'], 'subject' => 's'], $executor->lastJson());
    }

    public function testEmptyHeadersAndTagsAreLeftOutSoTheyNeverEncodeAsJsonLists(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->client($executor, from: null)->send(['to' => ['user@example.com'], 'subject' => 's', 'headers' => [], 'tags' => []]);
        $this->assertSame(['to' => ['user@example.com'], 'subject' => 's'], $executor->lastJson());
    }

    public function testSendPrefersAnExplicitFromOverTheConfiguredDefault(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->client($executor)->send([...self::EMAIL, 'from' => 'Other <user@example.com>']);
        $this->assertSame('Other <user@example.com>', $executor->lastJson()['from']);
    }

    public function testSendSendsTheIdempotencyHeaderOnlyWhenGivenAKey(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $client = $this->client($executor);

        $client->send(self::EMAIL);
        $this->assertArrayNotHasKey('idempotency-key', $executor->last()['headers']);

        $client->send(self::EMAIL, 'order-42');
        $this->assertSame('order-42', $executor->last()['headers']['idempotency-key']);
    }

    public function testTrailingSlashesOnTheApiUrlAreIgnored(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'sent']);
        $this->client($executor, url: 'https://mails.test//')->send(self::EMAIL);
        $this->assertSame('https://mails.test/v1/emails', $executor->last()['url']);
    }

    // sendBatch

    public function testSendBatchPostsAnArrayWithTheDefaultFromAndReturnsMixedResultsInOrderWithoutThrowing(): void
    {
        $results = [
            ['id' => 'msg_1', 'status' => 'queued'],
            ['error' => ['code' => 'validation_error', 'message' => 'to.0: Must be an email address.']],
        ];
        $executor = FakeExecutor::replying(['results' => $results]);

        $out = $this->client($executor)->sendBatch([self::EMAIL, [...self::EMAIL, 'to' => ['bad']]], 'batch-1');

        $this->assertSame($results, $out);
        $request = $executor->last();
        $this->assertSame('https://mails.test/v1/emails/batch', $request['url']);
        $this->assertSame('batch-1', $request['headers']['idempotency-key']);
        $body = $executor->lastJson();
        $this->assertCount(2, $body);
        $this->assertSame('Acme <user@example.com>', $body[1]['from']);
        $this->assertSame(['bad'], $body[1]['to']);
        $this->assertSame(['user@example.com'], $body[1]['reply_to']);
    }

    // get

    public function testGetConvertsAMessageAndItsEventsToCamelCase(): void
    {
        $executor = FakeExecutor::replying([
            'id' => 'msg 1',
            'from' => 'user@example.com',
            'to' => ['user@example.com'],
            'cc' => [],
            'bcc' => [],
            'subject' => 'Hello',
            'status' => 'delivered',
            'source' => 'api',
            'smtp_connection_id' => null,
            'recipient_count' => 1,
            'attachment_count' => 0,
            'tags' => ['campaign_id' => 'welcome'],
            'created_at' => '2026-10-22T08:00:00.000Z',
            'last_event_at' => '2026-10-22T08:00:03.000Z',
            'failure_reason' => null,
            'events' => [['type' => 'delivery', 'recipients' => ['user@example.com'], 'occurred_at' => '2026-10-22T08:00:03.000Z', 'reason_key' => null, 'detail' => ['smtp_response' => '250 ok']]],
        ]);

        $message = $this->client($executor)->get('msg 1');

        $this->assertSame('GET', $executor->last()['method']);
        $this->assertSame('https://mails.test/v1/emails/msg%201', $executor->last()['url']);
        $this->assertNull($executor->last()['body']);
        $this->assertArrayNotHasKey('content-type', $executor->last()['headers']);
        $this->assertSame([
            'id' => 'msg 1',
            'from' => 'user@example.com',
            'to' => ['user@example.com'],
            'cc' => [],
            'bcc' => [],
            'subject' => 'Hello',
            'status' => 'delivered',
            'source' => 'api',
            'smtpConnectionId' => null,
            'recipientCount' => 1,
            'attachmentCount' => 0,
            'tags' => ['campaign_id' => 'welcome'],
            'createdAt' => '2026-10-22T08:00:00.000Z',
            'lastEventAt' => '2026-10-22T08:00:03.000Z',
            'failureReason' => null,
            'events' => [['type' => 'delivery', 'recipients' => ['user@example.com'], 'occurredAt' => '2026-10-22T08:00:03.000Z', 'reasonKey' => null, 'detail' => ['smtp_response' => '250 ok']]],
        ], $message);
    }

    // sender profiles

    public function testTheDefaultSenderIsSentInsteadOfTheDefaultFromWhenTheEmailNamesNeither(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);

        $this->client($executor, sender: 'orders')->send(['to' => ['user@example.com'], 'subject' => 's']);

        $body = $executor->lastJson();
        $this->assertSame('orders', $body['sender']);
        $this->assertArrayNotHasKey('from', $body);
    }

    public function testAnExplicitFromOrSenderInTheEmailBeatsTheDefaultSender(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $client = $this->client($executor, sender: 'orders');

        $client->send(['to' => ['user@example.com'], 'subject' => 's', 'from' => 'Other <user@example.com>']);
        $this->assertSame('Other <user@example.com>', $executor->lastJson()['from']);
        $this->assertArrayNotHasKey('sender', $executor->lastJson());

        $client->send(['to' => ['user@example.com'], 'subject' => 's', 'sender' => 'billing']);
        $this->assertSame('billing', $executor->lastJson()['sender']);
        $this->assertArrayNotHasKey('from', $executor->lastJson());
    }

    public function testItReadsTheDefaultSenderFromTheEnvironment(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->withEnv(['MAILS_API_URL' => 'https://env.test', 'MAILS_API_KEY' => 'env_key', 'MAILS_FROM' => 'user@example.com', 'MAILS_SENDER' => 'orders'], function () use ($executor): void {
            (new MailsClient(executor: $executor))->send(['to' => ['user@example.com'], 'subject' => 's']);
        });

        $this->assertSame('orders', $executor->lastJson()['sender']);
        $this->assertArrayNotHasKey('from', $executor->lastJson());
    }

    public function testListSendersUnwrapsDataAndConvertsToCamelCase(): void
    {
        $executor = FakeExecutor::replying(['data' => [
            ['key' => 'orders', 'address' => 'orders@example.co.il', 'display_name' => 'Orders', 'reply_to' => null, 'domain' => 'example.co.il'],
        ]]);

        $senders = $this->client($executor)->listSenders();

        $this->assertSame([
            ['key' => 'orders', 'address' => 'orders@example.co.il', 'displayName' => 'Orders', 'replyTo' => null, 'domain' => 'example.co.il'],
        ], $senders);
        $this->assertSame('https://mails.test/v1/senders', $executor->last()['url']);
    }

    // listDomains

    public function testListDomainsUnwrapsDataAndConvertsToCamelCase(): void
    {
        $executor = FakeExecutor::replying(['data' => [
            ['id' => 'dom_1', 'name' => 'example.co.il', 'status' => 'verified', 'verified_at' => '2026-10-22T08:10:00.000Z', 'records_found' => 6, 'records_total' => 6],
        ]]);

        $domains = $this->client($executor)->listDomains();

        $this->assertSame([
            ['id' => 'dom_1', 'name' => 'example.co.il', 'status' => 'verified', 'verifiedAt' => '2026-10-22T08:10:00.000Z', 'recordsFound' => 6, 'recordsTotal' => 6],
        ], $domains);
        $this->assertSame('https://mails.test/v1/domains', $executor->last()['url']);
    }

    // listMessages

    private function listItem(): array
    {
        return [
            'id' => 'msg_1', 'from' => 'user@example.com', 'to' => ['user@example.com'], 'cc' => [], 'bcc' => [], 'subject' => 'Hello',
            'status' => 'sent', 'source' => 'api', 'smtp_connection_id' => null, 'recipient_count' => 1, 'attachment_count' => 0,
            'tags' => [], 'created_at' => '2026-10-22T08:00:00.000Z', 'last_event_at' => null, 'failure_reason' => null,
        ];
    }

    public function testListMessagesSendsOnlyTheGivenFiltersAsAQueryString(): void
    {
        $executor = FakeExecutor::replying(['data' => [], 'next_cursor' => null]);

        $this->client($executor)->listMessages(['from' => 'Acme <user@example.com>', 'status' => 'bounced', 'limit' => 25, 'cursor' => null]);

        $this->assertSame('GET', $executor->last()['method']);
        $url = $executor->last()['url'];
        $this->assertStringStartsWith('https://mails.test/v1/emails?', $url);
        parse_str(substr($url, strlen('https://mails.test/v1/emails?')), $query);
        $this->assertSame(['from' => 'Acme <user@example.com>', 'status' => 'bounced', 'limit' => '25'], $query);
    }

    public function testListMessagesWithNoFiltersSendsNoQueryString(): void
    {
        $executor = FakeExecutor::replying(['data' => [], 'next_cursor' => null]);
        $this->client($executor)->listMessages();
        $this->assertSame('https://mails.test/v1/emails', $executor->last()['url']);
    }

    public function testListMessagesReturnsCamelCasedDataAndNextCursor(): void
    {
        $executor = FakeExecutor::replying(['data' => [$this->listItem()], 'next_cursor' => 'abc']);

        $page = $this->client($executor)->listMessages(['domain' => 'example.co.il']);

        $this->assertSame('abc', $page['nextCursor']);
        $this->assertCount(1, $page['data']);
        $this->assertSame('msg_1', $page['data'][0]['id']);
        $this->assertSame(1, $page['data'][0]['recipientCount']);
        $this->assertNull($page['data'][0]['lastEventAt']);
        $this->assertArrayNotHasKey('events', $page['data'][0]);
        $this->assertSame(['data', 'nextCursor'], array_keys($page));
    }

    public function testListMessagesRejectsAnUnknownFilter(): void
    {
        $executor = FakeExecutor::replying(['data' => [], 'next_cursor' => null]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown filter "sttaus"');
        try {
            $this->client($executor)->listMessages(['sttaus' => 'sent']);
        } finally {
            $this->assertSame([], $executor->requests);
        }
    }

    // errors

    public function testA429ThrowsARetryableExceptionWithRequestIdAndRetryAfterSecondsAndDoesNotRetry(): void
    {
        $executor = FakeExecutor::replying(
            ['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.']],
            429,
            ['Retry-After' => '5', 'X-Request-Id' => 'req_9'],
        );

        $error = $this->catchApiException(fn () => $this->client($executor)->send(self::EMAIL));

        $this->assertSame('rate_limited', $error->errorCode);
        $this->assertSame('Too many requests.', $error->getMessage());
        $this->assertSame(429, $error->httpStatus);
        $this->assertSame('req_9', $error->requestId);
        $this->assertTrue($error->retryable);
        $this->assertSame(5, $error->retryAfterSeconds);
        $this->assertCount(1, $executor->requests);
    }

    public function testAClientErrorIsNotRetryableAndHasNullRequestIdAndRetryAfterWithoutTheHeaders(): void
    {
        $executor = FakeExecutor::replying(['error' => ['code' => 'validation_error', 'message' => 'Bad.']], 422);

        $error = $this->catchApiException(fn () => $this->client($executor)->send(self::EMAIL));

        $this->assertSame('validation_error', $error->errorCode);
        $this->assertSame(422, $error->httpStatus);
        $this->assertNull($error->requestId);
        $this->assertFalse($error->retryable);
        $this->assertNull($error->retryAfterSeconds);
    }

    public function testAnUnknownCodeIsNotRetryable(): void
    {
        $executor = FakeExecutor::replying(['error' => ['code' => 'brand_new_code', 'message' => 'x']], 409);
        $error = $this->catchApiException(fn () => $this->client($executor)->get('m'));
        $this->assertSame('brand_new_code', $error->errorCode);
        $this->assertFalse($error->retryable);
    }

    public function testARetryAfterThatIsAnHttpDateIsIgnored(): void
    {
        $executor = FakeExecutor::replying(
            ['error' => ['code' => 'service_unavailable', 'message' => 'x']],
            503,
            ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'],
        );
        $error = $this->catchApiException(fn () => $this->client($executor)->get('m'));
        $this->assertTrue($error->retryable);
        $this->assertNull($error->retryAfterSeconds);
    }

    /** @return array<string, array{string, int}> */
    public static function nonApiReplies(): array
    {
        return [
            'html from a proxy, 502' => ['<html>Bad Gateway</html>', 502],
            'empty body, 418' => ['', 418],
            'json without an error code, 500' => ['{"oops":true}', 500],
        ];
    }

    #[DataProvider('nonApiReplies')]
    public function testANonApiReplyBecomesUnexpectedResponseRetryableOnlyForAServerStatus(string $body, int $status): void
    {
        $error = $this->catchApiException(fn () => $this->client(FakeExecutor::replying($body, $status))->listDomains());

        $this->assertSame('unexpected_response', $error->errorCode);
        $this->assertSame($status, $error->httpStatus);
        $this->assertSame($status >= 500, $error->retryable);
    }

    public function testASuccessfulReplyThatIsNotJsonObjectIsUnexpectedResponseAndNotRetryable(): void
    {
        $error = $this->catchApiException(fn () => $this->client(FakeExecutor::replying('<html>ok</html>', 200))->listDomains());

        $this->assertSame('unexpected_response', $error->errorCode);
        $this->assertSame(200, $error->httpStatus);
        $this->assertFalse($error->retryable);
    }

    public function testATransportFailureBecomesARetryableNetworkErrorWithStatusZero(): void
    {
        $cause = new TransportException('Could not connect', CURLE_COULDNT_CONNECT);

        $error = $this->catchApiException(fn () => $this->client(new FakeExecutor($cause))->send(self::EMAIL));

        $this->assertSame('network_error', $error->errorCode);
        $this->assertSame(0, $error->httpStatus);
        $this->assertTrue($error->retryable);
        $this->assertNull($error->requestId);
        $this->assertNull($error->retryAfterSeconds);
        $this->assertSame($cause, $error->getPrevious());
        $this->assertStringContainsString('Could not connect', $error->getMessage());
        $this->assertSame(CURLE_COULDNT_CONNECT, $cause->curlErrno);
    }

    public function testTheExceptionIsARuntimeException(): void
    {
        $executor = FakeExecutor::replying(['error' => ['code' => 'not_found', 'message' => 'x']], 404);
        $error = $this->catchApiException(fn () => $this->client($executor)->get('m'));
        $this->assertInstanceOf(\RuntimeException::class, $error);
    }

    private function catchApiException(callable $call): MailsApiException
    {
        try {
            $call();
        } catch (MailsApiException $e) {
            return $e;
        }
        $this->fail('Expected a MailsApiException.');
    }

    // configuration

    /** @param array<string, string|false> $env */
    private function withEnv(array $env, callable $run): void
    {
        $keys = ['MAILS_API_URL', 'MAILS_API_KEY', 'MAILS_FROM', 'MAILS_SENDER'];
        $saved = array_combine($keys, array_map('getenv', $keys));
        foreach ($keys as $key) {
            putenv($key . (isset($env[$key]) ? '=' . $env[$key] : ''));
        }
        try {
            $run();
        } finally {
            foreach ($saved as $key => $value) {
                putenv($key . ($value === false ? '' : '=' . $value));
            }
        }
    }

    public function testItReadsUrlKeyAndFromFromTheEnvironment(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->withEnv(['MAILS_API_URL' => 'https://env.test', 'MAILS_API_KEY' => 'env_key', 'MAILS_FROM' => 'user@example.com'], function () use ($executor): void {
            (new MailsClient(executor: $executor))->send(['to' => ['user@example.com'], 'subject' => 's']);
        });

        $this->assertSame('https://env.test/v1/emails', $executor->last()['url']);
        $this->assertSame('Bearer env_key', $executor->last()['headers']['authorization']);
        $this->assertSame('user@example.com', $executor->lastJson()['from']);
    }

    public function testExplicitArgumentsWinOverTheEnvironment(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->withEnv(['MAILS_API_URL' => 'https://env.test', 'MAILS_API_KEY' => 'env_key', 'MAILS_FROM' => 'user@example.com'], function () use ($executor): void {
            (new MailsClient('https://mails.test', 'explicit_key', 'Acme <user@example.com>', $executor))->send(['to' => ['user@example.com'], 'subject' => 's']);
        });

        $this->assertSame('https://mails.test/v1/emails', $executor->last()['url']);
        $this->assertSame('Bearer explicit_key', $executor->last()['headers']['authorization']);
        $this->assertSame('Acme <user@example.com>', $executor->lastJson()['from']);
    }

    public function testItThrowsWhenNoKeyIsGivenOrInTheEnvironment(): void
    {
        $this->withEnv([], function (): void {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('MAILS_API_KEY is required');
            new MailsClient('https://mails.test');
        });
    }

    public function testItThrowsWhenNoApiUrlIsGivenOrInTheEnvironment(): void
    {
        $this->withEnv([], function (): void {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('MAILS_API_URL is required');
            new MailsClient(apiKey: 'k');
        });
    }

    public function testTrackIsSentAsGiven(): void
    {
        $executor = FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
        $this->client($executor)->send(['to' => ['dana@example.test'], 'subject' => 's', 'html' => '<p>x</p>', 'track' => true]);
        $this->assertTrue($executor->lastJson()['track']);
    }
}
