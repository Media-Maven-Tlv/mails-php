<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Laravel;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use MediaMaven\Mails\MailsClient;

/** Registers the `maven-mails` mail transport; setup is described in the package README (Laravel section). */
final class MailsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Mail::extend('maven-mails', fn (array $config) => new MailsTransport(
            new MailsClient($config['api_url'] ?? null, $config['api_key'] ?? null, $config['from'] ?? null),
        ));
    }
}
