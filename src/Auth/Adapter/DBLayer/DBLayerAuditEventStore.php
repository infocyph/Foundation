<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\DBLayer;

use Infocyph\Foundation\Auth\Audit\AuthEvent;
use Infocyph\Foundation\Auth\Contract\Storage\AuditEventStoreInterface;

final readonly class DBLayerAuditEventStore extends DBLayerStore implements AuditEventStoreInterface
{
    /**
     * @throws \LogicException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \RuntimeException
     * @throws \Throwable
     */
    #[\Override]
    public function record(AuthEvent $event): void
    {
        $this->insertRecord('auditEvents', [
            'id' => $event->id,
            'type' => $event->type->value,
            'severity' => $event->severity->value,
            'account_id' => $event->accountId,
            'actor_id' => $event->actorId,
            'session_id' => $event->sessionId,
            'device_id' => $event->deviceId,
            'correlation_id' => $event->correlationId,
            'occurred_at' => $event->occurredAt,
            'metadata' => DBLayerJson::encode($event->metadata),
        ]);
    }
}
