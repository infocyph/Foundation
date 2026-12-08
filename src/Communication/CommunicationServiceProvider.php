<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Communication;

use Infocyph\CacheLayer\Cache\CacheInterface;
use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Cache\CacheManager;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\TalkingBytes\Grpc\GrpcInboundDispatcher;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundHandlerInterface;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundRequest;
use Infocyph\TalkingBytes\Grpc\Receiver\GrpcInboundResponse;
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
     * @throws \InvalidArgumentException
     */
    public static function grpcInbound(
        CommunicationProfiles $profiles,
        ContainerInterface $services,
        mixed $configured,
    ): GrpcInboundDispatcher {
        if (!is_array($configured)) {
            throw new \InvalidArgumentException('communication.grpc.inbound.handlers must be a method-to-service map.');
        }

        $handlers = [];
        foreach (array_keys($configured) as $method) {
            if (!is_string($method) || trim($method) === '' || !is_string($configured[$method]) || trim($configured[$method]) === '') {
                throw new \InvalidArgumentException(
                    'communication.grpc.inbound.handlers must map non-empty method names to service identifiers.',
                );
            }

            $service = $configured[$method];
            $handlers[$method] = static fn(GrpcInboundRequest $request): GrpcInboundResponse => self::invokeGrpcHandler($services, $service, $request);
        }

        return $profiles->grpcInbound($handlers);
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    public static function http(CommunicationProfiles $profiles): HttpClient
    {
        return $profiles->http();
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function httpConfig(CommunicationProfiles $profiles): HttpClientConfig
    {
        return $profiles->httpConfig();
    }

    /**
     * @throws \LogicException
     */
    public static function protectedWebhookReceiver(
        CommunicationProfiles $profiles,
        ConfigRepository $config,
        ContainerInterface $services,
    ): WebhookReceiver {
        $profile = $config->get('communication.webhooks.default_inbound', 'default');
        $profile = is_string($profile) && trim($profile) !== '' ? trim($profile) : 'default';
        $configured = $config->get('communication.webhooks.inbound.' . $profile, []);
        $configured = is_array($configured) ? $configured : [];
        $replay = ValueNormalizer::associativeArray($configured['replay'] ?? []);
        $store = $replay['store'] ?? $config->get('cache.default');
        $store = is_string($store) && trim($store) !== '' ? trim($store) : null;
        if ($store === null) {
            throw new \LogicException('Webhook replay protection requires a configured CacheLayer store.');
        }

        $ttl = max(1, ValueNormalizer::int($replay['ttl_seconds'] ?? null, 86_400));
        $replayStore = new CacheLayerWebhookReplayStore(static function () use ($services, $store): CacheInterface {
            $cache = $services->get(CacheManager::class);
            if (!$cache instanceof CacheManager) {
                throw new \LogicException('Webhook replay CacheManager binding is invalid.');
            }

            return $cache->store($store);
        });

        return $profiles->webhookReceiver($profile, $replayStore, $ttl);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function webhookReceiver(
        CommunicationProfiles $profiles,
        ConfigRepository $config,
    ): WebhookReceiver {
        $profile = $config->get('communication.webhooks.default_inbound', 'default');
        $profile = is_string($profile) && trim($profile) !== '' ? trim($profile) : 'default';

        return $profiles->webhookReceiver($profile);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \RuntimeException
     */
    public static function webhookSender(CommunicationProfiles $profiles): WebhookSender
    {
        return $profiles->webhookSender();
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function webhookVerifier(CommunicationProfiles $profiles): WebhookVerifier
    {
        return $profiles->webhookVerifier();
    }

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
            self::class,
            'httpConfig',
            [new ServiceReference(CommunicationProfiles::class)],
        ));
        $builder->factory(
            HttpClient::class,
            FactoryDefinition::staticFactory(
                self::class,
                'http',
                [new ServiceReference(CommunicationProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->factory(
            WebhookSender::class,
            FactoryDefinition::staticFactory(
                self::class,
                'webhookSender',
                [new ServiceReference(CommunicationProfiles::class)],
            ),
            LifetimeEnum::Scoped,
        );
        $builder->factory(WebhookVerifier::class, FactoryDefinition::staticFactory(
            self::class,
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
     * @throws \InvalidArgumentException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private static function invokeGrpcHandler(
        ContainerInterface $services,
        string $service,
        GrpcInboundRequest $request,
    ): GrpcInboundResponse {
        $handler = $services->get($service);
        if ($handler instanceof GrpcInboundHandlerInterface) {
            return $handler->handle($request);
        }
        if (!is_callable($handler)) {
            throw new \InvalidArgumentException(sprintf(
                'Configured gRPC handler service "%s" must be callable or implement %s.',
                $service,
                GrpcInboundHandlerInterface::class,
            ));
        }
        $response = $handler($request);

        return $response instanceof GrpcInboundResponse
            ? $response
            : throw new \UnexpectedValueException('Configured gRPC handlers must return GrpcInboundResponse.');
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
                self::class,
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
                self::class,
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
            self::class,
            'protectedWebhookReceiver',
            [
                new ServiceReference(CommunicationProfiles::class),
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(ContainerInterface::class),
            ],
        ));
    }
}
