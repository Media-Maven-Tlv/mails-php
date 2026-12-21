<?php

declare(strict_types=1);

namespace MediaMaven\Mails\Tests\Laravel;

use Illuminate\Container\Container;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Facade;
use MediaMaven\Mails\Laravel\MailsServiceProvider;
use MediaMaven\Mails\Laravel\MailsTransport;
use MediaMaven\Mails\MailsClient;
use MediaMaven\Mails\Tests\FakeExecutor;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class MailsTransportTest extends TestCase
{
    private function transport(FakeExecutor $executor): MailsTransport
    {
        return new MailsTransport(new MailsClient('https://mails.test', 'mmail_live_key', null, $executor));
    }

    private static function accepted(): FakeExecutor
    {
        return FakeExecutor::replying(['id' => 'msg_1', 'status' => 'queued']);
    }

    public function testConvertsEmailFieldsAndAttachmentsToTheSendRequest(): void
    {
        $executor = self::accepted();
        $email = (new Email())
            ->from(new Address('sender@acme.test', 'Acme'))
            ->to('a@x.test', 'b@x.test')
            ->cc('cc@x.test')
            ->bcc('bcc@x.test')
            ->replyTo('reply@acme.test')
            ->subject('Hello')
            ->html('<p>Hi</p>')
            ->text('Hi')
            ->attach("%PDF-\x00\xff", 'a.pdf', 'application/pdf');

        $this->transport($executor)->send($email);

        $request = $executor->last();
        $this->assertSame('https://mails.test/v1/emails', $request['url']);
        $this->assertEquals([
            'from' => '"Acme" <sender@acme.test>', // Symfony quotes display names
            'to' => ['a@x.test', 'b@x.test'],
            'cc' => ['cc@x.test'],
            'bcc' => ['bcc@x.test'],
            'reply_to' => ['reply@acme.test'],
            'subject' => 'Hello',
            'html' => '<p>Hi</p>',
            'text' => 'Hi',
            'attachments' => [['filename' => 'a.pdf', 'content' => base64_encode("%PDF-\x00\xff"), 'content_type' => 'application/pdf']],
        ], $executor->lastJson());
    }

    public function testRecipientsComeFromTheEnvelopeNotTheHeaders(): void
    {
        $executor = self::accepted();
        $email = (new Email())->from('sender@acme.test')->to('a@x.test')->cc('c1@x.test', 'c2@x.test')->subject('s')->text('t');
        // The envelope has its own sender, drops c2 and adds a recipient that is in no header (a Laravel-level BCC).
        $envelope = new Envelope(new Address('bounce@acme.test'), [new Address('a@x.test'), new Address('c1@x.test'), new Address('hidden@x.test')]);

        $this->transport($executor)->send($email, $envelope);

        $json = $executor->lastJson();
        $this->assertSame('bounce@acme.test', $json['from']);
        $this->assertSame(['a@x.test'], $json['to']);
        $this->assertSame(['c1@x.test'], $json['cc']);
        $this->assertSame(['hidden@x.test'], $json['bcc']);
    }

    public function testAddressInToAndCcIsSentOnceWhenTheEnvelopeListsItOnce(): void
    {
        $executor = self::accepted();
        $email = (new Email())->from('sender@acme.test')->to('a@x.test')->cc('a@x.test')->subject('s')->text('t');
        $envelope = new Envelope(new Address('sender@acme.test'), [new Address('a@x.test')]);

        $this->transport($executor)->send($email, $envelope);

        $json = $executor->lastJson();
        $this->assertSame(['a@x.test'], $json['to']);
        $this->assertSame(['a@x.test'], $json['cc']);
        $this->assertArrayNotHasKey('bcc', $json);
    }

    public function testSuccessfulSendSetsTheApiIdAsMessageId(): void
    {
        $sent = $this->transport(self::accepted())->send((new Email())->from('sender@acme.test')->to('a@x.test')->subject('s')->text('t'));

        $this->assertSame('msg_1', $sent->getMessageId());
    }

    public function testApiErrorsAreWrappedAsTransportExceptions(): void
    {
        $executor = FakeExecutor::replying(['error' => ['code' => 'domain_not_verified', 'message' => 'Verify the domain first']], 403);

        try {
            $this->transport($executor)->send((new Email())->from('sender@acme.test')->to('a@x.test')->subject('s')->text('t'));
            $this->fail('Expected a TransportException');
        } catch (TransportExceptionInterface $e) {
            $this->assertInstanceOf(TransportException::class, $e);
            $this->assertStringContainsString('domain_not_verified', $e->getMessage());
            $this->assertStringContainsString('Verify the domain first', $e->getMessage());
            $this->assertInstanceOf(\MediaMaven\Mails\MailsApiException::class, $e->getPrevious());
        }
    }

    public function testToStringNamesTheTransport(): void
    {
        $this->assertSame('maven-mails', (string) $this->transport(self::accepted()));
    }

    public function testServiceProviderRegistersTheMavenMailsDriver(): void
    {
        $app = new Container();
        $app->instance('mail.manager', $manager = new MailManager($app));
        Facade::setFacadeApplication($app);
        try {
            (new MailsServiceProvider($app))->boot();

            $transport = $manager->createSymfonyTransport(['transport' => 'maven-mails', 'api_key' => 'k', 'api_url' => 'https://mails.test']);

            $this->assertInstanceOf(MailsTransport::class, $transport);
        } finally {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
        }
    }

    public function testTheTrackHeaderTurnsTrackingOnOrOffAndIsNotSentOn(): void
    {
        foreach ([['1', true], ['false', false]] as [$value, $expected]) {
            $executor = self::accepted();
            $email = (new Email())->from('no-reply@acme.test')->to('dana@example.test')->subject('Hi')->html('<p>Hi</p>');
            $email->getHeaders()->addTextHeader('X-Maven-Track', $value);
            $this->transport($executor)->send($email);
            $this->assertSame($expected, $executor->lastJson()['track']);
            $this->assertArrayNotHasKey('headers', $executor->lastJson());
        }
        $executor = self::accepted();
        $this->transport($executor)->send((new Email())->from('no-reply@acme.test')->to('dana@example.test')->subject('Hi')->text('Hi'));
        $this->assertArrayNotHasKey('track', $executor->lastJson());
    }
}
