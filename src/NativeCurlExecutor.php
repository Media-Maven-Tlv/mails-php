<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

final class NativeCurlExecutor implements CurlExecutor
{
    public function __construct(
        private readonly int $connectTimeoutSeconds = 10,
        private readonly int $timeoutSeconds = 30,
    ) {}

    public function execute(string $method, string $url, array $headers, ?string $body): CurlResponse
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('Could not initialise curl');
        }

        $responseHeaders = [];
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "$name: $value";
        }
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HEADERFUNCTION => static function ($_, string $line) use (&$responseHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        $result = curl_exec($handle);
        if ($result === false) {
            throw new TransportException(curl_error($handle), curl_errno($handle));
        }

        return new CurlResponse((int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), $responseHeaders, (string) $result);
    }
}
