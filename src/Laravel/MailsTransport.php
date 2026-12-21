<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Laravel;

use MediaMaven\Mails\MailsApiException;
use MediaMaven\Mails\MailsClient;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Symfony Mailer transport (what Laravel's `Mail` uses) that sends through {@see MailsClient}.
 *
 * The sender and recipients are taken from the envelope, which is what the mailer decided to deliver to:
 * header addresses the envelope does not list are dropped, and envelope recipients that no header lists are sent as BCC.
 */
final class MailsTransport extends AbstractTransport
{
    public function __construct(private readonly MailsClient $client)
    {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();

        $recipients = $envelope->getRecipients();
        $to = self::onlyDelivered($email->getTo(), $recipients);
        $cc = self::onlyDelivered($email->getCc(), $recipients);
        $listed = [...$to, ...$cc];
        $bcc = array_values(array_filter(
            $recipients,
            static fn (Address $recipient) => !self::contains($listed, $recipient),
        ));

        $payload = array_filter([
            'from' => self::sender($email, $envelope->getSender())->toString(),
            'to' => self::strings($to),
            'cc' => self::strings($cc),
            'bcc' => self::strings($bcc),
            'replyTo' => self::strings($email->getReplyTo()),
            'subject' => $email->getSubject(),
            'html' => $email->getHtmlBody(),
            'text' => $email->getTextBody(),
            'attachments' => self::attachments($email),
        ], static fn ($value) => $value !== null && $value !== []);
        $track = self::track($email);
        if ($track !== null) {
            $payload['track'] = $track;
        }

        try {
            $result = $this->client->send($payload);
        } catch (MailsApiException $e) {
            throw new TransportException(sprintf('Maven Mails rejected the message (%s): %s', $e->errorCode, $e->getMessage()), 0, $e);
        }

        $message->setMessageId($result['id']);
    }

    public function __toString(): string
    {
        return 'maven-mails';
    }

    /**
     * The `X-Maven-Track` header as the API's `track`: `1`/`true` turns open and click tracking on for
     * this email, `0`/`false` off; absent (or anything else), the organization's default. Not sent on.
     */
    private static function track(Email $email): ?bool
    {
        $header = $email->getHeaders()->get('X-Maven-Track');
        if ($header === null) {
            return null;
        }
        return match (strtolower(trim($header->getBodyAsString()))) {
            '1', 'true', 'yes' => true,
            '0', 'false', 'no' => false,
            default => null,
        };
    }

    /** The From header's address when it is the envelope sender (keeps the display name), else the bare envelope sender. */
    private static function sender(Email $email, Address $envelopeSender): Address
    {
        foreach ($email->getFrom() as $from) {
            if (strcasecmp($from->getAddress(), $envelopeSender->getAddress()) === 0) {
                return $from;
            }
        }

        return $envelopeSender;
    }

    /**
     * @param Address[] $addresses
     * @param Address[] $recipients
     * @return list<Address>
     */
    private static function onlyDelivered(array $addresses, array $recipients): array
    {
        return array_values(array_filter($addresses, static fn (Address $address) => self::contains($recipients, $address)));
    }

    /** @param Address[] $addresses */
    private static function contains(array $addresses, Address $needle): bool
    {
        foreach ($addresses as $address) {
            if (strcasecmp($address->getAddress(), $needle->getAddress()) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Address[] $addresses
     * @return list<string>
     */
    private static function strings(array $addresses): array
    {
        return array_values(array_map(static fn (Address $address) => $address->toString(), $addresses));
    }

    /** @return list<array{filename: string, content: string, contentType: string}> */
    private static function attachments(Email $email): array
    {
        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            $attachments[] = [
                'filename' => $part->getFilename() ?? 'attachment',
                'content' => base64_encode($part->getBody()),
                'contentType' => $part->getContentType(),
            ];
        }

        return $attachments;
    }
}
