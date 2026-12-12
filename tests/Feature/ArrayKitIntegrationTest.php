<?php

declare(strict_types=1);

use Infocyph\ArrayKit\ArrayKit;
use Infocyph\ArrayKit\DTO\Concerns\DTOTrait;
use Infocyph\Foundation\Config\ConfigRepository;

final class ArrayKitProfileAddressDto
{
    use DTOTrait;

    public string $city = '';
}

final class ArrayKitProfileDto
{
    use DTOTrait;

    public ArrayKitProfileAddressDto $address;

    public int $age = 0;

    public string $name = '';

    public function __construct()
    {
        $this->address = new ArrayKitProfileAddressDto();
    }
}

it('extends foundation config repository with arraykit config capabilities', function (): void {
    $repository = new ConfigRepository([
        'app' => [
            'env' => 'local',
            'name' => 'Infbyte',
        ],
    ]);

    expect($repository->getString('app.name'))->toBe('Infbyte')
        ->and($repository->getBool('app.debug', false))->toBeFalse()
        ->and($repository->snapshot())->toBeTrue();

    $repository->set('app.name', 'Infbyte Next');

    expect($repository->changed())->toBeTrue()
        ->and($repository->restore())->toBeTrue()
        ->and($repository->getString('app.name'))->toBe('Infbyte');

    $cachePath = sys_get_temp_dir() . '/foundation-config-cache-' . uniqid('', true) . '.php';

    try {
        expect($repository->exportCache($cachePath))->toBeTrue();

        $cached = new ConfigRepository();

        expect($cached->loadCache($cachePath))->toBeTrue()
            ->and($cached->getString('app.name'))->toBe('Infbyte');
    } finally {
        if (is_file($cachePath)) {
            expect(unlink($cachePath))->toBeTrue();
        }
    }
});

it('uses arraykit collections dto hydration and lazy config caching directly', function (): void {
    $basePath = sys_get_temp_dir() . '/foundation-arraykit-' . uniqid('', true);
    mkdir($basePath . '/config', 0775, true);
    mkdir($basePath . '/cache', 0775, true);

    file_put_contents($basePath . '/config/data.php', <<<'PHP'
<?php

return [
    'answer' => 42,
    'profile' => [
        'name' => 'Ada',
    ],
];
PHP);

    $collection = array_values(ArrayKit::collection([
        ['name' => 'Ada', 'score' => 10],
        ['name' => 'Linus', 'score' => 25],
    ])
        ->process()
        ->where('score', '>=', 20)
        ->all());

    expect($collection)->toBe([
        ['name' => 'Linus', 'score' => 25],
    ]);

    $dto = (new ArrayKitProfileDto())->hydrateNested(
        values: [
            'name' => 'Ada',
            'age' => '36',
            'address' => [
                'city' => 'Dhaka',
            ],
        ],
        coerce: true,
    );

    expect($dto->age)->toBe(36)
        ->and($dto->address->city)->toBe('Dhaka');

    expect(ArrayKit::dot()->__call('get', [[
        'profile' => [
            'name' => 'Ada',
        ],
    ], 'profile.name']))->toBe('Ada');

    $lazyConfig = ArrayKit::lazyConfig(
        directory: $basePath . '/config',
        namespaceCacheDirectory: $basePath . '/cache/config',
    );
    $lazyConfig->warmNamespaceCache('data');

    $cacheDirectory = $basePath . '/cache/config';
    $activeDirectory = foundationArrayKitActiveCacheDirectory($cacheDirectory);
    $flatIndex = is_file($activeDirectory . '/.arraykit-flat.php')
        ? $activeDirectory . '/.arraykit-flat.php'
        : $cacheDirectory . '/__flat.php';

    expect($lazyConfig->get('data.answer'))->toBe(42)
        ->and($lazyConfig->namespaceCacheDirectory())->toBe($cacheDirectory)
        ->and($activeDirectory . '/data.php')->toBeFile()
        ->and($flatIndex)->toBeFile();
});

function foundationArrayKitActiveCacheDirectory(string $directory): string
{
    $pointer = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.arraykit-generation';
    if (!is_file($pointer) || !is_readable($pointer)) {
        return rtrim($directory, DIRECTORY_SEPARATOR);
    }

    $generation = trim((string) file_get_contents($pointer));
    $active = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $generation;

    return preg_match('/^\.arraykit-gen-[a-f0-9]+$/', $generation) === 1 && is_dir($active)
        ? $active
        : rtrim($directory, DIRECTORY_SEPARATOR);
}
