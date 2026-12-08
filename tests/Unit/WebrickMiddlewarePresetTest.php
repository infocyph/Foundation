<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Routing\WebrickMiddlewareFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Webrick\Middleware\CompressionMiddleware;
use Psr\Log\NullLogger;

it('lets explicit native middleware settings override the driver preset', function (): void {
    $factory = new WebrickMiddlewareFactory(new RuntimeStateContainer([]), new ConfigRepository([
        'router' => ['middleware' => [
            'definitions' => ['compression' => ['enabled' => true]],
            'globals' => ['post' => [
                ['driver' => 'compression', 'enabled' => false],
                'compression',
            ]],
        ]],
    ]), new NullLogger());

    $middleware = $factory->postGlobal();
    expect($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(CompressionMiddleware::class);
});
