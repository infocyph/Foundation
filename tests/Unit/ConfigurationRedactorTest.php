<?php

declare(strict_types=1);

use Infocyph\Foundation\Config\ConfigurationRedactor;

it('redacts acronym camel case and plural secret fields without exposing nested values', function (): void {
    $redactor = new ConfigurationRedactor();
    expect($redactor->redact([
        'APIKey' => 'hidden',
        'DB_PASSWORD' => 'hidden',
        'JWTToken' => 'hidden',
        'credentials' => ['username' => 'hidden'],
        'apiKeys' => ['hidden'],
        'Authorization' => 'hidden',
        'nested' => ['clientSecret' => 'hidden', 'publicName' => 'visible'],
    ]))->toBe([
        'APIKey' => '[REDACTED]',
        'DB_PASSWORD' => '[REDACTED]',
        'JWTToken' => '[REDACTED]',
        'credentials' => '[REDACTED]',
        'apiKeys' => '[REDACTED]',
        'Authorization' => '[REDACTED]',
        'nested' => ['clientSecret' => '[REDACTED]', 'publicName' => 'visible'],
    ]);
});

it('hides native HTTP API key values and arbitrary default header credentials', function (): void {
    expect(new ConfigurationRedactor()->redact([
        'auth' => ['driver' => 'api_key', 'value' => 'credential'],
        'defaultHeaders' => ['X-Custom-Credential' => 'credential'],
        'default_headers' => ['X-Private' => 'credential'],
        'ordinary' => ['value' => 'visible'],
    ]))->toBe([
        'auth' => ['driver' => 'api_key', 'value' => '[REDACTED]'],
        'defaultHeaders' => '[REDACTED]',
        'default_headers' => '[REDACTED]',
        'ordinary' => ['value' => 'visible'],
    ]);
});

it('redacts directly selected nested credentials and credential-bearing resource locators', function (): void {
    $redactor = new ConfigurationRedactor();
    expect($redactor->redact('credential', 'communication.http.clients.default.auth.value'))->toBe('[REDACTED]')
        ->and($redactor->redact('credential', 'communication.http.clients.default.defaultHeaders.X-Custom'))->toBe('[REDACTED]')
        ->and($redactor->redact('credential', 'communication.http.clients.default.default_headers.X-Custom'))->toBe('[REDACTED]')
        ->and($redactor->redact('redis://user:credential@localhost', 'cache.connections.redis.dsn'))->toBe('[REDACTED]')
        ->and($redactor->redact('https://user:credential@localhost', 'communication.http.clients.default.proxy'))->toBe('[REDACTED]')
        ->and($redactor->redact('visible', 'ordinary.value'))->toBe('visible')
        ->and($redactor->redact(['driver' => 'api_key', 'value' => 'credential'], 'communication.http.clients.default.auth'))->toBe([
            'driver' => 'api_key',
            'value' => '[REDACTED]',
        ])
        ->and($redactor->redact([
            'uri' => 'mongodb://user:credential@localhost',
            'url' => 'https://localhost?token=credential',
            'ordinary' => ['value' => 'visible'],
        ]))->toBe([
            'uri' => '[REDACTED]',
            'url' => '[REDACTED]',
            'ordinary' => ['value' => 'visible'],
        ]);
});

it('projects non-serializable diagnostic values without exposing resource handles', function (): void {
    $resource = fopen('php://memory', 'w+');
    \PHPUnit\Framework\Assert::assertIsResource($resource);

    try {
        $redactor = new ConfigurationRedactor();
        expect($redactor->redact(['handle' => $resource, 'object' => new \stdClass(), 'ordinary' => 12]))
            ->toBe(['handle' => '[RESOURCE]', 'object' => ['class' => \stdClass::class], 'ordinary' => 12]);
    } finally {
        fclose($resource);
    }
});
