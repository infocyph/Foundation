<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Notifications;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Filesystem\PathManager;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\TalkingBytes\Email\Config\EmailLimits;
use Infocyph\TalkingBytes\Email\Dkim\DkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\Dkim\DkimVerifier;
use Infocyph\TalkingBytes\Email\Dkim\DnsDkimPublicKeyResolver;
use Infocyph\TalkingBytes\Email\Emailer;
use Infocyph\TalkingBytes\Email\EmailMailboxFactory;
use Infocyph\TalkingBytes\Email\EmailReceiverFactory;
use Infocyph\TalkingBytes\Email\EmailSenderFactory;
use Infocyph\TalkingBytes\Email\Parser\AuthenticationResultsParser;
use Infocyph\TalkingBytes\Email\Parser\BounceParser;
use Infocyph\TalkingBytes\Email\Parser\RawEmailParser;
use Infocyph\TalkingBytes\Email\Receiver\SpoolEmailReceiver;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class NotificationServiceProvider extends ServiceProvider
{
    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    public static function emailer(EmailProfiles $profiles): Emailer
    {
        return $profiles->sender();
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function emailLimits(ConfigRepository $config): EmailLimits
    {
        $limits = ValueNormalizer::associativeArray(
            $config->get('notifications.email.parsing.limits', []),
        );

        return EmailLimits::fromArray($limits);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public static function rawEmailParser(EmailLimits $limits): RawEmailParser
    {
        return new RawEmailParser(limits: $limits);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Infocyph\TalkingBytes\Email\Exception\EmailParseException
     */
    public static function spoolReceiver(EmailProfiles $profiles): SpoolEmailReceiver
    {
        return $profiles->spoolReceiver();
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        unset($context);

        $builder->factory(NotificationTemplateRegistry::class, FactoryDefinition::construct(
            NotificationTemplateRegistry::class,
            [new ServiceReference(ConfigRepository::class)],
        ));

        $mailAvailable = class_exists(Emailer::class);
        if ($mailAvailable) {
            $this->registerMail($builder);
        }

        $builder->factory(NotificationChannelRegistry::class, FactoryDefinition::construct(
            NotificationChannelRegistry::class,
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(ContainerInterface::class),
            ],
        ));
        $builder->factory(NotificationDispatcher::class, FactoryDefinition::construct(
            NotificationDispatcher::class,
            [new ServiceReference(NotificationChannelRegistry::class)],
        ));
        $builder->alias('foundation.notifications', NotificationDispatcher::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function registerMail(ContainerBuilder $builder): void
    {
        $builder->factory(EmailSenderFactory::class, FactoryDefinition::construct(EmailSenderFactory::class));
        $builder->factory(EmailReceiverFactory::class, FactoryDefinition::construct(EmailReceiverFactory::class));
        $builder->factory(EmailMailboxFactory::class, FactoryDefinition::construct(EmailMailboxFactory::class));
        $builder->factory(EmailLimits::class, FactoryDefinition::staticFactory(
            self::class,
            'emailLimits',
            [new ServiceReference(ConfigRepository::class)],
        ));
        $builder->factory(RawEmailParser::class, FactoryDefinition::staticFactory(
            self::class,
            'rawEmailParser',
            [new ServiceReference(EmailLimits::class)],
        ));
        $builder->factory(BounceParser::class, FactoryDefinition::construct(BounceParser::class));
        $builder->factory(
            AuthenticationResultsParser::class,
            FactoryDefinition::construct(AuthenticationResultsParser::class),
        );
        $builder->factory(
            DkimPublicKeyResolver::class,
            FactoryDefinition::construct(DnsDkimPublicKeyResolver::class),
        );
        $builder->factory(DkimVerifier::class, FactoryDefinition::construct(
            DkimVerifier::class,
            [new ServiceReference(DkimPublicKeyResolver::class)],
        ));

        $builder->factory(EmailProfiles::class, FactoryDefinition::construct(
            EmailProfiles::class,
            [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(PathManager::class),
                new ServiceReference(EmailSenderFactory::class),
                new ServiceReference(EmailReceiverFactory::class),
                new ServiceReference(EmailMailboxFactory::class),
                new ServiceReference(RawEmailParser::class),
            ],
        ));

        $builder->factory(
            Emailer::class,
            FactoryDefinition::staticFactory(
                self::class,
                'emailer',
                [new ServiceReference(EmailProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->factory(
            SpoolEmailReceiver::class,
            FactoryDefinition::staticFactory(
                self::class,
                'spoolReceiver',
                [new ServiceReference(EmailProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );

        $builder->factory(Mailer::class, FactoryDefinition::construct(
            Mailer::class,
            [new ServiceReference(EmailProfiles::class), new ServiceReference(ConfigRepository::class)],
        ));
        $builder->factory(MailNotificationChannel::class, FactoryDefinition::construct(
            MailNotificationChannel::class,
            [new ServiceReference(Mailer::class)],
        ));

        $builder->alias('foundation.notifications.emailer', Emailer::class);
        $builder->alias('foundation.email', Mailer::class);
    }
}
