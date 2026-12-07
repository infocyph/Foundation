<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Filesystem;

use Infocyph\Foundation\Application\FoundationBuildContext;
use Infocyph\Foundation\Application\RuntimeMode;
use Infocyph\Foundation\Application\ServiceProvider;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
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
    public static function operator(StorageRegistry $storage): FilesystemOperator
    {
        return $storage->disk();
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

        $builder->factory(StorageRegistry::class, FactoryDefinition::construct(StorageRegistry::class, [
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
            new ServiceReference(StorageRegistry::class),
            new ServiceReference(FilesystemMalwareScannerResolver::class),
        ]));
        $builder->factory(FilesystemOperator::class, FactoryDefinition::staticFactory(
            self::class,
            'operator',
            [new ServiceReference(StorageRegistry::class)],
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
                    new ServiceReference(StorageRegistry::class),
                    new ServiceReference(FilesystemPublicFileResolver::class),
                ],
            ));
        }
        $builder->factory(StorageLinkManager::class, FactoryDefinition::construct(StorageLinkManager::class, [
            new ServiceReference(ConfigRepository::class),
            new ServiceReference(PathManager::class),
        ]));

        $builder->alias('foundation.files', StorageRegistry::class);
        $builder->alias('foundation.filesystem', StorageRegistry::class);
    }
}
