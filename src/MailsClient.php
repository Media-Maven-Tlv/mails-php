<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/**
 * Client for the Maven Mails API. Arrays in and out use camelCase keys; the wire is snake_case.
 * No automatic retries: a failed call throws {@see MailsApiException}, whose `retryable` says whether repeating it can help.
 */
final class MailsClient
{
    private const LIST_FILTERS = ['from', 'domain', 'status', 'after', 'before', 'limit', 'cursor'];

    private readonly string $apiUrl;
    private readonly string $apiKey;
    private readonly ?string $from;
    private readonly ?string $sender;
    private readonly CurlExecutor $executor;

    /**
     * Each `null` falls back to the environment: `MAILS_API_URL`, `MAILS_API_KEY`, `MAILS_FROM`, `MAILS_SENDER`.
     * `$from` is the default sender address for `send` / `sendBatch` when an email has neither `from` nor `sender`.
     * `$sender` is the default sender profile key (see {@see listSenders()}) under the same rule; it wins over `$from`.
     * `$executor` is for this package's tests; by default requests go through ext-curl.
     * `$sender` comes last so existing positional calls keep working; pass it by name.
     *
     * @throws \InvalidArgumentException when the API URL or key is missing
     */
    public function __construct(?string $apiUrl = null, ?string $apiKey = null, ?string $from = null, ?CurlExecutor $executor = null, ?string $sender = null)
    {
        $apiKey ??= self::env('MAILS_API_KEY');
        if ($apiKey === null) {
            throw new \InvalidArgumentException('MAILS_API_KEY is required');
        }
        $apiUrl ??= self::env('MAILS_API_URL');
        if ($apiUrl === null) {
            throw new \InvalidArgumentException('MAILS_API_URL is required');
        }

        $this->apiUrl = rtrim($apiUrl, '/');
        $this->apiKey = $apiKey;
        $this->from = $from ?? self::env('MAILS_FROM');
        $this->sender = $sender ?? self::env('MAILS_SENDER');
        $this->executor = $executor ?? new NativeCurlExecutor();
    }

    /**
     * @param array<string, mixed> $email to, subject, and optionally from or sender (a profile key), cc, bcc, replyTo, html, text, headers, tags,
     *     attachments (each: filename, content as base64, contentType)
     * @param string|null $idempotencyKey sent as the `idempotency-key` header; repeating a request with the same key replays its outcome
     * @return array{id: string, status: string}
     * @throws MailsApiException
     */
    public function send(array $email, ?string $idempotencyKey = null): array
    {
        return $this->request('POST', '/v1/emails', Wire::emailToWire($email, $this->from, $this->sender), $idempotencyKey);
    }

    /**
     * One entry per email, in order; an email the API rejects is `['error' => ['code' => ..., 'message' => ...]]`
     * in its place and does not throw.
     *
     * @param list<array<string, mixed>> $emails each as for {@see send()}
     * @return list<array{id: string, status: string}|array{error: array{code: string, message: string}}>
     * @throws MailsApiException
     */
    public function sendBatch(array $emails, ?string $idempotencyKey = null): array
    {
        $body = array_map(fn (array $email) => Wire::emailToWire($email, $this->from, $this->sender), array_values($emails));

        return $this->request('POST', '/v1/emails/batch', $body, $idempotencyKey)['results'];
    }

    /**
     * @return array<string, mixed> the message with its `events`
     * @throws MailsApiException
     */
    public function get(string $id): array
    {
        return Wire::messageFromWire($this->request('GET', '/v1/emails/' . rawurlencode($id)));
    }

    /**
     * @return list<array<string, mixed>> id, name, status, verifiedAt, recordsFound, recordsTotal
     * @throws MailsApiException
     */
    public function listDomains(): array
    {
        return array_map(Wire::domainFromWire(...), $this->request('GET', '/v1/domains')['data']);
    }

    /**
     * The organization's sender profiles; `key` is what `sender` takes.
     *
     * @return list<array<string, mixed>> key, address, displayName, replyTo, domain
     * @throws MailsApiException
     */
    public function listSenders(): array
    {
        return array_map(Wire::senderFromWire(...), $this->request('GET', '/v1/senders')['data']);
    }

    /**
     * One page of the messages, newest first; pass `nextCursor` back as the `cursor` filter for the next one.
     * Items are shaped like {@see get()} without `events`.
     *
     * @param array{from?: string, domain?: string, status?: string, after?: string, before?: string, limit?: int, cursor?: string} $filters
     *     `after` / `before` are ISO 8601 timestamps with an offset; a null value is the same as leaving the filter out
     * @return array{data: list<array<string, mixed>>, nextCursor: ?string}
     * @throws \InvalidArgumentException for a filter that does not exist
     * @throws MailsApiException
     */
    public function listMessages(array $filters = []): array
    {
        $unknown = array_diff(array_keys($filters), self::LIST_FILTERS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf('Unknown filter "%s"; expected one of: %s', reset($unknown), implode(', ', self::LIST_FILTERS)));
        }
        $query = http_build_query(array_filter($filters, static fn ($value) => $value !== null), '', '&', PHP_QUERY_RFC3986);
        $page = $this->request('GET', '/v1/emails' . ($query === '' ? '' : "?$query"));

        return ['data' => array_map(Wire::messageFromWire(...), $page['data']), 'nextCursor' => $page['next_cursor'] ?? null];
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }

    /** @return array<string, mixed> the decoded JSON object (or list) of a 2xx reply */
    private function request(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        $headers = ['authorization' => "Bearer $this->apiKey", 'accept' => 'application/json'];
        if ($body !== null) {
            $headers['content-type'] = 'application/json';
        }
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['idempotency-key'] = $idempotencyKey;
        }

        try {
            $response = $this->executor->execute(
                $method,
                $this->apiUrl . $path,
                $headers,
                $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            );
        } catch (TransportException $cause) {
            throw new MailsApiException('network_error', 'Request failed: ' . $cause->getMessage(), 0, retryable: true, previous: $cause);
        }

        $payload = json_decode($response->body, true);
        if ($response->status >= 200 && $response->status < 300 && is_array($payload)) {
            return $payload;
        }
        throw $this->toApiException($response, $payload);
    }

    private function toApiException(CurlResponse $response, mixed $payload): MailsApiException
    {
        $error = is_array($payload) && is_array($payload['error'] ?? null) ? $payload['error'] : null;
        $requestId = $response->headers['x-request-id'] ?? null;
        $retryAfter = $response->headers['retry-after'] ?? null;
        // Whole seconds only; an HTTP date (which this API never sends) is ignored.
        $retryAfterSeconds = $retryAfter !== null && preg_match('/^\d+$/', trim($retryAfter)) === 1 ? (int) $retryAfter : null;

        if (is_string($error['code'] ?? null)) {
            return new MailsApiException(
                $error['code'],
                is_string($error['message'] ?? null) ? $error['message'] : $error['code'],
                $response->status,
                $requestId,
                retryAfterSeconds: $retryAfterSeconds,
            );
        }

        // Not an API error body (a proxy's HTML page, an empty reply): only a server-side status is worth repeating.
        return new MailsApiException(
            'unexpected_response',
            "Unexpected response (HTTP $response->status)",
            $response->status,
            $requestId,
            $response->status >= 500,
            $retryAfterSeconds,
        );
    }
}
