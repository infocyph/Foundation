<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Filesystem;

use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadTrustProfile;
use Infocyph\Pathwise\Utils\PathHelper;

/**
 * Applies Foundation application transfer policy to native Pathwise processors.
 * Processor state is transient; storage identity and I/O remain context-owned.
 */
final readonly class FilesystemTransferFactory
{
    public function __construct(
        private ConfigRepository $config,
        private PathManager $paths,
        private StorageContext $storage,
        private FilesystemMalwareScannerResolver $malware,
    ) {}

    /**
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     */
    public function download(?string $directory = null, ?string $disk = null): DownloadProcessor
    {
        $config = $this->section('downloads');
        $disk = $this->targetDisk($disk, $this->string($config, 'disk', 'uploads'));
        $directory ??= $this->string($config, 'directory');
        $allowedRoots = [];
        $configuredRoots = ValueNormalizer::stringList($config['allowed_roots'] ?? []);
        foreach ($configuredRoots !== [] ? $configuredRoots : [$directory] as $root) {
            if (PathHelper::isAbsolute($root)) {
                $allowedRoots[] = PathHelper::normalize($root);

                continue;
            }
            if (PathHelper::hasScheme($root)) {
                $allowedRoots[] = $this->storage->path($root);

                continue;
            }

            $allowedRoots[] = $this->storage->path($root, $disk);

            try {
                $allowedRoots[] = $this->storage->localPath($root, $disk);
            } catch (\InvalidArgumentException) {
            }
        }

        $processor = new DownloadProcessor();
        $processor->setStorageContext($this->storage);
        $processor->setAllowedRoots(array_values(array_unique($allowedRoots)));
        $processor->setBlockHiddenFiles($this->bool($config, 'block_hidden_files', true));
        $processor->setChunkSize($this->int($config, 'chunk_size', 8192));
        $processor->setDefaultDownloadName($this->string($config, 'default_name', 'download.bin'));
        $processor->setExtensionPolicy(
            ValueNormalizer::stringList($config['allowed_extensions'] ?? []),
            ValueNormalizer::stringList($config['blocked_extensions'] ?? []),
        );
        $processor->setForceAttachment($this->bool($config, 'force_attachment', true));
        $processor->setMaxDownloadSize($this->int($config, 'max_size', 0));
        $processor->setRangeRequestsEnabled($this->bool($config, 'range_requests', true));

        return $processor;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \LogicException
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToCreateDirectory
     * @throws \RuntimeException
     */
    public function upload(?string $directory = null, ?string $disk = null): UploadProcessor
    {
        $this->malware->assertReady();
        $config = $this->section('uploads');
        $disk = $this->targetDisk($disk, $this->string($config, 'disk', 'uploads'));

        $processor = new UploadProcessor();
        $processor->setStorageContext($this->storage);
        $processor->setDirectorySettings(
            $this->storage->path($directory ?? $this->string($config, 'directory'), $disk),
            $this->bool($config, 'use_date_directories', false),
            $this->basePath($config['temp_directory'] ?? null),
        );
        $processor->setExtensionPolicy(
            ValueNormalizer::stringList($config['allowed_extensions'] ?? []),
            ValueNormalizer::stringList($config['blocked_extensions'] ?? []),
        );
        $processor->setChunkLimits(
            $this->int($config, 'max_chunk_count', 1_000),
            $this->int($config, 'max_chunk_size', 8 * 1024 * 1024),
        );

        $profile = $config['validation_profile'] ?? null;
        if (is_string($profile) && trim($profile) !== '') {
            $processor->setValidationProfile(trim($profile));
        } else {
            $processor->setValidationSettings(
                ValueNormalizer::stringList($config['allowed_file_types'] ?? []),
                $this->int($config, 'max_file_size', 5 * 1024 * 1024),
            );
        }

        $processor->setImageValidationSettings(
            $this->int($config, 'max_image_width', 0),
            $this->int($config, 'max_image_height', 0),
        );
        $processor->setMalwareScanner($this->malware->scanner());
        $processor->setMalwareScanMode($this->malware->mode());
        $processor->setTrustProfile(UploadTrustProfile::UNTRUSTED_DATA);

        return $processor;
    }

    private function basePath(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return PathHelper::isAbsolute($value)
            ? PathHelper::normalize($value)
            : $this->paths->base($value);
    }

    /** @param array<string, mixed> $config */
    private function bool(array $config, string $key, bool $default): bool
    {
        return ValueNormalizer::bool($config[$key] ?? $default, $default);
    }

    /** @param array<string, mixed> $config */
    private function int(array $config, string $key, int $default): int
    {
        return ValueNormalizer::int($config[$key] ?? $default, $default);
    }

    /** @return array<string, mixed> */
    private function section(string $name): array
    {
        return ValueNormalizer::associativeArray(
            $this->config->get('filesystem.' . $name, []),
        );
    }

    /** @param array<string, mixed> $config */
    private function string(array $config, string $key, string $default = ''): string
    {
        $value = $config[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function targetDisk(?string $disk, string $configured): string
    {
        $name = is_string($disk) && trim($disk) !== ''
            ? strtolower(trim($disk))
            : (trim($configured) !== '' ? strtolower(trim($configured)) : $this->storage->defaultFilesystem());
        $this->storage->configuration($name);

        return $name;
    }
}
