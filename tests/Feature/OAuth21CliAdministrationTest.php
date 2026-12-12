<?php

declare(strict_types=1);

use Infocyph\DBLayer\DB;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationRecord;
use Infocyph\Epicrypt\Auth\OAuth\OAuthAuthorizationStoreInterface as EpicryptAuthorizationStore;
use Infocyph\Epicrypt\Certificate\KeyPairGenerator;
use Infocyph\Foundation\Application\Application;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Auth\OAuth\Client\OAuthClient;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthAuthorizationStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Contract\OAuthClientStoreInterface;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientAuthenticationMethod;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthClientType;
use Infocyph\Foundation\Auth\OAuth\Value\OAuthGrantType;
use Infocyph\Foundation\Command\CommandCatalog;
use Infocyph\Foundation\Command\CommandDispatcher;
use Infocyph\Foundation\Command\CommandIO;
use Infocyph\Foundation\Command\CommandRegistry;
use Infocyph\Foundation\Command\ExitCode;
use Infocyph\Foundation\Command\System\OAuthSystemCommand;
use Infocyph\Foundation\Database\AuthSchema\AuthSchemaInstaller;
use Infocyph\Foundation\Foundation;

final class OAuth21CliTestIO implements CommandIO
{
    /** @var list<string> */
    public array $errors = [];

    /** @var list<mixed> */
    public array $payloads = [];

    public function __construct(private readonly bool $jsonMode = true, private readonly bool $quietMode = false) {}

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function choice(string $question, array $choices, ?string $default = null): never
    {
        unset($question, $choices, $default);
        throw new LogicException('Choice input is not expected.');
    }

    #[\Override]
    public function confirm(string $question, bool $default = false): bool
    {
        unset($question, $default);
        return false;
    }

    #[\Override]
    public function error(string $message): void
    {
        $this->errors[] = $message;
    }

    #[\Override]
    public function info(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function interactive(): bool
    {
        return false;
    }

    #[\Override]
    public function json(mixed $value): void
    {
        $this->payloads[] = $value;
    }

    #[\Override]
    public function machineReadable(): bool
    {
        return $this->jsonMode;
    }

    #[\Override]
    public function note(string $message): void
    {
        unset($message);
    }

    /**
     * @throws \LogicException
     */
    #[\Override]
    public function password(string $question): never
    {
        unset($question);
        throw new LogicException('Password input is not expected.');
    }

    #[\Override]
    public function quiet(): bool
    {
        return $this->quietMode;
    }

    #[\Override]
    public function read(string $question, ?string $default = null): string
    {
        unset($question);
        return $default ?? '';
    }

    #[\Override]
    public function success(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function table(array $headers, array $rows): void
    {
        unset($headers, $rows);
    }

    #[\Override]
    public function warning(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function write(string $message): void
    {
        unset($message);
    }

    #[\Override]
    public function writeln(string $message = ''): void
    {
        unset($message);
    }
}

it('registers the bounded OAuth administration command surface on the system handler', function (): void {
    $catalog = new CommandCatalog();
    $descriptors = $catalog->descriptors();
    $commands = [
        'auth:oauth:client:create',
        'auth:oauth:client:list',
        'auth:oauth:client:show',
        'auth:oauth:client:rotate-secret',
        'auth:oauth:client:enable',
        'auth:oauth:client:disable',
        'auth:oauth:authorization:list',
        'auth:oauth:authorization:revoke',
        'auth:oauth:key:check',
    ];

    foreach ($commands as $name) {
        expect($descriptors)->toHaveKey($name)
            ->and($descriptors[$name]->handler)->toBe(OAuthSystemCommand::class)
            ->and($descriptors[$name]->system)->toBeTrue();
    }

    $create = $catalog->find('auth:oauth:client:create');
    \PHPUnit\Framework\Assert::assertInstanceOf(\Infocyph\Foundation\Command\CommandDefinition::class, $create);
    expect($create)->not->toBeNull()
        ->and($create->options()['grant']['multiple'])->toBeTrue()
        ->and($create->options()['redirect-uri']['multiple'])->toBeTrue()
        ->and($create->options()['scope']['multiple'])->toBeTrue()
        ->and($create->options()['audience']['multiple'])->toBeTrue()
        ->and($catalog->find('auth:oauth:client:list')?->options())->toHaveKey('limit')
        ->and($catalog->find('auth:oauth:authorization:list')?->options())->toHaveKeys(['limit', 'client'])
        ->and($catalog->find('auth:oauth:authorization:revoke')?->options())->toHaveKey('force');
});

it('fails OAuth administration before resolving OAuth services when the feature is disabled', function (): void {
    $io = new OAuth21CliTestIO();
    $dispatcher = new CommandDispatcher(
        [
            'base_path' => getcwd(),
            'auth' => ['oauth' => ['enabled' => false]],
        ],
        new CommandRegistry(),
    );

    $exit = $dispatcher->run(['infbyte', 'auth:oauth:client:list'], $io);

    expect($exit)->toBe(ExitCode::FAILURE)
        ->and(implode("\n", $io->errors))->toContain('OAuth 2.1 support is disabled');
});

it('never serializes stored client secret hashes through the OAuth CLI client view', function (): void {
    $application = Application::create([
        'base_path' => getcwd(),
        'auth' => ['oauth' => ['enabled' => false]],
    ], RuntimeMode::Cli);
    $command = new OAuthSystemCommand($application);
    $client = new OAuthClient(
        id: 'internal-id',
        clientId: 'oc_public-id',
        type: OAuthClientType::Confidential,
        authenticationMethod: OAuthClientAuthenticationMethod::ClientSecretBasic,
        secretHash: 'stored-secret-hash-must-never-be-output',
        grants: [OAuthGrantType::ClientCredentials],
        audiences: ['https://api.example.test'],
        enabled: true,
        createdAt: 100,
        updatedAt: 100,
        metadata: ['owner' => 'test'],
    );

    $method = new ReflectionMethod(OAuthSystemCommand::class, 'clientData');
    /** @var array<string, mixed> $data */
    $data = $method->invoke($command, $client);
    $encoded = json_encode($data, JSON_THROW_ON_ERROR);

    expect($data)->not->toHaveKey('secret_hash')
        ->and($data)->not->toHaveKey('id')
        ->and($encoded)->not->toContain('stored-secret-hash-must-never-be-output');
});

it('lists and revokes actual OAuth authorizations through the native CLI graph', function (): void {
    DB::purge();
    $root = sys_get_temp_dir() . '/foundation-oauth-cli-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $keys = KeyPairGenerator::ec()->generate();
    $private = $root . '/private.pem';
    $public = $root . '/public.pem';
    file_put_contents($private, $keys['private']);
    file_put_contents($public, $keys['public']);
    $config = [
        'base_path' => $root,
        '_config_cache' => false,
        'app' => ['env' => 'testing'],
        'auth' => [
            'oauth' => [
                'enabled' => true,
                'issuer' => 'https://issuer.example.test',
                'signing' => [
                    'algorithm' => 'ES256',
                    'active_key_id' => 'cli-key',
                    'private_key' => $private,
                    'public_keys' => [['id' => 'cli-key', 'path' => $public, 'status' => 'active']],
                ],
            ],
        ],
        'database' => [
            'default' => 'oauth',
            'connections' => ['oauth' => ['driver' => 'sqlite', 'database' => $root . '/oauth.sqlite']],
        ],
        'cache' => ['default' => 'memory', 'stores' => ['memory' => ['driver' => 'memory']]],
        'session' => ['driver' => 'array'],
    ];

    try {
        $app = Foundation::cli($config)->boot();
        $app->execution()->run(static function () use ($app): void {
            $app->make(AuthSchemaInstaller::class)->install();
            $store = $app->make(OAuthAuthorizationStoreInterface::class);
            expect($store)->toBe($app->make(EpicryptAuthorizationStore::class));
            $now = time();
            $app->make(OAuthClientStoreInterface::class)->register(new OAuthClient(
                id: 'cli-rotation-record',
                clientId: 'cli-rotation-client',
                type: OAuthClientType::Confidential,
                authenticationMethod: OAuthClientAuthenticationMethod::ClientSecretBasic,
                secretHash: 'fixture-previous-hash',
                grants: [OAuthGrantType::ClientCredentials],
                audiences: ['https://api.example.test'],
                enabled: true,
                createdAt: $now,
                updatedAt: $now,
            ), [], ['profile.read']);
            expect($store->create(new OAuthAuthorizationRecord(
                'cli-authorization', 'cli-subject', 'cli-client',
                ['profile.read'], ['https://api.example.test'], $now - 10, $now + 3600,
            )))->toBeTrue();
        });
        DB::purge();
        $dispatcher = new CommandDispatcher($config, new CommandRegistry());
        $createArgs = ['infbyte', 'auth:oauth:client:create', '--grant=client_credentials', '--audience=https://api.example.test', '--scope=profile.read'];
        $quiet = new OAuth21CliTestIO(jsonMode: false, quietMode: true);
        expect($dispatcher->run($createArgs, $quiet))->toBe(ExitCode::FAILURE)
            ->and($quiet->payloads)->toBe([]);
        $create = new OAuth21CliTestIO(jsonMode: false);
        expect($dispatcher->run($createArgs, $create))->toBe(ExitCode::SUCCESS)
            ->and($create->payloads[0] ?? null)->toMatchArray(['secret_display' => 'one-time']);
        $created = $create->payloads[0] ?? null;
        \PHPUnit\Framework\Assert::assertIsArray($created);
        expect($created['client_secret'] ?? null)->toBeString()->not->toBe('');

        $rotateArgs = ['infbyte', 'auth:oauth:client:rotate-secret', 'cli-rotation-client'];
        expect($dispatcher->run($rotateArgs, $quiet))->toBe(ExitCode::FAILURE)
            ->and($quiet->payloads)->toBe([]);
        $rotate = new OAuth21CliTestIO(jsonMode: false);
        expect($dispatcher->run($rotateArgs, $rotate))->toBe(ExitCode::SUCCESS)
            ->and($rotate->payloads[0] ?? null)->toMatchArray(['client_id' => 'cli-rotation-client', 'secret_display' => 'one-time']);
        $rotated = $rotate->payloads[0] ?? null;
        \PHPUnit\Framework\Assert::assertIsArray($rotated);
        expect($rotated['client_secret'] ?? null)->toBeString()->not->toBe('');
        $list = new OAuth21CliTestIO();
        expect($dispatcher->run(['infbyte', 'auth:oauth:authorization:list', '--client=cli-client', '--limit=1'], $list))
            ->toBe(ExitCode::SUCCESS)
            ->and($list->payloads[0] ?? null)->toMatchArray(['count' => 1]);
        foreach (['0', '501', str_repeat('9', 32)] as $invalidLimit) {
            $invalid = new OAuth21CliTestIO();
            expect($dispatcher->run(['infbyte', 'auth:oauth:authorization:list', '--limit=' . $invalidLimit], $invalid))
                ->toBe(ExitCode::FAILURE)
                ->and($invalid->payloads)->toBe([]);
        }
        $first = new OAuth21CliTestIO();
        expect($dispatcher->run(['infbyte', 'auth:oauth:authorization:revoke', 'cli-authorization', '--force'], $first))
            ->toBe(ExitCode::SUCCESS)
            ->and($first->payloads[0] ?? null)->toMatchArray(['revoked' => true, 'changed' => true]);
        $again = new OAuth21CliTestIO();
        expect($dispatcher->run(['infbyte', 'auth:oauth:authorization:revoke', 'cli-authorization', '--force'], $again))
            ->toBe(ExitCode::SUCCESS)
            ->and($again->payloads[0] ?? null)->toMatchArray(['revoked' => true, 'changed' => false]);
    } finally {
        DB::purge();
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                throw new UnexpectedValueException('Unexpected OAuth CLI fixture entry.');
            }
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($root);
    }
});
