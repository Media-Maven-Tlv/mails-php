# media-maven/mails

PHP client for the Maven Mails API. Requires PHP 8.2+ and `ext-curl`. The Laravel mail transport (below) uses `symfony/mailer`, which is installed with the package.

```php
use MediaMaven\Mails\MailsClient;

$mails = new MailsClient(); // reads MAILS_API_URL, MAILS_API_KEY, MAILS_FROM and MAILS_SENDER
// or: new MailsClient('https://mails.example.com', 'mmail_live_...', 'Acme <hello@example.com>');

$result = $mails->send([
    'to' => ['user@example.com'],
    'subject' => 'Welcome',
    'html' => '<p>Hello!</p>',
], idempotencyKey: 'welcome-user-42'); // ['id' => 'msg_...', 'status' => 'queued']
```

A missing API URL or key throws `InvalidArgumentException`. A sender profile is an address the organization registered in Maven Mails; name it by its key with `sender` (on the email, as the `$sender` constructor argument, or `MAILS_SENDER`) and the server sends from its address and display name. `from` or `sender` on an email wins over the configured defaults; the default `sender` wins over the default `from`. `$sender` is the last constructor argument, so pass it by name. Mail from an address that is not a profile is rejected when the organization enforces profiles (`sender_not_allowed`, `sender_not_found`).

## Methods

| Method | Returns |
| --- | --- |
| `send(array $email, ?string $idempotencyKey = null)` | `['id' => string, 'status' => string]` |
| `sendBatch(array $emails, ?string $idempotencyKey = null)` | One entry per email, in order: a send result, or `['error' => ['code', 'message']]` for an email the API rejected (it does not throw) |
| `get(string $id)` | The message, with its `events` |
| `listDomains()` | A list of `id`, `name`, `status`, `verifiedAt`, `recordsFound`, `recordsTotal` |
| `listSenders()` | A list of `key`, `address`, `displayName`, `replyTo`, `domain` |
| `listMessages(array $filters = [])` | `['data' => [...messages], 'nextCursor' => ?string]` |

Email keys: `from`, `sender`, `to`, `cc`, `bcc`, `replyTo`, `subject`, `html`, `text`, `headers`, `tags`, `attachments` (each `filename`, base64 `content`, `contentType`).
Keys are camelCase in PHP and converted to the API's snake_case; the contents of `headers`, `tags` and event `detail` are never rewritten.

`listMessages` filters (all optional): `from`, `domain`, `status`, `after`, `before` (ISO 8601 with offset), `limit`, `cursor`. An unknown filter throws `InvalidArgumentException`.

## Errors

Every failed call throws `MailsApiException` (a `RuntimeException`):

| Property | Meaning |
| --- | --- |
| `errorCode` | The API's error code (`rate_limited`, `validation_error`...); `network_error` when no response arrived; `unexpected_response` for a body that is not an API error |
| `httpStatus` | HTTP status, `0` for `network_error` |
| `requestId` | `X-Request-Id`, or `null` |
| `retryable` | Whether repeating the same request can succeed later |
| `retryAfterSeconds` | `Retry-After` in seconds, or `null` |

The API's code is `errorCode` rather than `code` because `\Exception::$code` is a fixed integer property.
The client never retries by itself; honour `retryable` and `retryAfterSeconds` where you call it.

## Laravel

The package registers a `maven-mails` mail transport through Laravel's package auto-discovery; there is nothing to publish. In `config/mail.php`, add a mailer under `mailers`:

```php
'maven-mails' => [
    'transport' => 'maven-mails',
    'api_key' => env('MAVEN_MAILS_API_KEY'),
],
```

and select it in `.env`:

```
MAIL_MAILER=maven-mails
MAVEN_MAILS_API_KEY=mmail_live_...
```

Optional keys on the same mailer: `api_url` (falls back to the `MAILS_API_URL` environment variable) and `from` (default sender, falls back to `MAILS_FROM`). Without `api_key` in the config, `MAILS_API_KEY` is read. A missing API URL or key throws `InvalidArgumentException` when the mailer is first used.

Recipients and sender are taken from the message envelope. A rejected message is thrown as a Symfony `TransportException` whose previous exception is the `MailsApiException`. Custom message headers are not forwarded.

## Open and click tracking

Off unless you ask for it: `'track' => true` in `send()` tracks this email (a pixel, and links through Amazon's redirect); `'track' => false` turns it off even when the organization tracks by default. In Laravel, add the header `X-Maven-Track: 1` (or `0`) to the message; the transport turns it into `track` and does not send it on.

## Webhooks

Maven Mails can POST a signed event to your site whenever something happens to an email (`email.delivered`, `email.bounced`, `email.complained`, ...). Add the address on the Webhooks screen; the signing secret (`whsec_...`) is shown once. Check every request on the raw body, exactly as received:

```php
use MediaMaven\Mails\Webhook;
use MediaMaven\Mails\WebhookVerificationException;

try {
    $event = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('MAILS_WEBHOOK_SECRET'));
} catch (WebhookVerificationException $e) {
    http_response_code(400); // $e->errorCode: 'invalid_signature', 'timestamp_out_of_range', 'missing_headers', ...
    exit;
}
if ($event['type'] === 'email.bounced') {
    // $event['data']['recipients'], $event['data']['reason_key'], $event['data']['tags'] ...
}
```

In Laravel, put the secret in `.env` as `MAILS_WEBHOOK_SECRET` and protect the route with the middleware; the verified event is on the request:

```php
use MediaMaven\Mails\Laravel\VerifyMailsWebhook;

Route::post('/webhooks/mails', function (Request $request) {
    $event = $request->attributes->get('mails_webhook');
    // ...
    return response()->noContent();
})->middleware(VerifyMailsWebhook::class)->withoutMiddleware(VerifyCsrfToken::class);
```

A request that does not verify is answered 400 with `{"error": "<reason>"}` and never reaches the route. Requests more than 5 minutes old are refused. During a secret rotation requests carry two signatures, so the old and the new secret both verify. An event can arrive more than once and out of order: use `$event['id']` (the `webhook-id` header) to skip repeats. Answer with any 2xx within 10 seconds; anything else is retried for about two days.

## Development

```
composer install
composer test
composer lint
```

`tests/ApiDocsSyncTest.php` checks the request/response shapes and error codes against the API's own `apps/mails/shared/api-docs.ts`. It needs Node 24+ and that file next to the package (the monorepo); elsewhere it is skipped.
