<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandDefinition;
use Infocyph\Foundation\Command\CommandExecutionPolicy;
use Infocyph\Foundation\Command\OverlapMode;
use Infocyph\Foundation\Command\CommandDescriptor;
use Infocyph\Foundation\Command\CommandRegistry;

it('rejects keyed command manifest lists', function (string $field, array $value): void {
    $manifest = new CommandDefinition('test:command')->toManifest();
    $manifest[$field] = $value;

    expect(fn() => CommandDefinition::fromManifest($manifest))->toThrow(UnexpectedValueException::class);
})->with([
    'aliases' => ['aliases', ['key' => 'test:alias']],
    'capabilities' => ['capabilities', ['key' => 'db']],
    'arguments' => ['arguments', ['key' => ['name' => 'id', 'description' => '', 'required' => true, 'variadic' => false]]],
    'options' => ['options', ['key' => ['name' => 'force', 'description' => '', 'short' => null, 'accepts_value' => false, 'multiple' => false, 'negatable' => false]]],
]);

it('rejects changing a command name to an existing alias', function (): void {
    $definition = new CommandDefinition('test:command')->alias('test:alias');

    expect(fn() => $definition->name('test:alias'))
        ->toThrow(InvalidArgumentException::class, 'A command alias cannot equal its canonical name.');
    expect($definition->commandName())->toBe('test:command')
        ->and($definition->aliases())->toBe(['test:alias']);
});

it('freezes registered command metadata without changing its manifest', function (): void {
    $definition = new CommandDefinition('test:command')->alias('test:alias');
    $descriptor = new CommandDescriptor($definition);
    $registry = new CommandRegistry(includeSystem: false);
    $registry->register($descriptor);
    $manifest = $registry->toManifest();

    expect(fn() => $definition->name('test:other'))->toThrow(LogicException::class)
        ->and(fn() => $definition->alias('test:other'))->toThrow(LogicException::class)
        ->and(fn() => $definition->scope())->toThrow(LogicException::class)
        ->and($registry->find('test:alias'))->toBe($descriptor)
        ->and($registry->toManifest())->toBe($manifest);
});

it('rejects supervised overlap leases shorter than the heartbeat safety margin', function (): void {
    expect(fn() => new CommandExecutionPolicy(overlap: OverlapMode::Skip, leaseSeconds: 0.05))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => new CommandExecutionPolicy(overlap: OverlapMode::Wait, leaseSeconds: 0.5))
        ->toThrow(InvalidArgumentException::class)
        ->and(new CommandExecutionPolicy(overlap: OverlapMode::Skip, leaseSeconds: 1.0)->leaseSeconds)->toBe(1.0);
});
