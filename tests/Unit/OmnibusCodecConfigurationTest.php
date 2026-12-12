<?php

declare(strict_types=1);

namespace Infocyph;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Exception\ConfigurationException;
use Infocyph\Foundation\Messaging\MessagingRuntimeResolver;
use Infocyph\Foundation\Messaging\OmnibusDurableFactory;
use Infocyph\Foundation\Tests\Fixtures\RuntimeStateContainer;
use Infocyph\Omnibus\Clock\SystemClock;

it('rejects associative native messaging codec configuration before resolving services', function (string $key): void {
    $container = new RuntimeStateContainer([]);
    $factory = new OmnibusDurableFactory(
        new ConfigRepository(['messaging' => ['serialization' => [$key => ['named' => 'invalid-service']]]]),
        $container,
        new MessagingRuntimeResolver($container),
        new SystemClock(),
    );

    expect(fn() => $factory->serializer())->toThrow(ConfigurationException::class, $key . ' must be an ordered list');
})->with(['message_codecs', 'stamp_codecs']);
