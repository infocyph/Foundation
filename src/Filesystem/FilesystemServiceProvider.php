<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Filesystem;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
use Infocyph\Pathwise\Utils\PathHelper;
use League\Flysystem\FilesystemOperator;
use Psr\Container\ContainerInterface;

/**
 * Built-in application service provider selected through Foundation composition.
 *
 * @api
 */
final class FilesystemServiceProvider extends ServiceProvider
{
    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     */
    public static function download(FilesystemTransferFactory $transfers): DownloadProcessor
    {
        return $transfers->download();
    }

    /**
     * @throws \InvalidArgumentException
     */
    public static function operator(StorageContext $storage): FilesystemOperator
    {
        return $storage->filesystem();
    }

    /**
     * @param array<array-key, mixed> $drivers Optional native custom-driver factories.
     * @throws \InvalidArgumentException
     */
    public static function storageContext(
        ConfigRepository $config,
        PathManager $paths,
        array $drivers = [],
    ): StorageContext {
        $configured = $config->get('filesystem.default', 'local');
        $default = is_string($configured) && trim($configured) !== ''
            ? trim($configured)
            : 'local';

        return new StorageContext(self::loadConfigurations($config, $paths), $default, $drivers);
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \LogicException
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToCreateDirectory
     * @throws \RuntimeException
     */
    public static function upload(FilesystemTransferFactory $transfers): UploadProcessor
    {
        return $transfers->upload();
    }

    /**
     * @throws \LogicException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    #[\Override]
    public function contribute(ContainerBuilder $builder, FoundationBuildContext $context): void
    {
        if (!class_exists(StorageContext::class)) {
            throw new \LogicException(
                'Foundation filesystem services require infocyph/pathwise ^4.3; run "php infbyte module:install data.filesystem".',
            );
        }

        $builder->factory(StorageContext::class, FactoryDefinition::staticFactory(self::class, 'storageContext', [
            new ServiceReference(ConfigRepository::class),
            new ServiceReference(PathManager::class),
        ]));
        $builder->factory(
            FilesystemMalwareScannerResolver::class,
            FactoryDefinition::construct(FilesystemMalwareScannerResolver::class, [
                new ServiceReference(ConfigRepository::class),
                new ServiceReference(ContainerInterface::class),
            ]),
        );
        $builder->factory(FilesystemTransferFactory::class, FactoryDefinition::construct(FilesystemTransferFactory::class, [
            new ServiceReference(ConfigRepository::class),
            new ServiceReference(PathManager::class),
            new ServiceReference(StorageContext::class),
            new ServiceReference(FilesystemMalwareScannerResolver::class),
        ]));
        $builder->factory(FilesystemOperator::class, FactoryDefinition::staticFactory(
            self::class,
            'operator',
            [new ServiceReference(StorageContext::class)],
        ));
        $builder->factory(
            UploadProcessor::class,
            FactoryDefinition::staticFactory(
                self::class,
                'upload',
                [new ServiceReference(FilesystemTransferFactory::class)],
            ),
            LifetimeEnum::Transient,
        );
        $builder->factory(
            DownloadProcessor::class,
            FactoryDefinition::staticFactory(
                self::class,
                'download',
                [new ServiceReference(FilesystemTransferFactory::class)],
            ),
            LifetimeEnum::Transient,
        );
        $builder->factory(FilesystemPublicFileResolver::class, FactoryDefinition::construct(
            FilesystemPublicFileResolver::class,
            [new ServiceReference(ConfigRepository::class), new ServiceReference(PathManager::class)],
        ));
        if ($context->runtimeMode === RuntimeMode::Web) {
            $builder->factory(FilesystemUploadRequestHandler::class, FactoryDefinition::construct(
                FilesystemUploadRequestHandler::class,
                [new ServiceReference(FilesystemTransferFactory::class)],
            ));
            $builder->factory(FilesystemResponseFactory::class, FactoryDefinition::construct(
                FilesystemResponseFactory::class,
                [
                    new ServiceReference(ConfigRepository::class),
                    new ServiceReference(FilesystemTransferFactory::class),
                    new ServiceReference(StorageContext::class),
                    new ServiceReference(FilesystemPublicFileResolver::class),
                ],
            ));
        }
        $builder->factory(StorageLinkManager::class, FactoryDefinition::construct(StorageLinkManager::class, [
            new ServiceReference(ConfigRepository::class),
            new ServiceReference(PathManager::class),
        ]));

        $builder->alias('foundation.files', StorageContext::class);
        $builder->alias('foundation.filesystem', StorageContext::class);
    }

    /**
     * @return array<string, array<string, mixed>>
     * @throws \InvalidArgumentException
     */
    private static function loadConfigurations(ConfigRepository $config, PathManager $paths): array
    {
        return self::normalizeConfigurations($config->get('filesystem.disks', []), $paths);
    }

    /**
     * @return array<string, array<string, mixed>>
     * @throws \InvalidArgumentException
     */
    private static function normalizeConfigurations(mixed $configured, PathManager $paths): array
    {
        if (!is_array($configured)) {
            throw new \InvalidArgumentException('filesystem.disks must be an associative disk map.');
        }

        $filesystems = [];
        foreach (array_keys($configured) as $name) {
            if (!is_string($name) || trim($name) === '' || !is_array($configured[$name])) {
                throw new \InvalidArgumentException(
                    'filesystem.disks must map non-empty disk names to configuration arrays.',
                );
            }

            $normalized = ValueNormalizer::associativeArray($configured[$name]);
            if (
                is_string($normalized['root'] ?? null)
                && trim($normalized['root']) !== ''
                && is_string($normalized['driver'] ?? 'local')
                && strtolower(trim($normalized['driver'] ?? 'local')) === 'local'
                && !PathHelper::isAbsolute($normalized['root'])
            ) {
                $normalized['root'] = $paths->base($normalized['root']);
            }

            $filesystems[$name] = $normalized;
        }

        return $filesystems;
    }
}
