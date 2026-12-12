<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Internal;

use Infocyph\Foundation\Auth\Adapter\TalkingBytes\AuthNotificationMapper;
use Infocyph\Foundation\Auth\Adapter\TalkingBytes\TalkingBytesAuthNotifier;
use Infocyph\Foundation\Auth\Contract\Notification\AuthNotifierInterface;
use Infocyph\Foundation\Auth\Contract\Storage\AccountProviderInterface;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthNotificationDriver;
use Infocyph\Foundation\Auth\Support\CollectingAuthNotifier;
use Infocyph\Foundation\Notifications\EmailProfiles;
use Infocyph\Foundation\Notifications\NotificationTemplateRegistry;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\TalkingBytes\Email\Emailer;

final readonly class AuthNotificationRegistrar extends AbstractAuthRegistrar
{
    /**
     * @param list<string> $criticalTypes
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    public static function talkingBytes(
        EmailProfiles $profiles,
        AuthNotificationMapper $mapper,
        AccountProviderInterface $accounts,
        array $criticalTypes,
        bool $failSilently,
        ?string $from,
    ): AuthNotifierInterface {
        return new TalkingBytesAuthNotifier(
            emailer: $profiles->authEmailer(),
            mapper: $mapper,
            accounts: $accounts,
            criticalTypes: $criticalTypes,
            failSilently: $failSilently,
            from: $from,
        );
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public function register(AuthDriverResolver $drivers): void
    {
        if ($drivers->notifications() === AuthNotificationDriver::TALKINGBYTES) {
            $this->requirePackage(Emailer::class, 'infocyph/talkingbytes', 'execution.communication');
            $this->recipe(AuthNotificationMapper::class, AuthNotificationMapper::class, [
                $this->ref(NotificationTemplateRegistry::class),
            ]);
            $this->staticRecipe(
                AuthNotifierInterface::class,
                self::class,
                'talkingBytes',
                [
                    $this->ref(EmailProfiles::class),
                    $this->ref(AuthNotificationMapper::class),
                    $this->ref(AccountProviderInterface::class),
                    $this->criticalTypes(),
                    $this->boolConfig('notifications.auth.fail_silently', false),
                    $this->notificationFrom(),
                ],
                LifetimeEnum::Scoped,
            );

            return;
        }

        $this->recipe(
            AuthNotifierInterface::class,
            CollectingAuthNotifier::class,
            lifetime: LifetimeEnum::Scoped,
        );
    }

    /** @return list<string> */
    private function criticalTypes(): array
    {
        return ValueNormalizer::stringList($this->config->get('notifications.auth.critical_types', []));
    }

    private function notificationFrom(): ?string
    {
        return ValueNormalizer::nullableString($this->config->get('notifications.auth.from'))
            ?? ValueNormalizer::nullableString($this->config->get('notifications.email.default_from'));
    }
}
