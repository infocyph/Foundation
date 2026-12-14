<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Filesystem;

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Pathwise\Integration\Runwire\RunwireExecutionContext;
use Infocyph\Pathwise\Results\ChunkUploadState;
use Infocyph\Pathwise\StreamHandler\UploadProcessor;
use Infocyph\Pathwise\StreamHandler\UploadSource;
use Infocyph\Webrick\Request\Core\UploadedFile;
use Infocyph\Webrick\Request\Request;

/**
 * Application-facing upload request handling and chunk finalization.
 *
 * @api
 */
final readonly class FilesystemUploadRequestHandler
{
    public function __construct(private FilesystemTransferFactory $transfers) {}

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToCreateDirectory
     * @throws \RuntimeException
     */
    public function finalizeChunkUpload(string $uploadId, ?string $directory = null, ?string $disk = null): string
    {
        return $this->withRunwire(
            $this->transfers->upload($directory, $disk),
            static fn(UploadProcessor $processor): string => $processor->finalizeChunkUpload($uploadId),
        );
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToCreateDirectory
     * @throws \RuntimeException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     */
    public function processChunkUploadRequest(
        Request $request,
        string $field = 'file',
        ?string $uploadId = null,
        ?int $chunkIndex = null,
        ?int $totalChunks = null,
        ?string $originalFilename = null,
        ?string $directory = null,
        ?string $disk = null,
    ): ChunkUploadState {
        $processor = $this->transfers->upload($directory, $disk);
        $file = $this->uploadedFile($request, $field);
        $resolvedUploadId = $this->resolveString(
            $uploadId,
            [$request->data('upload_id'), $request->data('uploadId')],
            'upload ID',
        );
        $resolvedChunkIndex = $this->resolveInt(
            $chunkIndex,
            [$request->data('chunk_index'), $request->data('chunkIndex')],
            'chunk index',
        );
        $resolvedTotalChunks = $this->resolveInt(
            $totalChunks,
            [$request->data('total_chunks'), $request->data('totalChunks')],
            'total chunks',
        );
        $resolvedFilename = $this->resolveFilename($originalFilename, $request, $file, $field);

        $source = $this->source($file, $resolvedFilename);

        return $this->withRunwire(
            $processor,
            static fn(UploadProcessor $bound): ChunkUploadState => $bound->processChunkUploadSource(
                $source,
                $resolvedUploadId,
                $resolvedChunkIndex,
                $resolvedTotalChunks,
                $resolvedFilename,
            ),
        );
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \League\Flysystem\UnableToCreateDirectory
     * @throws \RuntimeException
     */
    public function processUploadRequest(
        Request $request,
        string $field = 'file',
        ?string $directory = null,
        ?string $disk = null,
    ): string {
        $file = $this->uploadedFile($request, $field);
        $clientName = $file->getClientFilename() ?? $field;

        $source = $this->source($file, $clientName);

        return $this->withRunwire(
            $this->transfers->upload($directory, $disk),
            static fn(UploadProcessor $processor): string => $processor->ingestSource($source),
        );
    }

    /** @throws \InvalidArgumentException */
    private function resolveFilename(?string $filename, Request $request, UploadedFile $file, string $field): string
    {
        if (is_string($filename) && trim($filename) !== '') {
            return trim($filename);
        }

        return $this->resolveString(
            null,
            [$request->data('original_filename'), $request->data('originalFilename')],
            'original filename',
            $file->getClientFilename() ?? $field,
        );
    }

    /**
     * @param list<mixed> $candidates
     * @throws \InvalidArgumentException
     */
    private function resolveInt(?int $value, array $candidates, string $label): int
    {
        if ($value !== null) {
            return $this->validatedInt($value, $label);
        }

        $resolved = null;
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }

            $parsed = $this->validatedInt($candidate, $label);
            if ($resolved !== null && $resolved !== $parsed) {
                throw new \InvalidArgumentException(sprintf('Conflicting %s values in the upload request.', $label));
            }

            $resolved = $parsed;
        }

        return $resolved ?? throw new \InvalidArgumentException(sprintf(
            'Unable to resolve the %s for the chunk upload request.',
            $label,
        ));
    }

    /**
     * @param list<mixed> $candidates
     * @throws \InvalidArgumentException
     */
    private function resolveString(?string $value, array $candidates, string $label, ?string $default = null): string
    {
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }

        $resolved = null;
        foreach ($candidates as $candidate) {
            if ($candidate === null) {
                continue;
            }
            if (!is_string($candidate) || trim($candidate) === '') {
                throw new \InvalidArgumentException(sprintf('The %s must be a non-empty string.', $label));
            }
            $candidate = trim($candidate);
            if ($resolved !== null && $resolved !== $candidate) {
                throw new \InvalidArgumentException(sprintf('Conflicting %s values in the upload request.', $label));
            }
            $resolved = $candidate;
        }

        return $resolved ?? $default ?? throw new \InvalidArgumentException(sprintf(
            'Unable to resolve the %s for the chunk upload request.',
            $label,
        ));
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\UploadException
     */
    private function source(UploadedFile $file, string $fallbackName): UploadSource
    {
        return UploadSource::fromMover(
            static function (string $target) use ($file): void {
                $file->moveTo($target);
            },
            $file->getClientFilename() ?? $fallbackName,
            $file->getSize(),
            $file->getClientMediaType(),
            $file->getError(),
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function uploadedFile(Request $request, string $field): UploadedFile
    {
        $file = $request->file($field);
        if (!$file instanceof UploadedFile) {
            throw new \InvalidArgumentException(sprintf(
                'Uploaded file field "%s" is missing or invalid.',
                $field,
            ));
        }

        return $file;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validatedInt(mixed $candidate, string $label): int
    {
        if (is_int($candidate) && $candidate >= 0) {
            return $candidate;
        }

        if (is_string($candidate) && preg_match('/\A(?:0|[1-9][0-9]*)\z/D', $candidate) === 1) {
            $parsed = filter_var($candidate, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if (is_int($parsed)) {
                return $parsed;
            }
        }

        throw new \InvalidArgumentException(sprintf('The %s must be a non-negative decimal integer.', $label));
    }

    /**
     * @template T
     * @param callable(UploadProcessor):T $operation
     * @return T
     * @throws \LogicException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     * @throws \Throwable
     * @throws \InvalidArgumentException
     */
    private function withRunwire(UploadProcessor $processor, callable $operation): mixed
    {
        $borrowed = CacheRunwire::current();
        if ($borrowed === null) {
            return $operation($processor);
        }

        return $processor->withRunwire(
            new RunwireExecutionContext($borrowed->runtime, $borrowed->request, $borrowed->scope),
            $operation,
        );
    }
}
