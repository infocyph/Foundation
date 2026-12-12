<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
use Infocyph\Foundation\Messaging\MessagingGraphFactory;
use Infocyph\Foundation\Messaging\MessagingRuntimeResolver;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('rejects unordered native middleware and listener definitions at the composition boundary', function (): void {
    $resolver = new MessagingRuntimeResolver(new RuntimeStateContainer([]));

    expect(fn() => $resolver->handlerMiddleware(['named' => 'Middleware']))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $resolver->handlerMiddleware(['  ']))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $resolver->listeners([\stdClass::class => ['named' => 'Listener']]))->toThrow(InvalidArgumentException::class)
        ->and($resolver->handlerMiddleware([]))->toBe([])
        ->and($resolver->listeners([]))->toBe([]);
});

it('rejects malformed maps at independently callable messaging factory boundaries', function (): void {
    $resolver = new MessagingRuntimeResolver(new RuntimeStateContainer([]));

    expect(fn() => $resolver->handlers(false))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $resolver->listeners('invalid'))->toThrow(InvalidArgumentException::class)
        ->and(fn() => $resolver->scheduledMessages(null))->toThrow(InvalidArgumentException::class)
        ->and(fn() => MessagingGraphFactory::routeMap(false, []))->toThrow(InvalidArgumentException::class)
        ->and(fn() => MessagingGraphFactory::routeMap([], false))->toThrow(InvalidArgumentException::class)
        ->and(fn() => MessagingGraphFactory::routeMap([\stdClass::class => false], []))->toThrow(InvalidArgumentException::class)
        ->and($resolver->handlers([]))->toBe([])
        ->and($resolver->scheduledMessages([]))->toBe([]);
});
