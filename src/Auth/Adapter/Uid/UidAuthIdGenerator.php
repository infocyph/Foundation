<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Auth\Adapter\Uid;

use Infocyph\Foundation\Auth\Contract\Id\AuthIdGeneratorInterface;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\UID\Id;

final readonly class UidAuthIdGenerator implements AuthIdGeneratorInterface
{
    public function __construct(private ConfigRepository $config) {}

    #[\Override]
    public function accountId(): string
    {
        return $this->generate('account');
    }

    #[\Override]
    public function auditEventId(): string
    {
        return $this->generate('audit_event');
    }

    #[\Override]
    public function challengeId(): string
    {
        return $this->generate('challenge');
    }

    #[\Override]
    public function correlationId(): string
    {
        return $this->generate('correlation');
    }

    #[\Override]
    public function credentialId(): string
    {
        return $this->generate('credential');
    }

    #[\Override]
    public function deviceId(): string
    {
        return $this->generate('device');
    }

    #[\Override]
    public function grantId(): string
    {
        return $this->generate('grant');
    }

    #[\Override]
    public function permissionId(): string
    {
        return $this->generate('permission');
    }

    #[\Override]
    public function roleId(): string
    {
        return $this->generate('role');
    }

    #[\Override]
    public function sessionId(): string
    {
        return $this->generate('session');
    }

    private function generate(string $key): string
    {
        $default = $key === 'correlation' ? 'ulid' : 'uuid7';
        $driver = $this->config->getString('ids.auth.' . $key, $default) ?? $default;
        $driver = strtolower(trim($driver));

        return match ($driver) {
            'ulid' => Id::ulid(),
            'uuid7', 'uuid' => Id::uuid7(),
            default => throw new \InvalidArgumentException(sprintf(
                'Unsupported auth ID driver "%s" for ids.auth.%s; use uuid7 or ulid.',
                $driver,
                $key,
            )),
        };
    }
}
