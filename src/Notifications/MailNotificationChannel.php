<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Notifications;

use Infocyph\TalkingBytes\Email\EmailMessage;

/**
 * Application notification channel implementation registered by service composition.
 *
 * @api
 */
final readonly class MailNotificationChannel implements NotificationChannel
{
    public function __construct(private Mailer $mailer) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    #[\Override]
    public function send(
        NotificationRecipient $recipient,
        Notification $notification,
        mixed $payload,
    ): mixed {
        $message = is_array($payload) ? ($payload['message'] ?? null) : $payload;
        $profile = is_array($payload) ? ($payload['profile'] ?? null) : null;
        if (!$message instanceof EmailMessage || ($profile !== null && (!is_string($profile) || trim($profile) === ''))) {
            throw new \InvalidArgumentException('Mail notification payload requires a native EmailMessage and an optional non-empty sender profile.');
        }

        $recipients = $this->recipients($recipient->routeNotificationFor('mail', $notification));
        if ($recipients === []) {
            throw new \LogicException('Mail notification recipient has no mail route.');
        }

        return $this->mailer->send($message->withTo(...$recipients), $profile);
    }

    /**
     * @return list<string>
     * @throws \InvalidArgumentException
     */
    private function recipients(mixed $route): array
    {
        if (is_string($route)) {
            $route = [$route];
        }
        if (!is_array($route)) {
            return [];
        }

        $recipients = [];
        foreach ($route as $address) {
            if (!is_string($address) || trim($address) === '') {
                throw new \InvalidArgumentException('Mail notification routes must be non-empty mailbox strings.');
            }
            $recipients[] = trim($address);
        }

        return array_values(array_unique($recipients));
    }
}
