<?php

declare(strict_types=1);

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Notifications\EmailProfiles;
use Infocyph\Foundation\Notifications\Mailer;
use Infocyph\Foundation\Notifications\MailNotificationChannel;
use Infocyph\Foundation\Notifications\Notification;
use Infocyph\Foundation\Notifications\NotificationRecipient;
use Infocyph\TalkingBytes\Core\Result\CommunicationResult;
use Infocyph\Runwire\Exception\CancelledException;
use Infocyph\Runwire\RequestContext;
use Infocyph\Runwire\Runtime\Enum\CancellationReason;
use Infocyph\Runwire\RuntimeContext;
use Infocyph\TalkingBytes\Email\EmailMailboxFactory;
use Infocyph\TalkingBytes\Email\EmailMessage;
use Infocyph\TalkingBytes\Email\EmailReceiverFactory;
use Infocyph\TalkingBytes\Email\EmailSenderFactory;
use Infocyph\TalkingBytes\Email\Enum\BounceType;
use Infocyph\TalkingBytes\Email\Mailbox\Mailbox;
use Infocyph\TalkingBytes\Email\Parser\AuthenticationResultsParser;
use Infocyph\TalkingBytes\Email\Parser\BounceParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;

beforeEach(function (): void {
    expect(class_exists(EmailMessage::class))->toBeTrue();
});

it('exposes the broader TalkingBytes email stack through thin Foundation profiles', function (): void {
    $root = dirname(__DIR__, 2);
    $temporaryRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . '/foundation-talkingbytes-' . bin2hex(random_bytes(5));
    $spoolDirectory = $temporaryRoot . '/inbound';
    $processingDirectory = $temporaryRoot . '/processing';
    $processedDirectory = $temporaryRoot . '/processed';
    $failedDirectory = $temporaryRoot . '/failed';
    $rawInbound = <<<MAIL
From: Sender <sender@example.test>
To: User <user@example.test>
Subject: Inbound hello
Message-ID: <message@example.test>
Authentication-Results: mx.example.test; dkim=pass header.d=example.test; spf=pass smtp.mailfrom=example.test
Date: Tue, 01 Jul 2026 12:00:00 +0000
Content-Type: text/plain; charset=UTF-8

Hello inbound
MAIL;
    $rawBounce = <<<MAIL
From: MAILER-DAEMON@example.test
To: sender@example.test
Subject: Mail delivery failed
Content-Type: text/plain; charset=UTF-8

550 5.1.1 user unknown user@example.test
MAIL;

    foreach ([$spoolDirectory, $processingDirectory, $processedDirectory, $failedDirectory] as $directory) {
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
    }
    file_put_contents($spoolDirectory . '/message-001.eml', str_replace("\n", "\r\n", $rawInbound));

    $app = Foundation::web([
        'base_path' => $root,
        '_config_cache' => false,
        'notifications' => [
            'email' => [
                'default_sender' => 'default',
                'senders' => [
                    'default' => ['transport' => 'fake'],
                ],
                'transports' => [
                    'fake' => ['driver' => 'fake'],
                ],
                'receivers' => [
                    'spool' => [
                        'default' => [
                            'directory' => $spoolDirectory,
                            'processingDirectory' => $processingDirectory,
                            'extension' => 'eml',
                            'lockBeforeRead' => true,
                            'maxMessages' => 10,
                            'moveAfterRead' => $processedDirectory,
                            'failedDirectory' => $failedDirectory,
                        ],
                    ],
                ],
                'mailboxes' => [
                    'imap' => [
                        'default' => [
                            'host' => 'imap.example.test', 'port' => 993, 'security' => 'ssl',
                            'username' => 'demo@example.test', 'password' => 'test-password',
                            'timeoutSeconds' => 10, 'defaultFolder' => 'INBOX',
                        ],
                    ],
                    'pop3' => [
                        'default' => [
                            'host' => 'pop3.example.test', 'port' => 995, 'security' => 'ssl',
                            'username' => 'demo@example.test', 'password' => 'test-password',
                            'timeoutSeconds' => 10,
                        ],
                    ],
                ],
            ],
        ],
    ])->boot();

    $profiles = $app->make(EmailProfiles::class);

    try {
        $emailer = $profiles->sender();
        $emailer->send(
            EmailMessage::new()
                ->from('sender@example.test')
                ->to('user@example.test')
                ->subject('Framework Mail')
                ->text('Hello from Foundation'),
        );
        $emailer->assertable()->assertSentCount(1);
        $emailer->assertable()->assertSentTo('user@example.test');
        $emailer->assertable()->assertSentSubject('Framework Mail');

        $parser = $app->make(RawEmailParser::class);
        $parsed = $parser->parse(
            str_replace("\n", "\r\n", $rawInbound),
            ['source' => 'feature-test'],
        );
        expect($parsed->subject)->toBe('Inbound hello')
            ->and($parsed->fromEmail())->toBe('sender@example.test');

        $authResults = $app->make(AuthenticationResultsParser::class)->parse(
            $parsed->header('Authentication-Results'),
        );
        expect($authResults->passedDkim())->toBeTrue()
            ->and($authResults->passedSpf())->toBeTrue();

        $bounceEmail = $parser->parse(
            str_replace("\n", "\r\n", $rawBounce),
            ['source' => 'feature-bounce'],
        );
        $bounce = $app->make(BounceParser::class)->parse($bounceEmail);
        \PHPUnit\Framework\Assert::assertNotNull($bounce);
        expect($bounce->type)->toBe(BounceType::UserUnknown)
            ->and($bounce->recipient)->toBe('user@example.test');

        $receiver = $profiles->spoolReceiver();
        $peeked = $receiver->peek();
        $received = $receiver->receive();
        expect($peeked?->subject)->toBe('Inbound hello')
            ->and($received?->subject)->toBe('Inbound hello')
            ->and($received?->metadata['source'] ?? null)->toBe('spool')
            ->and(glob($processedDirectory . '/*.eml'))->not->toBeFalse()->not->toBeEmpty();

        expect($app->make(EmailMailboxFactory::class))->toBe($app->make(EmailMailboxFactory::class))
            ->and($app->make(EmailReceiverFactory::class))->toBe($app->make(EmailReceiverFactory::class))
            ->and($app->make(EmailSenderFactory::class))->toBe($app->make(EmailSenderFactory::class))
            ->and($profiles->imapMailbox())->not->toBe($profiles->imapMailbox())
            ->and($profiles->pop3Mailbox())->not->toBe($profiles->pop3Mailbox());

        // The immutable native factories are recreated for each borrowed host
        // scope; a cancelled request may not mint new sender/receiver/mailbox
        // operations or poison later ordinary synchronous operations.
        $runtime = RuntimeContext::standalone();
        $hostRequest = RequestContext::create($runtime);

        try {
            CacheRunwire::share($hostRequest, null, static function () use ($profiles, $hostRequest): void {
                expect(CacheRunwire::current()?->request)->toBe($hostRequest)
                    ->and($profiles->sender())->not->toBe($profiles->sender())
                    ->and($profiles->spoolReceiver())->not->toBe($profiles->spoolReceiver())
                    ->and($profiles->imapMailbox())->not->toBe($profiles->imapMailbox())
                    ->and($profiles->pop3Mailbox())->not->toBe($profiles->pop3Mailbox());

                $hostRequest->cancel(CancellationReason::HOST_CANCELLED);
                expect(fn(): object => $profiles->sender())->toThrow(CancelledException::class)
                    ->and(fn(): object => $profiles->spoolReceiver())->toThrow(CancelledException::class)
                    ->and(fn(): object => $profiles->imapMailbox())->toThrow(CancelledException::class)
                    ->and(fn(): object => $profiles->pop3Mailbox())->toThrow(CancelledException::class);
            }, $runtime);
        } finally {
            $hostRequest->complete();
        }

        expect(CacheRunwire::current())->toBeNull()
            ->and($profiles->sender())->not->toBe($profiles->sender())
            ->and($profiles->spoolReceiver())->not->toBe($profiles->spoolReceiver())
            ->and($profiles->imapMailbox())->not->toBe($profiles->imapMailbox())
            ->and($profiles->pop3Mailbox())->not->toBe($profiles->pop3Mailbox());
    } finally {
        talkingBytesRemoveDirectory($temporaryRoot);
    }
});

it('uses native email messages for direct and profile-selected application notifications', function (): void {
    $app = Foundation::web([
        'notifications' => ['email' => [
            'default_sender' => 'default',
            'default_from' => 'sender@example.test',
            'senders' => [
                'default' => ['transport' => 'fake'],
                'selected' => ['transport' => 'fake'],
            ],
            'transports' => ['fake' => ['driver' => 'fake']],
        ]],
    ]);
    $message = EmailMessage::new()->to('user@example.test')->subject('Native mail')->text('Body');
    expect($app->make(Mailer::class)->send($message)->successful)->toBeTrue();

    $notification = new class implements Notification, NotificationRecipient {
        /** @return array<string, mixed> */
        #[\Override]
        public function channels(NotificationRecipient $recipient): array
        {
            unset($recipient);

            return [];
        }

        #[\Override]
        public function routeNotificationFor(string $channel, Notification $notification): string
        {
            unset($channel, $notification);

            return 'recipient@example.test';
        }
    };
    $channel = $app->make(MailNotificationChannel::class);
    $result = $channel->send($notification, $notification, ['message' => $message, 'profile' => 'selected']);
    \PHPUnit\Framework\Assert::assertInstanceOf(CommunicationResult::class, $result);
    expect($result->successful)->toBeTrue()
        ->and(fn(): mixed => $channel->send($notification, $notification, ['message' => $message, 'profile' => 1]))
        ->toThrow(InvalidArgumentException::class);
});

function talkingBytesRemoveDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $items = scandir($directory);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            talkingBytesRemoveDirectory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($directory);
}
