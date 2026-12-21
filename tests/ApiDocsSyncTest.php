<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests;

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\Wire;
use PHPUnit\Framework\TestCase;

/**
 * Keeps this package in step with apps/mails/shared/api-docs.ts, the API's own description of /v1.
 *
 * The package never imports from apps/mails and has no Node dependency. Only this test reads the docs:
 * it asks `node` (24+, runs .ts directly) to print the documented examples and error codes as JSON.
 * Outside the monorepo (no api-docs.ts next to the package, or no node) the tests are skipped, not failed.
 */
final class ApiDocsSyncTest extends TestCase
{
    private const DOCS = __DIR__ . '/../../../apps/mails/shared/api-docs.ts';

    /** @var array{endpoints: list<array<string, mixed>>, errorCodes: list<array<string, mixed>>}|null */
    private static ?array $docs = null;

    protected function setUp(): void
    {
        self::$docs ??= self::loadDocs();
        if (self::$docs === null) {
            $this->markTestSkipped('apps/mails/shared/api-docs.ts or node is not available.');
        }
    }

    /** @return array{endpoints: list<array<string, mixed>>, errorCodes: list<array<string, mixed>>}|null */
    private static function loadDocs(): ?array
    {
        $file = realpath(self::DOCS);
        if ($file === false) {
            return null;
        }
        $script = 'const d = await import(process.argv[1]); '
            . 'process.stdout.write(JSON.stringify({ endpoints: d.API_ENDPOINTS, errorCodes: d.API_ERROR_CODES }))';
        $process = @proc_open(['node', '--input-type=module', '-e', $script, 'file://' . $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return null;
        }
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        if (proc_close($process) !== 0) {
            return null;
        }

        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function endpoint(string $method, string $path): array
    {
        foreach (self::$docs['endpoints'] as $endpoint) {
            if ($endpoint['method'] === $method && $endpoint['path'] === $path) {
                return $endpoint;
            }
        }
        $this->fail("$method $path is not in api-docs");
    }

    private static function camel(string $snake): string
    {
        return lcfirst(str_replace('_', '', ucwords($snake, '_')));
    }

    /** @return list<string> */
    private static function sortedKeys(array $value, bool $camel = false): array
    {
        $keys = array_map(fn ($k) => $camel ? self::camel((string) $k) : (string) $k, array_keys($value));
        sort($keys);

        return $keys;
    }

    public function testAFullyPopulatedEmailSerialisesToExactlyTheDocumentedRequestBody(): void
    {
        $documented = $this->endpoint('POST', '/v1/emails')['request'];
        $input = [
            'from' => 'Acme <user@example.com>',
            'sender' => 'noreply',
            'to' => ['user@example.com'],
            'cc' => ['user@example.com'],
            'bcc' => [],
            'replyTo' => ['user@example.com'],
            'subject' => 's',
            'html' => '<p>h</p>',
            'text' => 't',
            'headers' => ['List-Unsubscribe' => '<https://x.test>'],
            'tags' => ['campaign' => 'welcome'],
            'attachments' => [['filename' => 'f', 'content' => 'c', 'contentType' => 'text/plain']],
            'track' => false,
        ];

        $wire = Wire::emailToWire($input, null, null);

        $this->assertSame(self::sortedKeys($documented), self::sortedKeys($wire));
        $this->assertSame(self::sortedKeys($documented['attachments'][0]), self::sortedKeys($wire['attachments'][0]));
    }

    public function testAMessageCoversEveryFieldOfTheDocumentedMessageAndEvent(): void
    {
        $response = $this->endpoint('GET', '/v1/emails/:id')['response'];

        $message = Wire::messageFromWire($response);

        $this->assertSame(self::sortedKeys($response, camel: true), self::sortedKeys($message));
        $this->assertSame(self::sortedKeys($response['events'][0], camel: true), self::sortedKeys($message['events'][0]));
    }

    public function testADomainCoversEveryFieldOfTheDocumentedDomainsListItem(): void
    {
        $item = $this->endpoint('GET', '/v1/domains')['response']['data'][0];

        $this->assertSame(self::sortedKeys($item, camel: true), self::sortedKeys(Wire::domainFromWire($item)));
    }

    public function testASenderCoversEveryFieldOfTheDocumentedSendersListItem(): void
    {
        $item = $this->endpoint('GET', '/v1/senders')['response']['data'][0];

        $this->assertSame(self::sortedKeys($item, camel: true), self::sortedKeys(Wire::senderFromWire($item)));
    }

    public function testTheMessagesListIsDataAndNextCursorOfDocumentedMessages(): void
    {
        $response = $this->endpoint('GET', '/v1/emails')['response'];
        $executor = FakeExecutor::replying($response);

        $page = (new MailsClient('https://mails.test', 'k', null, $executor))->listMessages();

        $this->assertSame(['data', 'nextCursor'], array_keys($page));
        $this->assertSame(self::sortedKeys($response['data'][0], camel: true), self::sortedKeys($page['data'][0]));
    }

    public function testTheBatchReplyIsReturnedAsItsResultsList(): void
    {
        $results = $this->endpoint('POST', '/v1/emails/batch')['response']['results'];
        $executor = FakeExecutor::replying(['results' => $results]);

        $this->assertSame($results, (new MailsClient('https://mails.test', 'k', null, $executor))->sendBatch([]));
    }

    public function testRetryableIsComputedCorrectlyForEveryDocumentedErrorCode(): void
    {
        $this->assertNotEmpty(self::$docs['errorCodes']);
        foreach (self::$docs['errorCodes'] as ['code' => $code, 'httpStatus' => $status, 'retryable' => $retryable]) {
            $error = new MailsApiException($code, $code, $status);
            $this->assertSame($retryable, $error->retryable, $code);
        }
    }
}
