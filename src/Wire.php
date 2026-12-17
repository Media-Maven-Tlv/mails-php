<?php

declare(strict_types=1);

namespace MediaMaven\Mails;

/**
 * The /v1 JSON is snake_case, this package's arrays camelCase. Conversion is explicit per shape, never
 * a blanket key rewrite: `headers`, `tags` and event `detail` are the sender's or the provider's data.
 *
 * @internal
 */
final class Wire
{
    /**
     * @param array<string, mixed> $email camelCase input; `from` and `sender` (a sender profile key) are alternatives
     * @return array<string, mixed>
     */
    public static function emailToWire(array $email, ?string $defaultFrom, ?string $defaultSender = null): array
    {
        $wire = $email;
        unset($wire['replyTo'], $wire['attachments'], $wire['from'], $wire['sender']);
        // PHP encodes an empty array as a JSON list; the API wants an object here, so "none" is left out.
        foreach (['headers', 'tags'] as $map) {
            if (($wire[$map] ?? null) === []) {
                unset($wire[$map]);
            }
        }

        // The defaults apply only when the email names neither `from` nor `sender`; the default sender wins over the default from.
        $named = ($email['from'] ?? null) !== null || ($email['sender'] ?? null) !== null;
        $from = $named ? ($email['from'] ?? null) : ($defaultSender === null ? $defaultFrom : null);
        $sender = $named ? ($email['sender'] ?? null) : $defaultSender;
        if ($from !== null) {
            $wire['from'] = $from;
        }
        if ($sender !== null) {
            $wire['sender'] = $sender;
        }
        if (array_key_exists('replyTo', $email)) {
            $wire['reply_to'] = $email['replyTo'];
        }
        if (array_key_exists('attachments', $email)) {
            $wire['attachments'] = array_map(static function (array $attachment): array {
                if (array_key_exists('contentType', $attachment)) {
                    $attachment['content_type'] = $attachment['contentType'];
                    unset($attachment['contentType']);
                }

                return $attachment;
            }, $email['attachments']);
        }

        return $wire;
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    public static function messageFromWire(array $message): array
    {
        $result = [
            'id' => $message['id'],
            'from' => $message['from'],
            'to' => $message['to'],
            'cc' => $message['cc'],
            'bcc' => $message['bcc'],
            'subject' => $message['subject'],
            'status' => $message['status'],
            'source' => $message['source'],
            'smtpConnectionId' => $message['smtp_connection_id'] ?? null,
            'recipientCount' => $message['recipient_count'],
            'attachmentCount' => $message['attachment_count'],
            'tags' => $message['tags'],
            'createdAt' => $message['created_at'],
            'lastEventAt' => $message['last_event_at'] ?? null,
            'failureReason' => $message['failure_reason'] ?? null,
        ];
        if (isset($message['events']) && is_array($message['events'])) {
            $result['events'] = array_map(self::eventFromWire(...), $message['events']);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $domain
     * @return array<string, mixed>
     */
    public static function domainFromWire(array $domain): array
    {
        return [
            'id' => $domain['id'],
            'name' => $domain['name'],
            'status' => $domain['status'],
            'verifiedAt' => $domain['verified_at'] ?? null,
            'recordsFound' => $domain['records_found'],
            'recordsTotal' => $domain['records_total'],
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    /**
     * @param array<string, mixed> $sender
     * @return array<string, mixed>
     */
    public static function senderFromWire(array $sender): array
    {
        return [
            'key' => $sender['key'],
            'address' => $sender['address'],
            'displayName' => $sender['display_name'],
            'replyTo' => $sender['reply_to'] ?? null,
            'domain' => $sender['domain'],
        ];
    }

    private static function eventFromWire(array $event): array
    {
        return [
            'type' => $event['type'],
            'recipients' => $event['recipients'],
            'occurredAt' => $event['occurred_at'],
            'reasonKey' => $event['reason_key'] ?? null,
            'detail' => $event['detail'] ?? [],
        ];
    }
}
