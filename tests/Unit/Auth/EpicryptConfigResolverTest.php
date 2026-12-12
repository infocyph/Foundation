<?php

declare(strict_types=1);

use Infocyph\Epicrypt\Password\Enum\PasswordHashAlgorithm;
use Infocyph\Epicrypt\Password\PasswordHashOptions;
use Infocyph\Foundation\Auth\Driver\AuthDriverResolver;
use Infocyph\Foundation\Auth\Driver\AuthPasswordDriver;
use Infocyph\Foundation\Auth\Driver\AuthTokenDriver;
use Infocyph\Foundation\Auth\Internal\EpicryptTokenPolicyResolver;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Config\ConfigValidator;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Security\SecurityServiceProvider;

it('normalizes crypto-owned Epicrypt authentication configuration', function (): void {
    $application = Foundation::cli([
        '_config_cache' => false,
        'security' => [
            'password' => [
                'algorithm' => 'bcrypt',
                'cost' => 13,
            ],
            'jwt' => [
                'audience' => 'foundation-api',
                'issuer' => 'https://identity.example.test',
                'leeway_seconds' => 30,
            ],
        ],
    ]);

    $password = $application->make(PasswordHashOptions::class);

    expect($password->algorithm)->toBe(PasswordHashAlgorithm::BCRYPT)
        ->and($password->bcryptCost)->toBe(13)
        ->and($application->config()->get('security.jwt.audience'))->toBe('foundation-api')
        ->and($application->config()->get('security.jwt.issuer'))->toBe('https://identity.example.test')
        ->and($application->config()->get('security.jwt.leeway_seconds'))->toBe(30);
});

it('selects the installed security capability without exposing its package name', function (): void {
    $resolver = new AuthDriverResolver(new ConfigRepository([
        'auth' => [
            'drivers' => [
                'passwords' => 'security',
                'tokens' => 'security',
            ],
        ],
    ]));

    expect($resolver->passwords())->toBe(AuthPasswordDriver::SECURITY)
        ->and($resolver->tokens())->toBe(AuthTokenDriver::SECURITY);
});

it('rejects overflowing JWT policy integers consistently at readiness and runtime', function (): void {
    $config = new ConfigRepository([
        'auth' => ['drivers' => ['tokens' => 'security']],
        'security' => ['jwt' => [
            'issuer' => 'foundation.test',
            'audience' => 'foundation-clients',
            'maximum_lifetime_seconds' => (string) PHP_INT_MAX . '0',
            'leeway_seconds' => (string) PHP_INT_MAX . '0',
        ]],
    ]);
    $resolver = new EpicryptTokenPolicyResolver($config);
    $keys = array_column(new ConfigValidator($config)->validate()->toArray()['issues'], 'key');

    expect($keys)->toContain('security.jwt.maximum_lifetime_seconds', 'security.jwt.leeway_seconds')
        ->and(fn() => $resolver->maximumLifetimeSeconds())->toThrow(ConfigurationException::class)
        ->and(fn() => $resolver->leewaySeconds())->toThrow(ConfigurationException::class);
});

it('preserves canonical decimal and integer JWT policy values', function (): void {
    $resolver = new EpicryptTokenPolicyResolver(new ConfigRepository([
        'security' => ['jwt' => ['maximum_lifetime_seconds' => '3600', 'leeway_seconds' => 0]],
    ]));

    expect($resolver->maximumLifetimeSeconds())->toBe(3600)
        ->and($resolver->leewaySeconds())->toBe(0);
});

it('rejects overflowing password hash policy integers before native option construction', function (string $key): void {
    expect(fn() => SecurityServiceProvider::passwordOptions([$key => (string) PHP_INT_MAX . '0']))
        ->toThrow(InvalidArgumentException::class, 'security.password.' . $key . ' must be a positive integer.');
})->with(['memory_cost', 'time_cost', 'threads', 'cost']);

it('accepts canonical decimal password hash policy options', function (): void {
    $options = SecurityServiceProvider::passwordOptions(['algorithm' => 'bcrypt', 'cost' => '13']);
    expect($options->bcryptCost)->toBe(13);
});

it('rejects malformed configured auth drivers instead of silently selecting defaults', function (string $driver, mixed $value): void {
    $config = new ConfigRepository(['auth' => ['drivers' => [$driver => $value]]]);
    $key = 'auth.drivers.' . $driver;

    expect(array_column(new ConfigValidator($config)->validate()->toArray()['issues'], 'key'))->toContain($key)
        ->and(fn() => new AuthDriverResolver($config))->toThrow(ConfigurationException::class);
})->with(['cache', 'mfa', 'notifications', 'passkey', 'passwords', 'storage', 'tokens'])->with([false, 42, ['invalid']]);

it('retains auth driver defaults when configuration is absent', function (): void {
    expect(new AuthDriverResolver(new ConfigRepository())->summary())->toBe([
        'cache' => 'array',
        'mfa' => 'simple',
        'notifications' => 'collect',
        'passkey' => 'memory',
        'passwords' => 'native',
        'storage' => 'memory',
        'tokens' => 'simple',
    ]);
});
