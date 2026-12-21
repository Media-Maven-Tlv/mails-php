<?php

declare(strict_types=1);

// Merged under `mails` by MailsServiceProvider; nothing to publish.
return [
    // The secret shown once when the webhook was added in Maven Mails (whsec_...), for VerifyMailsWebhook.
    'webhook_secret' => env('MAILS_WEBHOOK_SECRET'),
];
