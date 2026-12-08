<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Tests\Unit\Container;

use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Container\DevelopmentRuntimeBindings;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;

it('removes transient runtime identities without mutable definition introspection', function (): void {
    $builder = ContainerBuilder::create('foundation.test.production');
    $builder->value(Application::class, 'development-only');
    $builder->value(Container::class, 'development-only');

    DevelopmentRuntimeBindings::remove($builder);
    DevelopmentRuntimeBindings::remove($builder);

    $definitions = $builder->definitionGraph();
    expect($definitions->hasDefinition(Application::class))->toBeFalse()
        ->and($definitions->hasDefinition(Container::class))->toBeFalse();
});
