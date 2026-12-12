<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\TalkingBytes;

use Infocyph\Foundation\Auth\Account\Account;
use Infocyph\Foundation\Auth\Account\AccountInterface;
use Infocyph\Foundation\Auth\Account\AccountStatus;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Notification\AuthNotification;
use Infocyph\Foundation\Auth\Notification\AuthNotificationType;
use Infocyph\TalkingBytes\Email\Emailer;
use Infocyph\TalkingBytes\Email\ValueObject\EmailAddress;

/**
 * Native TalkingBytes authentication notification adapter.
 *
 * @api
 */
final readonly class TalkingBytesAuthNotifier implements AuthNotifierInterface
{
    /**
     * @param list<string> $criticalTypes
     */
    public function __construct(
        private Emailer $emailer,
        private AuthNotificationMapper $mapper,
        private AccountProviderInterface $accounts,
        private array $criticalTypes = [],
        private bool $failSilently = false,
        private ?string $from = null,
    ) {}

    /**
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \InvalidArgumentException
     * @throws \Infocyph\TalkingBytes\Email\Exception\InvalidHeaderValueException
     */
    #[\Override]
    public function send(AuthNotification $notification): void
    {
        $recipient = $this->resolveRecipient($notification);
        if ($recipient === null) {
            return;
        }

        $result = $this->emailer->send($this->mapper->toEmail($notification, $recipient, $this->from));

        if (!$result->successful) {
            $message = $result->error ?? 'Failed to send auth notification.';

            if ($this->shouldThrow($notification)) {
                throw new \RuntimeException($message);
            }

            error_log(sprintf(
                '[foundation.auth.notification] %s (%s)',
                $message,
                $notification->type->value,
            ));
        }
    }

    private function accountRecipient(AuthNotification $notification): ?string
    {
        $account = $notification->accountId === null ? null : $this->accounts->findById($notification->accountId);

        return $account !== null && $account->id() === $notification->accountId ? $this->storedAddress($account) : null;
    }

    private function isCriticalByDefault(AuthNotificationType $type): bool
    {
        return in_array($type, [
            AuthNotificationType::PASSWORD_RESET_REQUESTED,
            AuthNotificationType::EMAIL_VERIFICATION_REQUESTED,
            AuthNotificationType::PASSWORDLESS_LOGIN_REQUESTED,
            AuthNotificationType::MFA_CHALLENGE_REQUESTED,
        ], true);
    }

    /**
     * Account-linked notifications resolve the recipient from authoritative account
     * state, including the explicit destination of verification notifications.
     */
    private function passwordlessRecipient(AuthNotification $notification): ?string
    {
        $account = $notification->accountId === null ? null : $this->accounts->findById($notification->accountId);
        if ($account === null || $account->id() !== $notification->accountId || $account->status() !== AccountStatus::ACTIVE
            || $account->securityEpoch() < 1 || $account->securityEpoch() !== ($notification->payload['security_epoch'] ?? null)
            || $account->identifier() !== ($notification->payload['identifier'] ?? null)
        ) {
            return null;
        }

        $recipient = $this->storedAddress($account);

        return $recipient !== null && $recipient === ($notification->payload['destination'] ?? null) ? $recipient : null;
    }

    /** @throws \RuntimeException */
    private function resetRecipient(AuthNotification $notification): string
    {
        $account = $notification->accountId === null ? null : $this->accounts->findById($notification->accountId);
        if ($account === null || $account->id() !== $notification->accountId) {
            throw new \RuntimeException('Password reset requires an existing account recipient.');
        }
        $recipient = $this->storedAddress($account);
        if ($recipient === null) {
            throw new \RuntimeException('Password reset account has no valid trusted email recipient.');
        }
        $destination = Account::emailDestination($account->identifier(), $account->metadata());
        if (!$account->status()->allowsPasswordReset() || $account->securityEpoch() < 1
            || $account->securityEpoch() !== ($notification->payload['security_epoch'] ?? null)
            || $destination !== ($notification->payload['destination'] ?? null)
        ) {
            throw new \RuntimeException('Password reset recipient or account epoch changed.');
        }

        return $recipient;
    }

    /** @throws \RuntimeException */
    private function resolveRecipient(AuthNotification $notification): ?string
    {
        return match ($notification->type) {
            AuthNotificationType::EMAIL_VERIFICATION_REQUESTED => $this->verificationRecipient($notification),
            AuthNotificationType::PASSWORD_RESET_REQUESTED => $this->resetRecipient($notification),
            AuthNotificationType::PASSWORDLESS_LOGIN_REQUESTED => $this->passwordlessRecipient($notification),
            default => $this->accountRecipient($notification),
        };
    }

    private function shouldThrow(AuthNotification $notification): bool
    {
        if ($this->failSilently) {
            return false;
        }

        return in_array($notification->type->value, $this->criticalTypes, true)
            || $this->isCriticalByDefault($notification->type);
    }

    private function storedAddress(AccountInterface $account): ?string
    {
        $email = Account::emailDestination($account->identifier(), $account->metadata());
        if ($email === null) {
            return null;
        }

        try {
            return EmailAddress::fromMailbox($email)->email;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function verificationRecipient(AuthNotification $notification): string
    {
        $email = $notification->payload['email'] ?? null;
        if (!is_string($email) || $email === '') {
            throw new \RuntimeException('Email verification requires an explicit destination.');
        }

        try {
            $recipient = EmailAddress::fromMailbox($email)->email;
        } catch (\InvalidArgumentException $exception) {
            throw new \RuntimeException('Email verification destination is invalid.', 0, $exception);
        }

        $account = $notification->accountId === null
            ? null
            : $this->accounts->findById($notification->accountId);
        if ($account === null || $account->id() !== $notification->accountId) {
            throw new \RuntimeException('Email verification requires an account-stored destination.');
        }
        $trusted = $this->storedAddress($account);
        if ($trusted === null || strcasecmp($trusted, $recipient) !== 0) {
            throw new \RuntimeException('Email verification requires an account-stored destination.');
        }
        if ($account->securityEpoch() < 1 || $account->securityEpoch() !== ($notification->payload['security_epoch'] ?? null)) {
            throw new \RuntimeException('Email verification account epoch changed or is missing.');
        }

        return $recipient;
    }
}
