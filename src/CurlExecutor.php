<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/** The one place the package touches the network. Tests inject a stub. */
interface CurlExecutor
{
    /**
     * @param array<string, string> $headers name => value
     * @throws TransportException when no HTTP response was received
     */
    public function execute(string $method, string $url, array $headers, ?string $body): CurlResponse;
}
