<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Laravel;

use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MediaMaven\Mails\Webhook;
use MediaMaven\Mails\WebhookVerificationException;

/**
 * Lets only genuine Maven Mails webhooks through to the route (signature and timestamp checked with
 * the secret in `MAILS_WEBHOOK_SECRET`, read as `config('mails.webhook_secret')`). The verified event
 * is on the request as `$request->attributes->get('mails_webhook')`; anything else is answered 400
 * with `{"error": "<reason>"}` and never reaches the route.
 *
 *     Route::post('/webhooks/mails', MailsWebhookController::class)->middleware(VerifyMailsWebhook::class);
 */
final class VerifyMailsWebhook
{
    public function __construct(private readonly int $toleranceSeconds = 300) {}

    public function handle(Request $request, \Closure $next): mixed
    {
        $secret = Container::getInstance()->make('config')->get('mails.webhook_secret');
        if (!is_string($secret) || $secret === '') {
            // The app's own setup, not the sender's fault: a 500 the team sees, not a quiet 400.
            throw new \RuntimeException('Set MAILS_WEBHOOK_SECRET (config mails.webhook_secret) to the secret shown when the webhook was added.');
        }
        try {
            $event = Webhook::verify($request->getContent(), $request->headers->all(), $secret, $this->toleranceSeconds);
        } catch (WebhookVerificationException $e) {
            return new JsonResponse(['error' => $e->errorCode], 400);
        }
        $request->attributes->set('mails_webhook', $event);
        return $next($request);
    }
}
