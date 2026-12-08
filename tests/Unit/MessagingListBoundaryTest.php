<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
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
