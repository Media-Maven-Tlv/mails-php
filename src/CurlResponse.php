<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/** What a {@see CurlExecutor} got back: the status, the headers (lower-case names, last value wins) and the raw body. */
final class CurlResponse
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {}
}
