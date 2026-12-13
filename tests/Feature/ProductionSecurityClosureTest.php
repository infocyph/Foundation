<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigIssue;
use Infocyph\Foundation\Config\ConfigLoader;
use Infocyph\Foundation\Config\ConfigValidator;
use Infocyph\Foundation\Config\OtpConfigValidator;
use Infocyph\Foundation\Config\ProductionSecurityValidator;
use Infocyph\Foundation\Diagnostics\ReadinessReport;
use Infocyph\Foundation\Foundation;

it('rejects unsafe production auth defaults secrets email transport and WebAuthn origin', function (): void {
    $config = new ConfigLoader()->load([
        '_config_cache' => false,
        'app' => [
            'base_path' => sys_get_temp_dir(),
            'env' => 'production',
            'topology' => 'single_node',
        ],
        'auth' => [
            'token_secret' => 'foundation-dev-secret',
            'drivers' => [
                'cache' => 'array',
                'mfa' => 'otp',
                'notifications' => 'talkingbytes',
                'passkey' => 'webauthn',
                'passwords' => 'security',
                'storage' => 'memory',
                'tokens' => 'security',
            ],
            'password_policy' => [
                'min_length' => 8,
                'max_length' => 1024,
            ],
            'otp' => [
                'replay' => ['store' => 'auth-state'],
            ],
            'webauthn' => [
                'rp_id' => 'example.test',
                'origin' => 'http://example.test',
            ],
        ],
        'cache' => [
            'default' => 'auth-state',
            'default_counter' => 'auth-lockouts',
            'stores' => [
                'auth-state' => ['driver' => 'file'],
            ],
            'counters' => [
                'auth-lockouts' => ['driver' => 'redis'],
            ],
            'lock' => ['driver' => 'file', 'store' => 'auth-state'],
        ],
        'notifications' => [
            'auth' => ['sender' => 'auth'],
            'email' => [
                'default_sender' => 'auth',
                'senders' => [
                    'auth' => ['transport' => 'fake'],
                ],
                'transports' => [
                    'fake' => ['driver' => 'fake'],
                ],
            ],
        ],
        'security' => [
            'jwt' => [
                'algorithm' => 'HS256',
                'issuer' => 'foundation.test',
                'audience' => 'foundation-clients',
                'maximum_lifetime_seconds' => 3600,
                'leeway_seconds' => 30,
            ],
        ],
    ]);

    $issues = [
        ...new ConfigValidator($config)->validateForProduction()->toArray()['issues'],
        ...array_map(static fn(ConfigIssue $issue): array => [
            'message' => $issue->message,
            'key' => $issue->key,
            'severity' => $issue->severity,
        ], new ProductionSecurityValidator($config)->validate()),
    ];
    $keys = array_column($issues, 'key');
    $messages = array_column($issues, 'message');

    expect($keys)->toContain(
        'auth.drivers.storage',
        'auth.token_secret',
        'auth.token_secret_environment',
        'auth.webauthn.origin',
        'notifications.auth.sender',
        'auth.password_policy.min_length',
        'auth.drivers.cache',
    )->and(implode('; ', $messages))->toContain('Raw auth.token_secret values are not allowed');
});

it('rejects host-local auth persistence cache coordination and OTP replay in distributed production', function (): void {
    $config = new ConfigLoader()->load([
        '_config_cache' => false,
        'app' => [
            'base_path' => sys_get_temp_dir(),
            'env' => 'production',
            'topology' => 'distributed',
        ],
        'auth' => [
            'drivers' => [
                'cache' => 'cache',
                'mfa' => 'otp',
                'storage' => 'database',
            ],
            'otp' => [
                'replay' => ['store' => 'auth-state'],
            ],
        ],
        'database' => [
            'default' => 'primary',
            'connections' => [
                'primary' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
        'cache' => [
            'default' => 'auth-state',
            'default_counter' => 'auth-lockouts',
            'stores' => [
                'auth-state' => ['driver' => 'file'],
            ],
            'counters' => [
                'auth-lockouts' => ['driver' => 'redis'],
            ],
            'lock' => ['driver' => 'file', 'store' => 'auth-state'],
        ],
    ]);

    $productionIssues = new ProductionSecurityValidator($config)->validate();
    $productionKeys = array_map(static fn(ConfigIssue $issue): string => $issue->key, $productionIssues);
    $productionMessages = array_map(static fn(ConfigIssue $issue): string => $issue->message, $productionIssues);
    $otpIssues = new OtpConfigValidator($config)->validate(true);

    expect($productionKeys)->toContain(
        'database.connections.primary',
        'cache.stores.auth-state',
        'cache.lock',
    )->and(implode('; ', $productionMessages))->toContain(
        'database connection "primary" is only host-visible',
        'cache store "auth-state" is only host-visible',
        'configured coordination is host-visible',
    )->and($otpIssues)->not->toBeEmpty()
        ->and($otpIssues[0]->key)->toBe('auth.otp.replay.store')
        ->and($otpIssues[0]->message)->toContain('cluster-visible');
});

it('validates the actual fallback database connection in distributed production', function (): void {
    $config = new \Infocyph\Foundation\Config\ConfigRepository([
        'app' => ['env' => 'production', 'topology' => 'distributed'],
        'auth' => ['drivers' => ['storage' => 'database']],
        'database' => [
            'default' => null,
            'connections' => [
                'invalid' => false,
                'primary' => ['driver' => 'sqlite', 'database' => 'auth.sqlite'],
            ],
        ],
    ]);

    expect(new \Infocyph\Foundation\Database\DatabaseConnectionResolver($config)->connectionName())->toBe('primary')
        ->and(array_column(new ProductionSecurityValidator($config)->validate(), 'key'))
        ->toContain('database.connections.primary')
        ->and(array_column(new ConfigValidator($config)->validateForProduction()->issues(), 'key'))
        ->not->toContain('database.default', 'database.connections.invalid');
});

it('rejects non-atomic fail-open unsigned or object-enabled production auth state', function (): void {
    $config = new ConfigLoader()->load([
        '_config_cache' => false,
        'app' => [
            'base_path' => sys_get_temp_dir(),
            'env' => 'production',
            'topology' => 'single_node',
        ],
        'auth' => [
            'drivers' => ['cache' => 'cache'],
        ],
        'cache' => [
            'default' => 'auth-state',
            'default_counter' => 'auth-lockouts',
            'stores' => [
                'auth-state' => [
                    'driver' => 'file',
                    'fail_open' => true,
                    'serialization' => ['allow_object_payloads' => true],
                ],
            ],
            'counters' => [
                'auth-lockouts' => ['driver' => 'redis'],
            ],
        ],
    ]);

    $issues = new ProductionSecurityValidator($config)->validate();
    $messages = implode('; ', array_map(static fn(ConfigIssue $issue): string => $issue->message, $issues));

    expect($messages)->toContain(
        'atomic cache operations',
        'fail_open must be false',
        'enable payload integrity',
        'disable object payloads',
    );
});

it('accepts a secure single-node production posture and reports production configuration ready', function (): void {
    $app = Foundation::cli(foundationSecureProductionConfig('single_node'));

    expect(new ConfigValidator($app->config())->validateForProduction()->fails())->toBeFalse()
        ->and(new ProductionSecurityValidator($app->config())->validate())->toBe([])
        ->and(new OtpConfigValidator($app->config())->validate(true))->toBe([]);

    $report = new ReadinessReport($app)->generate();
    expect($report['checks']['configuration']['ready'])->toBeTrue()
        ->and($report['checks']['configuration']['detail'])->toBe('valid for production');
});

it('accepts cluster-visible database cache lock counter and OTP replay policy for distributed production', function (): void {
    $config = foundationSecureProductionConfig('distributed');
    if (!is_array($config['database'] ?? null) || !is_array($config['database']['connections'] ?? null)) {
        throw new \UnexpectedValueException('Distributed production configuration must define database connections.');
    }
    $config['database']['connections']['primary'] = [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'database' => 'foundation',
        'username' => 'foundation',
        'password' => 'secret',
    ];

    $app = Foundation::cli($config);

    expect(new ConfigValidator($app->config())->validateForProduction()->fails())->toBeFalse()
        ->and(new ProductionSecurityValidator($app->config())->validate())->toBe([])
        ->and(new OtpConfigValidator($app->config())->validate(true))->toBe([]);
});

/** @return array<string,mixed> */
function foundationSecureProductionConfig(string $topology): array
{
    $environment = 'FOUNDATION_TEST_SECURE_TOKEN_SECRET';
    $secret = bin2hex(random_bytes(32));
    $_ENV[$environment] = $secret;
    $_SERVER[$environment] = $secret;
    putenv($environment . '=' . $secret);

    return [
        '_config_cache' => false,
        'app' => [
            'base_path' => sys_get_temp_dir(),
            'env' => 'production',
            'topology' => $topology,
        ],
        'auth' => [
            'token_secret_environment' => $environment,
            'drivers' => [
                'cache' => 'cache',
                'mfa' => 'otp',
                'notifications' => 'talkingbytes',
                'passkey' => 'webauthn',
                'passwords' => 'security',
                'storage' => 'database',
                'tokens' => 'security',
            ],
            'password_policy' => [
                'min_length' => 12,
                'max_length' => 1024,
            ],
            'otp' => [
                'replay' => ['store' => 'auth-state'],
            ],
            'webauthn' => [
                'rp_id' => 'example.test',
                'origin' => 'https://example.test',
                'attestation' => 'none',
                'user_verification' => 'required',
                'resident_key' => 'preferred',
                'algorithms' => ['ES256', 'RS256'],
                'transports' => ['internal', 'hybrid'],
            ],
        ],
        'database' => [
            'default' => 'primary',
            'connections' => [
                'primary' => ['driver' => 'sqlite', 'database' => ':memory:'],
            ],
        ],
        'cache' => [
            'default' => 'auth-state',
            'default_counter' => 'auth-lockouts',
            'security' => [
                'integrity_key' => bin2hex(random_bytes(32)),
            ],
            'serialization' => [
                'allow_closure_payloads' => false,
                'allow_object_payloads' => false,
            ],
            'stores' => [
                'auth-state' => [
                    'driver' => 'redis',
                    'fail_open' => false,
                ],
            ],
            'counters' => [
                'auth-lockouts' => ['driver' => 'redis'],
            ],
            'lock' => ['driver' => 'redis', 'store' => 'auth-state'],
        ],
        'notifications' => [
            'auth' => ['sender' => 'auth'],
            'email' => [
                'default_sender' => 'auth',
                'senders' => [
                    'auth' => ['transport' => 'log'],
                ],
                'transports' => [
                    'log' => ['driver' => 'log'],
                ],
            ],
        ],
        'security' => [
            'jwt' => [
                'algorithm' => 'HS256',
                'issuer' => 'foundation.test',
                'audience' => 'foundation-clients',
                'maximum_lifetime_seconds' => 3600,
                'leeway_seconds' => 30,
            ],
        ],
        'communication' => [
            'webhooks' => [
                'inbound' => [
                    'default' => [
                        'replay' => [
                            'enabled' => true,
                            'store' => 'auth-state',
                        ],
                    ],
                ],
            ],
        ],
    ];
}

it('shares strict lockout configuration parsing across readiness and registrar recipes', function (mixed $invalid): void {
    $config = new \Infocyph\Foundation\Config\ConfigRepository([
        'app' => ['capabilities' => ['auth']],
        'auth' => ['lockout' => ['max_login_failures' => $invalid]],
    ]);
    $issues = new ConfigValidator($config)->validate()->issues();
    $keys = array_map(static fn(ConfigIssue $issue): string => $issue->key, $issues);
    expect($keys)->toContain('auth.lockout')
        ->and(fn() => new \Infocyph\Foundation\Auth\Internal\AuthManagerRegistrar($config, new \Infocyph\InterMix\DI\ContainerBuilder())->register(new \Infocyph\Foundation\Auth\Driver\AuthDriverResolver($config)))
        ->toThrow(InvalidArgumentException::class, 'auth.lockout.max_login_failures');
})->with([0, -1, 1.5, '1e2', 'invalid', false, '999999999999999999999999999']);

it('preserves canonical positive integer lockout configuration and defaults', function (): void {
    $config = new \Infocyph\Foundation\Config\ConfigRepository([
        'auth' => ['lockout' => ['max_login_failures' => '7', 'lock_seconds' => 120]],
    ]);
    expect(\Infocyph\Foundation\Auth\Authentication\Lockout\LockoutConfig::configuredArguments($config))->toBe([7, 5, 5, 900, 120]);
});

it('does not advertise distributed coordination for an undefined or malformed explicit lock store', function (): void {
    $topology = static fn(array $stores): \Infocyph\Foundation\Config\SharedStateTopology => new \Infocyph\Foundation\Config\SharedStateTopology(new \Infocyph\Foundation\Config\ConfigRepository([
        'cache' => [
            'default' => 'memory',
            'stores' => $stores,
            'lock' => ['driver' => 'redis', 'store' => 'redis'],
        ],
    ]));

    expect($topology([])->cacheStoreCoordinationScope())->toBe(\Infocyph\Foundation\Config\SharedStateTopology::NONE)
        ->and($topology(['redis' => false])->cacheStoreCoordinationScope())->toBe(\Infocyph\Foundation\Config\SharedStateTopology::NONE)
        ->and($topology(['redis' => ['driver' => 'redis']])->cacheStoreCoordinationScope())->toBe(\Infocyph\Foundation\Config\SharedStateTopology::CLUSTER);
});
