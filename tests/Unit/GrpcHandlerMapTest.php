<?php

declare(strict_types=1);

namespace Infocyph;

use InvalidArgumentException;
use Infocyph\Foundation\Communication\CommunicationProfiles;
use Infocyph\Foundation\Communication\CommunicationServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;

it('rejects colliding native gRPC method aliases before resolving a handler', function (): void {
    $profiles = new CommunicationProfiles(new ConfigRepository());
    $services = new RuntimeStateContainer([]);

    expect(fn() => CommunicationServiceProvider::grpcInbound($profiles, $services, [
        '/test.Service/Read' => 'first',
        'test.Service/Read' => 'second',
    ]))->toThrow(InvalidArgumentException::class, 'Duplicate normalized gRPC inbound method');
});
