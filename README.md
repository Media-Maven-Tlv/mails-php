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

## Development

```
composer install
composer test
composer lint
```

`tests/ApiDocsSyncTest.php` checks the request/response shapes and error codes against the API's own `apps/mails/shared/api-docs.ts`. It needs Node 24+ and that file next to the package (the monorepo); elsewhere it is skipped.
