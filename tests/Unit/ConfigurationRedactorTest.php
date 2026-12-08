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
