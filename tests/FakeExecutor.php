<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests;

use MediaMaven\Mails\CurlExecutor;
use MediaMaven\Mails\CurlResponse;

/** Replays one canned outcome (a response, or a throwable to raise) and records every request it receives. */
final class FakeExecutor implements CurlExecutor
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $requests = [];

    public function __construct(private readonly CurlResponse|\Throwable $outcome) {}

    /** @param array<string, string> $headers lower-case names */
    public static function replying(array|string|null $body, int $status = 200, array $headers = []): self
    {
        $raw = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : (string) $body;

        return new self(new CurlResponse($status, array_change_key_case($headers), $raw));
    }

    public function execute(string $method, string $url, array $headers, ?string $body): CurlResponse
    {
        $this->requests[] = compact('method', 'url', 'headers', 'body');
        if ($this->outcome instanceof \Throwable) {
            throw $this->outcome;
        }

        return $this->outcome;
    }

    /** @return array{method: string, url: string, headers: array<string, string>, body: ?string} */
    public function last(): array
    {
        return $this->requests[array_key_last($this->requests)];
    }

    public function lastJson(): mixed
    {
        return json_decode($this->last()['body'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    }
}
