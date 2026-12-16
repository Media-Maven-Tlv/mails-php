<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/** A {@see CurlExecutor} got no HTTP response at all (DNS, connect, TLS, timeout...). `$curlErrno` is the `CURLE_*` code. */
final class TransportException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $curlErrno = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
