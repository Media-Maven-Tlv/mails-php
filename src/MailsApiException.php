<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/**
 * Every failed call: an API error response, an unreadable response, or no response at all
 * (`network_error`, status 0).
 *
 * The API's error code is `$errorCode`, not `$code`: PHP's \Exception already owns an int `$code`
 * that a subclass cannot retype or make readonly.
 */
final class MailsApiException extends \RuntimeException
{
    /** Codes the API documents as worth repeating later (429s, 503s, 500, a lock held by another request). */
    private const RETRYABLE_CODES = [
        'conflict',
        'idempotency_in_progress',
        'rate_limited',
        'daily_quota_exceeded',
        'account_guard_exceeded',
        'check_throttled',
        'internal_error',
        'service_unavailable',
        'send_unavailable',
        'dns_unavailable',
    ];

    public readonly bool $retryable;

    /** @param bool|null $retryable null: decided from `$errorCode`, an unknown code is not retryable */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus,
        public readonly ?string $requestId = null,
        ?bool $retryable = null,
        public readonly ?int $retryAfterSeconds = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $retryable ?? in_array($errorCode, self::RETRYABLE_CODES, true);
    }
}
