<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Benchmarks;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\DBLayer\Connection\Connection;
use Infocyph\DBLayer\Connection\ConnectionConfig;
use Infocyph\Foundation\Tests\Fixtures\ProbeInput;
use Infocyph\Webrick\Response\Response;
use RuntimeException;

/**
 * Selected native storage and credential workload, using an isolated fixture.
 * This is not a full application authentication or authorization transaction.
 */
/**
 * Runtime entry point discovered through native provider, route or benchmark metadata.
 *
 * @api
 */
final readonly class Phase9NativeReadHandler
{
    /**
     * @throws \Psr\SimpleCache\InvalidArgumentException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public static function read(): Response
    {
        $root = getenv('FOUNDATION_HOST_APP', true);
        if (!is_string($root) || $root === '') {
            throw new RuntimeException('Missing Foundation native benchmark fixture.');
        }

        $root = ProbeInput::path($root);
        $database = ProbeInput::path($root . '/storage/benchmark.sqlite');
        $cachePath = ProbeInput::path($root . '/storage/cache');
        $credentialPath = ProbeInput::path($root . '/storage/credential.hash');

        $connection = new Connection(ConnectionConfig::fromArray([
            'driver' => 'sqlite',
            'database' => $database,
        ]));

        try {
            $records = $connection->select(
                'SELECT item_value FROM benchmark_items WHERE id = ?',
                [42],
            );
        } finally {
            $connection->disconnect();
        }

        $cached = Cache::file('foundation-host', $cachePath)->get('item-42');
        $credential = file_get_contents($credentialPath);

        if (!is_string($credential)
            || ($records[0]['item_value'] ?? null) !== 'value-42'
            || $cached !== 'cached-42'
            || !password_verify('foundation-native-fixture', $credential)
        ) {
            throw new RuntimeException('Native data integrity validation failed.');
        }

        return Response::json(['ok' => true]);
    }
}
