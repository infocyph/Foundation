<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Routing\MiddlewareConfigValidator;
use Infocyph\Foundation\Routing\WebrickMiddlewareFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Webrick\Middleware\CompressionMiddleware;
use Infocyph\Webrick\Middleware\SecurityPolicyMiddleware;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Response;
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

it('composes standalone native response security policy without enabling CORS', function (): void {
    $config = new ConfigRepository(['router' => ['middleware' => [
        'globals' => ['post' => [[
            'driver' => 'security_policy',
            'hsts' => false,
            'csp' => "default-src 'none'",
        ]]],
    ]]]);
    new MiddlewareConfigValidator($config)->validate();
    $factory = new WebrickMiddlewareFactory(new RuntimeStateContainer([]), $config, new NullLogger());
    $middleware = $factory->postGlobal()[0];
    \PHPUnit\Framework\Assert::assertInstanceOf(SecurityPolicyMiddleware::class, $middleware);
    $response = $middleware(
        Request::fake(headers: ['Host' => 'localhost'], method: 'GET', uri: 'http://localhost/'),
        static fn(): Response => Response::plaintext('ok'),
    );
    expect($response->getHeaderLine('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($response->hasHeader('Access-Control-Allow-Origin'))->toBeFalse();
});

it('rejects non-list global middleware configurations before registration', function (): void {
    $config = new ConfigRepository(['router' => ['middleware' => [
        'globals' => ['pre' => ['unexpected' => 'security_policy']],
    ]]]);

    expect(fn() => new MiddlewareConfigValidator($config)->validate())
        ->toThrow(\Infocyph\Foundation\Exception\ConfigurationException::class, 'must be a middleware list');
});

it('does not silently omit enabled cookie encryption without a key', function (): void {
    $config = new ConfigRepository(['router' => ['middleware' => [
        'globals' => ['pre' => ['cookie_encryption']],
    ]]]);
    $factory = new WebrickMiddlewareFactory(new RuntimeStateContainer([]), $config, new NullLogger());

    expect(fn() => $factory->preGlobal())->toThrow(\InvalidArgumentException::class, 'requires an encryption key');

    $disabled = new ConfigRepository(['router' => ['middleware' => [
        'globals' => ['pre' => [['driver' => 'cookie_encryption', 'enabled' => false]]],
    ]]]);
    expect(new WebrickMiddlewareFactory(new RuntimeStateContainer([]), $disabled, new NullLogger())->preGlobal())->toBe([]);
});
