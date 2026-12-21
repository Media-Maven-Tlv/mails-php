<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/**
 * Checks Maven Mails webhook requests (Standard Webhooks). Events may arrive more than once and out
 * of order: dedupe on the event's `id` (the `webhook-id` header).
 */
final class Webhook
{
    private const SECRET_PREFIX = 'whsec_';

    /**
     * Returns the event (the decoded JSON body) of a genuine request, or throws
     * WebhookVerificationException:
     * - `$body` is the raw request body, exactly as received (`file_get_contents('php://input')`,
     *   `$request->getContent()`), never decoded and encoded again;
     * - `$headers` as getallheaders() or Laravel give them (any case; a value may be a list);
     * - the `webhook-signature` header must hold a `v1` HMAC-SHA256 of `{id}.{timestamp}.{body}` made
     *   with `$secret` (during a secret rotation it holds two; either matching is enough);
     * - `webhook-timestamp` must be within `$toleranceSeconds` of `$now` (default: the current time).
     *
     * @param array<string, string|list<string>|null> $headers
     * @return array<string, mixed>
     */
    public static function verify(string $body, array $headers, string $secret, int $toleranceSeconds = 300, ?int $now = null): array
    {
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signatures = self::header($headers, 'webhook-signature');
        if ($id === null || $timestamp === null || $signatures === null) {
            throw new WebhookVerificationException('missing_headers', 'The webhook-id, webhook-timestamp and webhook-signature headers are required');
        }
        if (!ctype_digit($timestamp)) {
            throw new WebhookVerificationException('invalid_timestamp', 'webhook-timestamp is not a number of seconds');
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            throw new WebhookVerificationException('timestamp_out_of_range', 'webhook-timestamp is too far from now; the request may be a replay');
        }

        $expected = hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", self::key($secret), true);
        foreach (explode(' ', $signatures) as $entry) {
            [$version, $value] = array_pad(explode(',', $entry, 2), 2, '');
            if ($version !== 'v1' || $value === '') {
                continue;
            }
            $given = base64_decode($value, true);
            if ($given !== false && hash_equals($expected, $given)) {
                try {
                    $event = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new WebhookVerificationException('invalid_signature', 'The signed body is not JSON');
                }
                if (!is_array($event)) {
                    throw new WebhookVerificationException('invalid_signature', 'The signed body is not a JSON object');
                }
                return $event;
            }
        }
        throw new WebhookVerificationException('invalid_signature', 'No webhook-signature matches this body and secret');
    }

    private static function key(string $secret): string
    {
        $encoded = str_starts_with($secret, self::SECRET_PREFIX) ? substr($secret, strlen(self::SECRET_PREFIX)) : $secret;
        $key = $encoded === '' ? false : base64_decode($encoded, true);
        if ($key === false || $key === '') {
            throw new WebhookVerificationException('invalid_secret', 'The webhook secret is empty or not base64 (it starts with whsec_)');
        }
        return $key;
    }

    /** @param array<string, string|list<string>|null> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) !== $name) {
                continue;
            }
            $value = is_array($value) ? ($value[0] ?? null) : $value;
            return $value === null || $value === '' ? null : (string) $value;
        }
        return null;
    }
}
