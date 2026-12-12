<?php

declare(strict_types=1);

use Infocyph\Foundation\Command\CommandDefinition;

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
