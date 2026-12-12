<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Messaging;

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Event\ListenerMap;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Handler\HandlerMap;
use Infocyph\Omnibus\Integration\DBLayer\AfterCommitDispatcher;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerFailureStore;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerTransport;
use Infocyph\Omnibus\Integration\DBLayer\DBLayerWorkflowStore;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\MessageBus;
use Infocyph\Omnibus\Routing\Route;
use Infocyph\Omnibus\Routing\RouteMap;
use Infocyph\Omnibus\Scheduling\MessageFactoryMap;
use Infocyph\Omnibus\Serialization\EnvelopeSerializer;
use Infocyph\Omnibus\Serialization\JsonEnvelopeSerializer;
use Infocyph\Omnibus\Telemetry\ObservedTransport;
use Infocyph\Omnibus\Telemetry\TelemetrySink;
use Infocyph\Omnibus\Transport\InMemoryTransport;
use Infocyph\Omnibus\Transport\Sender;
use Infocyph\Omnibus\Transport\SyncTransport;
use Infocyph\Omnibus\Transport\Transport;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Omnibus\Workflow\AtomicWorkflowTransport;
use Infocyph\Omnibus\Workflow\WorkflowCoordinator;
use Infocyph\Omnibus\Workflow\WorkflowStore;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Generated runtime messaging capability factory entrypoint.
 *
 * @api
 */
final class MessagingGraphFactory
{
    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \LogicException
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     */
    public static function afterCommit(
        OmnibusDurableFactory $factory,
        MessageBus $bus,
    ): AfterCommitDispatcher {
        return $factory->afterCommit($bus);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public static function consumer(ConsumerFactory $factory): Consumer
    {
        return $factory->make();
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public static function durableFailureStore(
        OmnibusDurableFactory $factory,
        EnvelopeSerializer $serializer,
    ): DBLayerFailureStore {
        return $factory->failureStore($serializer);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \InvalidArgumentException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public static function durableSerializer(OmnibusDurableFactory $factory): JsonEnvelopeSerializer
    {
        return $factory->serializer();
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public static function durableTransport(
        OmnibusDurableFactory $factory,
        EnvelopeSerializer $serializer,
    ): DBLayerTransport {
        return $factory->transport($serializer);
    }

    /**
     * @throws \Infocyph\Foundation\Exception\ConfigurationException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Infocyph\DBLayer\Exceptions\ConnectionException
     * @throws \InvalidArgumentException
     */
    public static function durableWorkflowStore(
        OmnibusDurableFactory $factory,
        EnvelopeSerializer $serializer,
    ): DBLayerWorkflowStore {
        return $factory->workflowStore($serializer);
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function handlerInvoker(
        MessagingRuntimeResolver $resolver,
        HandlerMap $handlers,
        mixed $handlerMiddleware,
    ): HandlerInvoker {
        return new HandlerInvoker(
            $handlers,
            $resolver->handlerMiddleware($handlerMiddleware),
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function handlerMap(MessagingRuntimeResolver $resolver, mixed $configured): HandlerMap
    {
        return new HandlerMap($resolver->handlers($configured));
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function listenerMap(MessagingRuntimeResolver $resolver, mixed $configured): ListenerMap
    {
        return new ListenerMap($resolver->listeners($configured));
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function messageFactoryMap(
        MessagingRuntimeResolver $resolver,
        mixed $configured,
    ): MessageFactoryMap {
        return new MessageFactoryMap($resolver->scheduledMessages($configured));
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function routeMap(mixed $configured, mixed $default): RouteMap
    {
        if (!is_array($configured) || !is_array($default)) {
            throw new \InvalidArgumentException('Messaging routes and default route must be arrays.');
        }

        $routes = [];
        foreach ($configured as $message => $definition) {
            if (!is_string($message) || (!class_exists($message) && !interface_exists($message))) {
                throw new \InvalidArgumentException('Messaging route keys must be message class names.');
            }
            $routes[$message] = self::route($definition);
        }

        return new RouteMap($routes, self::route($default));
    }

    public static function runwireBinding(): RunwireBinding
    {
        $binding = new RunwireBinding();
        $binding->setRunwireContextProvider(RunwireIntegration::current(...));

        return $binding;
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function transports(
        ContainerInterface $services,
        bool $durableEnabled,
        SystemClock $clock = new SystemClock(),
    ): TransportRegistry {
        $definitions = [
            'sync' => SyncTransport::class,
            'memory' => InMemoryTransport::class,
        ];
        if ($durableEnabled) {
            $definitions['database'] = DBLayerTransport::class;
        }

        $transports = [];
        foreach ($definitions as $name => $id) {
            $transports[$name] = static function () use ($services, $id, $name, $clock): Sender {
                $transport = $services->get($id);
                if (!$transport instanceof Sender) {
                    throw new \LogicException(sprintf('Messaging transport binding "%s" is invalid.', $id));
                }

                return self::observeTransport($services, $transport, $clock, $name);
            };
        }

        return new TransportRegistry($transports);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \LogicException
     */
    public static function workflowCoordinator(
        WorkflowStore $store,
        TransportRegistry $transports,
        EventDispatcherInterface $events,
    ): WorkflowCoordinator {
        $transport = $transports->get('database');
        if (!$transport instanceof AtomicWorkflowTransport || !$transport->supportsWorkflowStore($store)) {
            throw new \LogicException('Durable workflow services must share the native DBLayer transport and workflow store.');
        }

        return new WorkflowCoordinator($store, $transport, $events);
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private static function observeTransport(
        ContainerInterface $services,
        Sender $transport,
        SystemClock $clock,
        string $name,
    ): Sender {
        if (!$transport instanceof Transport || !$services->has(TelemetrySink::class)) {
            return $transport;
        }
        $sink = $services->get(TelemetrySink::class);
        if (!$sink instanceof TelemetrySink) {
            throw new \LogicException('Messaging TelemetrySink binding is invalid.');
        }

        return new ObservedTransport($transport, $sink, $clock, $name);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function route(mixed $definition): Route
    {
        if (!is_array($definition)) {
            throw new \InvalidArgumentException('Messaging route definitions must be arrays.');
        }
        $delay = $definition['delay_seconds'] ?? null;

        return new Route(
            transport: ValueNormalizer::string($definition['transport'] ?? null, 'sync'),
            queue: ValueNormalizer::string($definition['queue'] ?? null, 'default'),
            delaySeconds: is_numeric($delay) ? (float) $delay : 0.0,
        );
    }
}
