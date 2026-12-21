<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/**
 * The request is not a genuine Maven Mails webhook (or is too old): answer it with 400.
 *
 * The reason is `$errorCode` (`missing_headers`, `invalid_timestamp`, `timestamp_out_of_range`,
 * `invalid_secret`, `invalid_signature`), as MailsApiException names its own.
 */
final class WebhookVerificationException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
