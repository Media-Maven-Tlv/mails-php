<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests;

use MediaMaven\Mails\Webhook;
use MediaMaven\Mails\WebhookVerificationException;
use PHPUnit\Framework\TestCase;

/**
 * The Standard Webhooks README vector, and a request signed by the Maven Mails server during a secret
 * rotation (two signatures), from tests/fixtures/webhook-signatures.json (apps/mails checks the
 * server still produces it).
 */
final class WebhookTest extends TestCase
{
    /** @return array{standard: array<string, mixed>, server: array<string, mixed>} */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/webhook-signatures.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $request @return array<string, string> */
    private static function headersOf(array $request): array
    {
        return [
            'webhook-id' => $request['id'],
            'webhook-timestamp' => (string) $request['timestamp'],
            'webhook-signature' => $request['signature'],
        ];
    }

    private static function codeOf(callable $run): ?string
    {
        try {
            $run();
        } catch (WebhookVerificationException $e) {
            return $e->errorCode;
        }
        return null;
    }

    public function testAcceptsTheStandardWebhooksVector(): void
    {
        $v = self::fixture()['standard'];
        self::assertSame(['test' => 2432232314], Webhook::verify($v['body'], self::headersOf($v), $v['secret'], 300, $v['timestamp']));
    }

    public function testAcceptsWhatTheServerSignsDuringARotationWithEitherSecret(): void
    {
        $s = self::fixture()['server'];
        foreach ($s['secrets'] as $secret) {
            $event = Webhook::verify($s['body'], self::headersOf($s), $secret, 300, $s['timestamp'] + 60);
            self::assertSame('email.bounced', $event['type']);
            self::assertSame('mailbox_does_not_exist', $event['data']['reason_key']);
            self::assertSame('Order #42 · הזמנה', $event['data']['subject']);
        }
    }

    public function testReadsHeaderNamesInAnyCaseAndListValuesAsGetallheadersOrLaravelGiveThem(): void
    {
        $s = self::fixture()['server'];
        $headers = ['Webhook-Id' => [$s['id']], 'WEBHOOK-TIMESTAMP' => (string) $s['timestamp'], 'Webhook-Signature' => [$s['signature']]];
        self::assertSame($s['id'], Webhook::verify($s['body'], $headers, $s['secrets'][1], 300, $s['timestamp'])['id']);
    }

    public function testRefusesABodyChangedByOneCharacterAndAnotherSecret(): void
    {
        $s = self::fixture()['server'];
        $changed = str_replace('Permanent', 'permanent', $s['body']);
        self::assertSame('invalid_signature', self::codeOf(fn () => Webhook::verify($changed, self::headersOf($s), $s['secrets'][0], 300, $s['timestamp'])));
        $other = self::fixture()['standard']['secret'];
        self::assertSame('invalid_signature', self::codeOf(fn () => Webhook::verify($s['body'], self::headersOf($s), $other, 300, $s['timestamp'])));
    }

    public function testRefusesATimestampMoreThanTheToleranceAwayEitherWay(): void
    {
        $s = self::fixture()['server'];
        $at = fn (int $offset, int $tolerance = 300) => self::codeOf(fn () => Webhook::verify($s['body'], self::headersOf($s), $s['secrets'][0], $tolerance, $s['timestamp'] + $offset));
        self::assertNull($at(300));
        self::assertSame('timestamp_out_of_range', $at(301));
        self::assertSame('timestamp_out_of_range', $at(-301));
        self::assertNull($at(1000, 3600));
    }

    public function testRefusesMissingHeadersABadTimestampAnEmptySecretAndAnotherVersion(): void
    {
        $s = self::fixture()['server'];
        $headers = self::headersOf($s);
        $noId = $headers;
        unset($noId['webhook-id']);
        self::assertSame('missing_headers', self::codeOf(fn () => Webhook::verify($s['body'], $noId, $s['secrets'][0])));
        self::assertSame('invalid_timestamp', self::codeOf(fn () => Webhook::verify($s['body'], ['webhook-timestamp' => 'soon'] + $headers, $s['secrets'][0])));
        self::assertSame('invalid_secret', self::codeOf(fn () => Webhook::verify($s['body'], $headers, '', 300, $s['timestamp'])));
        $v2 = ['webhook-signature' => str_replace('v1,', 'v2,', $s['signature'])] + $headers;
        self::assertSame('invalid_signature', self::codeOf(fn () => Webhook::verify($s['body'], $v2, $s['secrets'][0], 300, $s['timestamp'])));
    }
}
