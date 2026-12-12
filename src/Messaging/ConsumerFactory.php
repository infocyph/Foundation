<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Messaging;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Omnibus\Clock\SystemClock;
use Infocyph\Omnibus\Consumer\Consumer;
use Infocyph\Omnibus\Consumer\ExecutionScope;
use Infocyph\Omnibus\Failure\FailureStore;
use Infocyph\Omnibus\Handler\HandlerInvoker;
use Infocyph\Omnibus\Integration\Runwire\RunwireBinding;
use Infocyph\Omnibus\Retry\ExponentialRetryStrategy;
use Infocyph\Omnibus\Telemetry\ObservedExecutionScope;
use Infocyph\Omnibus\Telemetry\ObservedFailureStore;
use Infocyph\Omnibus\Telemetry\TelemetrySink;
use Infocyph\Omnibus\Transport\Receiver;
use Infocyph\Omnibus\Transport\Transport;
use Infocyph\Omnibus\Transport\TransportRegistry;
use Infocyph\Omnibus\Workflow\AtomicWorkflowTransport;
use Infocyph\Omnibus\Workflow\WorkflowCoordinator;
use Infocyph\Omnibus\Workflow\WorkflowExecutionScope;
use Infocyph\Omnibus\Workflow\WorkflowFailureStore;
use Infocyph\Omnibus\Workflow\WorkflowStore;
use Infocyph\Omnibus\Workflow\WorkflowTransport;
use Psr\Container\ContainerInterface;

final readonly class ConsumerFactory
{
    public function __construct(
        private ConfigRepository $config,
        private TransportRegistry $transports,
        private HandlerInvoker $invoker,
        private ContainerInterface $services,
        private SystemClock $clock,
        private ExecutionScope $scope,
        private RunwireBinding $runwire,
    ) {}

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    public function make(?string $transport = null): Consumer
    {
        $name = $transport ?? ValueNormalizer::string(
            $this->config->get('messaging.consumer.transport'),
            'memory',
        );
        $receiver = $this->transports->get($name);
        if (!$receiver instanceof Receiver) {
            throw new \LogicException(sprintf(
                'Messaging consumer transport "%s" cannot receive messages.',
                $name,
            ));
        }

        $scope = $this->scope;
        $failureResolver = $this->failureStore(...);
        if ($name === 'database' && ValueNormalizer::bool($this->config->get('messaging.durable.workflows_enabled'), false)) {
            $workflows = $this->services->get(WorkflowCoordinator::class);
            $store = $this->services->get(WorkflowStore::class);
            if (!$workflows instanceof WorkflowCoordinator || !$store instanceof WorkflowStore
                || !$receiver instanceof Transport || !$receiver instanceof AtomicWorkflowTransport
                || !$receiver->supportsWorkflowStore($store)
            ) {
                throw new \LogicException('Durable workflow services must share the native DBLayer transport and workflow store.');
            }
            $receiver = new WorkflowTransport($receiver, $workflows);
            $scope = new WorkflowExecutionScope($scope, $store);
            $failureResolver = fn(): FailureStore => new WorkflowFailureStore($this->failureStore(), $workflows);
        }

        $telemetry = $this->telemetry();
        if ($telemetry !== null) {
            $scope = new ObservedExecutionScope($scope, $telemetry);
            $resolveFailure = $failureResolver;
            $failureResolver = static fn(): FailureStore => new ObservedFailureStore($resolveFailure(), $telemetry);
        }

        return new Consumer(
            receiver: $receiver,
            invoker: $this->invoker,
            retry: new ExponentialRetryStrategy(
                maximumAttempts: ValueNormalizer::int(
                    $this->config->get('messaging.retry.maximum_attempts'),
                    3,
                ),
                initialDelaySeconds: ValueNormalizer::float(
                    $this->config->get('messaging.retry.initial_delay_seconds'),
                    1.0,
                ),
                multiplier: ValueNormalizer::float(
                    $this->config->get('messaging.retry.multiplier'),
                    2.0,
                ),
                maximumDelaySeconds: ValueNormalizer::float(
                    $this->config->get('messaging.retry.maximum_delay_seconds'),
                    60.0,
                ),
                jitterRatio: ValueNormalizer::float(
                    $this->config->get('messaging.retry.jitter_ratio'),
                    0.0,
                ),
            ),
            failures: null,
            clock: $this->clock,
            scope: $scope,
            runwire: $this->runwire,
            failureStoreResolver: $failureResolver,
        );
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private function failureStore(): FailureStore
    {
        $failures = $this->services->get(FailureStore::class);
        if (!$failures instanceof FailureStore) {
            throw new \LogicException('Messaging FailureStore binding is invalid.');
        }

        return $failures;
    }

    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    private function telemetry(): ?TelemetrySink
    {
        if (!$this->services->has(TelemetrySink::class)) {
            return null;
        }

        $telemetry = $this->services->get(TelemetrySink::class);
        if (!$telemetry instanceof TelemetrySink) {
            throw new \LogicException('Messaging TelemetrySink binding is invalid.');
        }

        return $telemetry;
    }
}
