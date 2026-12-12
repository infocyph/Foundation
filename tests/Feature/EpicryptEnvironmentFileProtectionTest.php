<?php

declare(strict_types=1);

namespace Infocyph;

use FilesystemIterator;
use Infocyph\Epicrypt\Exception\Crypto\DecryptionException;
use Infocyph\Epicrypt\Generate\KeyMaterial\KeyMaterialGenerator;
use Infocyph\Foundation\Foundation;
use Infocyph\Foundation\Security\EnvironmentFileProtector;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

it('round trips protected environment files and preserves an existing target on failure', function (): void {
    $root = sys_get_temp_dir() . '/foundation-env-protection-' . bin2hex(random_bytes(6));
    mkdir($root, 0700, true);
    $environment = 'FOUNDATION_TEST_ENV_FILE_KEY';
    $key = (new KeyMaterialGenerator())->forSecretStream();
    $previousEnv = array_intersect_key($_ENV, [$environment => true]);
    $previousServer = array_intersect_key($_SERVER, [$environment => true]);
    $previousProcess = getenv($environment);
    $_ENV[$environment] = $key;
    $_SERVER[$environment] = $key;
    putenv($environment . '=' . $key);

    try {
        $plain = "APP_ENV=test\nSECRET_VALUE=not-for-artifacts\n";
        file_put_contents($root . '/.env', $plain);

        $protector = new EnvironmentFileProtector(Foundation::cli([
            'app' => ['base_path' => $root],
        ]));
        $encrypted = $protector->encrypt(
            input: '.env',
            output: '.env.encrypted',
            keyEnvironment: $environment,
        );
        expect($encrypted)->toBe($root . '/.env.encrypted')
            ->and(file_get_contents(ProbeInput::path($encrypted)))->not->toContain('not-for-artifacts');

        unlink($root . '/.env');
        $decrypted = $protector->decrypt(
            input: '.env.encrypted',
            output: '.env',
            keyEnvironment: $environment,
        );
        expect(file_get_contents(ProbeInput::path($decrypted)))->toBe($plain);

        $tampered = $root . '/.env.tampered';
        $payload = file_get_contents(ProbeInput::path($encrypted));
        if (!is_string($payload) || $payload === '') {
            throw new RuntimeException('Expected protected environment payload.');
        }
        file_put_contents(
            $tampered,
            substr($payload, 0, -1) . (str_ends_with($payload, 'A') ? 'B' : 'A'),
        );
        $preserved = $root . '/preserved.env';
        file_put_contents($preserved, 'preserve-me');

        expect(fn() => $protector->decrypt(
            input: '.env.tampered',
            output: 'preserved.env',
            keyEnvironment: $environment,
            force: true,
        ))->toThrow(DecryptionException::class)
            ->and(file_get_contents($preserved))->toBe('preserve-me');
    } finally {
        unset($_ENV[$environment], $_SERVER[$environment]);
        $_ENV = array_replace($_ENV, $previousEnv);
        $_SERVER = array_replace($_SERVER, $previousServer);
        is_string($previousProcess) ? putenv($environment . '=' . $previousProcess) : putenv($environment);
        foundationEnvironmentProtectionRemove($root);
    }
});

/** @throws \UnexpectedValueException */
function foundationEnvironmentProtectionRemove(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        if (!($entry instanceof \SplFileInfo)) {
            throw new \UnexpectedValueException('Unexpected directory iterator entry.');
        }

        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
}


it('rejects cancelled borrowed Runwire context before writing an encrypted environment file', function (): void {
    $root = sys_get_temp_dir() . '/foundation-env-runwire-' . bin2hex(random_bytes(6));
    mkdir($root, 0700, true);
    file_put_contents($root . '/.env', "APP_ENV=testing\n");
    $environment = 'FOUNDATION_TEST_ENV_RUNWIRE_KEY';
    $previousProcess = getenv($environment);
    $key = (new KeyMaterialGenerator())->forSecretStream();
    putenv($environment . '=' . $key);
    $runtime = \Infocyph\Runwire\RuntimeContext::standalone();
    $request = \Infocyph\Runwire\RequestContext::create($runtime);
    \Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::bind($runtime);

    try {
        $protector = new EnvironmentFileProtector(Foundation::cli(['app' => ['base_path' => $root]]));
        \Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::share(
            $request,
            null,
            static function () use ($protector, $request, $environment): void {
                $request->cancel(\Infocyph\Runwire\Runtime\Enum\CancellationReason::HOST_CANCELLED);
                expect(fn() => $protector->encrypt(
                    input: '.env',
                    output: '.env.encrypted',
                    keyEnvironment: $environment,
                ))->toThrow(\Infocyph\Runwire\Exception\CancelledException::class);
            },
            $runtime,
        );
    } finally {
        $request->complete();
        \Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::release($runtime);
        is_string($previousProcess) ? putenv($environment . '=' . $previousProcess) : putenv($environment);
        expect(is_file($root . '/.env.encrypted'))->toBeFalse();
        foundationEnvironmentProtectionRemove($root);
    }
});
