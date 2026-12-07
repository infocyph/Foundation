<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Communication;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\TalkingBytes\Grpc\GrpcInboundDispatcher;
use Infocyph\TalkingBytes\Http\HttpClient;
use Infocyph\TalkingBytes\Http\HttpClientConfig;
use Infocyph\TalkingBytes\Webhook\WebhookReceiver;
use Infocyph\TalkingBytes\Webhook\WebhookSender;
use Infocyph\TalkingBytes\Webhook\WebhookVerifier;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider, selected through Foundation composition.
 *
 * @api
 */
final class CommunicationServiceProvider extends ServiceProvider
{
    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if (!class_exists(HttpClient::class)) {
            throw new \LogicException(
                'Foundation communication services require infocyph/talkingbytes; run "php infbyte module:install execution.communication".',
            );
        }

        $builder->factory(CommunicationProfiles::class, FactoryDefinition::construct(
            CommunicationProfiles::class,
            [new ServiceReference(ConfigRepository::class)],
        ));
        $builder->factory(HttpClientConfig::class, FactoryDefinition::staticFactory(
            CommunicationGraphFactory::class,
            'httpConfig',
            [new ServiceReference(CommunicationProfiles::class)],
        ));
        $builder->factory(
            HttpClient::class,
            FactoryDefinition::staticFactory(
                CommunicationGraphFactory::class,
                'http',
                [new ServiceReference(CommunicationProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->factory(
            WebhookSender::class,
            FactoryDefinition::staticFactory(
                CommunicationGraphFactory::class,
                'webhookSender',
                [new ServiceReference(CommunicationProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->factory(WebhookVerifier::class, FactoryDefinition::staticFactory(
            CommunicationGraphFactory::class,
            'webhookVerifier',
            [new ServiceReference(CommunicationProfiles::class)],
        ));
        $this->registerWebhookReceiver($builder, $context);
        $this->registerGrpcDispatcher($builder, $context);
        $builder->factory(GrpcInboundWorker::class, FactoryDefinition::construct(
            GrpcInboundWorker::class,
            [
                new ServiceReference(ContainerInterface::class),
                new ServiceReference(ConfigRepository::class),
            ],
        ));

        $builder->alias('foundation.communication', CommunicationProfiles::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     */
    private function registerGrpcDispatcher(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $communication = $context->config['communication'] ?? null;
        $communication = is_array($communication) ? $communication : [];
        $grpc = $communication['grpc'] ?? null;
        $grpc = is_array($grpc) ? $grpc : [];
        $inbound = $grpc['inbound'] ?? null;
        $inbound = is_array($inbound) ? $inbound : [];
        $handlers = $inbound['handlers'] ?? null;
        $handlers = is_array($handlers) ? $handlers : [];

        $builder->factory(
            GrpcInboundDispatcher::class,
            FactoryDefinition::staticFactory(
                CommunicationGraphFactory::class,
                'grpcInbound',
                [
                    new ServiceReference(CommunicationProfiles::class),
                    new ServiceReference(ContainerInterface::class),
                    $handlers,
                ],
            ),
            LifetimeEnum::Scoped,
        );
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function registerWebhookReceiver(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        $communication = $context->config['communication'] ?? null;
        $communication = is_array($communication) ? $communication : [];
        $webhooks = $communication['webhooks'] ?? null;
        $webhooks = is_array($webhooks) ? $webhooks : [];
        $profile = $webhooks['default_inbound'] ?? 'default';
        $profile = is_string($profile) && trim($profile) !== '' ? trim($profile) : 'default';
        $inbound = $webhooks['inbound'] ?? null;
        $inbound = is_array($inbound) ? $inbound : [];
        $profileConfig = is_array($inbound[$profile] ?? null) ? $inbound[$profile] : [];
        $replay = ValueNormalizer::associativeArray($profileConfig['replay'] ?? []);
        $app = is_array($context->config['app'] ?? null) ? $context->config['app'] : [];
        $production = ($app['env'] ?? null) === 'production';
        $enabled = ValueNormalizer::bool($replay['enabled'] ?? null, $production);

        if ($production && !$enabled) {
            throw new \LogicException('Production WebhookReceiver requires replay protection.');
        }
        if (!$enabled) {
            $builder->factory(WebhookReceiver::class, FactoryDefinition::staticFactory(
                CommunicationGraphFactory::class,
                'webhookReceiver',
                [
                    new ServiceReference(CommunicationProfiles::class),
                    new ServiceReference(ConfigRepository::class),
                ],
            ));

            return;
        }
        if (!$context->permitsCapability('cache')) {
            throw new \LogicException(
                'Webhook replay protection requires the Foundation cache capability.',
            );
        }

        $builder->factory(WebhookReceiver::class, FactoryDefinition::staticFactory(
            CommunicationGraphFactory::class,
            'protectedWebhookReceiver',
            [
                new ServiceReference(CommunicationProfiles::class),
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(ContainerInterface::class),
            ],
        ));
    }
}
