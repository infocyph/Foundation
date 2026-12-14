<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Fixtures;

use Infocyph\Omnibus\Serialization\MessageCodec;
use InvalidArgumentException;
use UnexpectedValueException;

final readonly class ManagedPoolProbeCodec implements MessageCodec
{
    #[\Override]
    public function alias(): string
    {
        return 'foundation.managed-pool-probe.v1';
    }

    /** @throws UnexpectedValueException */
    #[\Override]
    public function decode(array $payload): object
    {
        $value = $payload['value'] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException('Invalid managed pool message.');
        }

        return new ManagedPoolProbeMessage($value);
    }

    /** @throws InvalidArgumentException */
    #[\Override]
    public function encode(object $message): array
    {
        if (!$message instanceof ManagedPoolProbeMessage) {
            throw new InvalidArgumentException('Invalid managed pool message type.');
        }

        return ['value' => $message->value];
    }

    #[\Override]
    public function type(): string
    {
        return ManagedPoolProbeMessage::class;
    }
}
