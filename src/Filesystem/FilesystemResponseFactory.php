<?php

declare(strict_types=1);

namespace Infocyph\Foundation\Filesystem;

use Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration as CacheRunwire;
use Infocyph\Foundation\Config\ConfigRepository;
use Infocyph\Foundation\Support\ValueNormalizer;
use Infocyph\Pathwise\Integration\Runwire\RunwireExecutionContext;
use Infocyph\Pathwise\Results\DownloadPreparation;
use Infocyph\Pathwise\Storage\StorageContext;
use Infocyph\Pathwise\StreamHandler\DownloadProcessor;
use Infocyph\Pathwise\Utils\PathHelper;
use Infocyph\Webrick\Constants\HttpMethodEnum;
use Infocyph\Webrick\Request\Request;
use Infocyph\Webrick\Response\Body\FileBody;
use Infocyph\Webrick\Response\Conditional\ConditionalValidator;
use Infocyph\Webrick\Response\Conditional\Outcome;
use Infocyph\Webrick\Response\Response;

/** @api */
final readonly class FilesystemResponseFactory
{
    public function __construct(
        private ConfigRepository $config,
        private FilesystemTransferFactory $transfers,
        private StorageContext $storage,
        private FilesystemPublicFileResolver $publicFiles,
    ) {}

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function download(
        Request $request,
        string $path,
        ?string $downloadName = null,
        ?string $directory = null,
        ?string $disk = null,
        array $headers = [],
    ): Response {
        return $this->respond(
            request: $request,
            path: $path,
            downloadName: $downloadName,
            directory: $directory,
            disk: $disk,
            headers: $headers,
            inline: false,
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function inline(
        Request $request,
        string $path,
        ?string $downloadName = null,
        ?string $directory = null,
        ?string $disk = null,
        array $headers = [],
    ): Response {
        return $this->respond(
            request: $request,
            path: $path,
            downloadName: $downloadName,
            directory: $directory,
            disk: $disk,
            headers: $headers,
            inline: true,
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function publicFile(Request $request, string $relativePath, array $headers = []): Response
    {
        $resolved = $this->publicFiles->resolve($relativePath);

        return $this->respond(
            request: $request,
            path: $resolved->path,
            downloadName: basename($resolved->relativePath),
            directory: $this->publicFiles->root(),
            disk: null,
            headers: $headers,
            inline: true,
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function xAccelRedirect(
        Request $request,
        string $internalPath,
        string $path,
        ?string $downloadName = null,
        ?string $directory = null,
        ?string $disk = null,
        array $headers = [],
        bool $inline = false,
    ): Response {
        $this->assertOffloadEnabled('x_accel_redirect', 'X-Accel-Redirect');
        $resolvedInternalPath = trim($internalPath);
        if ($resolvedInternalPath === '') {
            throw new \InvalidArgumentException('The X-Accel-Redirect internal path must be non-empty.');
        }

        return $this->offloadResponse(
            request: $request,
            path: $path,
            headerName: 'X-Accel-Redirect',
            headerValue: $resolvedInternalPath,
            downloadName: $downloadName,
            directory: $directory,
            disk: $disk,
            headers: $headers,
            inline: $inline,
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \RuntimeException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    public function xSendfile(
        Request $request,
        string $path,
        ?string $downloadName = null,
        ?string $directory = null,
        ?string $disk = null,
        array $headers = [],
        bool $inline = false,
    ): Response {
        $this->assertOffloadEnabled('x_sendfile', 'X-Sendfile');
        $resolvedPath = $this->localPath($path, $disk);

        return $this->offloadResponse(
            request: $request,
            path: $path,
            headerName: 'X-Sendfile',
            headerValue: $resolvedPath,
            downloadName: $downloadName,
            directory: $directory,
            disk: $disk,
            headers: $headers,
            inline: $inline,
        );
    }

    /**
     * @return \Generator<int, string, mixed, void>
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private static function streamBoundChunks(
        DownloadProcessor $processor,
        DownloadPreparation $manifest,
        ?RunwireExecutionContext $context,
    ): \Generator {
        if ($context === null) {
            yield from $processor->streamChunks($manifest);

            return;
        }

        $chunks = $processor->streamChunks($manifest);
        $started = false;
        while (true) {
            // Bind only while advancing the lazy iterator, not across yield
            // into the host response emitter or another Fiber.
            $chunk = $processor->withRunwire($context, static function () use ($chunks, &$started): ?string {
                if ($started) {
                    $chunks->next();
                } else {
                    $chunks->rewind();
                    $started = true;
                }

                return $chunks->valid() ? $chunks->current() : null;
            });

            if ($chunk === null) {
                return;
            }

            yield $chunk;
        }
    }

    /**
     * @throws \LogicException
     */
    private function assertOffloadEnabled(string $driver, string $label): void
    {
        if (ValueNormalizer::bool(
            $this->config->get('filesystem.offload.' . $driver . '.enabled', false),
            false,
        )) {
            return;
        }

        throw new \LogicException(sprintf(
            '%s responses are disabled by filesystem.offload.%s.enabled.',
            $label,
            $driver,
        ));
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function freshRangeHeader(Request $request, DownloadPreparation $manifest): ?string
    {
        if (!$this->isGetOrHead($request)) {
            return null;
        }

        $rangeHeader = trim($request->getHeaderLine('Range'));
        if ($rangeHeader === '') {
            return null;
        }

        $validator = new ConditionalValidator($manifest->etag, $manifest->lastModified);

        return $validator->isRangeFresh($request) ? $rangeHeader : null;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function isGetOrHead(Request $request): bool
    {
        $method = HttpMethodEnum::normalize($request->getMethod());

        return $method === HttpMethodEnum::GET->value
            || $method === HttpMethodEnum::HEAD->value;
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function isHead(Request $request): bool
    {
        return HttpMethodEnum::normalize($request->getMethod()) === HttpMethodEnum::HEAD->value;
    }

    private function localBodyPath(string $path, ?string $disk): ?string
    {
        if ($path !== '' && PathHelper::hasScheme($path)) {
            return null;
        }
        if ($path !== '' && PathHelper::isAbsolute($path)) {
            return PathHelper::normalize($path);
        }

        try {
            return $this->storage->localPath($path, $disk);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function localPath(string $path, ?string $disk): string
    {
        if ($path !== '' && PathHelper::hasScheme($path)) {
            throw new \InvalidArgumentException('X-Sendfile requires a local filesystem path.');
        }
        if ($path !== '' && PathHelper::isAbsolute($path)) {
            return PathHelper::normalize($path);
        }

        return $this->storage->localPath($path, $disk);
    }

    /**
     * @param array<string, string|list<string>> ...$groups
     * @return array<string, string|list<string>>
     */
    private function mergeHeaders(array ...$groups): array
    {
        $merged = [];
        foreach ($groups as $group) {
            foreach ($group as $name => $value) {
                if ($name !== '') {
                    $merged[$name] = $value;
                }
            }
        }

        return $merged;
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function offloadResponse(
        Request $request,
        string $path,
        string $headerName,
        string $headerValue,
        ?string $downloadName,
        ?string $directory,
        ?string $disk,
        array $headers,
        bool $inline,
    ): Response {
        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower($name), ['x-sendfile', 'x-accel-redirect'], true)) {
                throw new \InvalidArgumentException('File offload headers are owned by the response factory.');
            }
        }

        [, , $manifest, $shortCircuit] = $this->prepareInitialDownload(
            $request,
            $path,
            $downloadName,
            $directory,
            $disk,
            $headers,
            $inline,
        );

        if ($shortCircuit instanceof Response) {
            return $shortCircuit;
        }

        $response = Response::empty(200);
        foreach ($this->mergeHeaders($manifest->headers, [$headerName => $headerValue], $headers) as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function prepareDownloadWithRunwire(
        DownloadProcessor $processor,
        string $path,
        ?string $downloadName,
        ?string $rangeHeader = null,
    ): DownloadPreparation {
        $borrowed = CacheRunwire::current();
        if ($borrowed === null) {
            return $processor->prepareDownload($path, $downloadName, $rangeHeader);
        }

        return $processor->withRunwire(
            new RunwireExecutionContext($borrowed->runtime, $borrowed->request, $borrowed->scope),
            static fn(DownloadProcessor $bound): DownloadPreparation => $bound->prepareDownload(
                $path,
                $downloadName,
                $rangeHeader,
            ),
        );
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array{0:DownloadProcessor,1:string,2:DownloadPreparation,3:?Response}
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function prepareInitialDownload(
        Request $request,
        string $path,
        ?string $downloadName,
        ?string $directory,
        ?string $disk,
        array $headers,
        bool $inline,
    ): array {
        [$processor, $resolvedPath] = $this->prepareProcessor($path, $directory, $disk, $inline);
        $manifest = $this->prepareDownloadWithRunwire($processor, $resolvedPath, $downloadName);

        return [$processor, $resolvedPath, $manifest, $this->shortCircuitResponse($request, $manifest, $headers)];
    }

    /**
     * @return array{0:DownloadProcessor,1:string}
     * @throws \InvalidArgumentException
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     */
    private function prepareProcessor(
        string $path,
        ?string $directory,
        ?string $disk,
        bool $inline,
    ): array {
        $processor = $this->transfers->download($directory, $disk);
        $processor->setForceAttachment(!$inline);

        return [$processor, $this->resolvedDownloadPath($path, $disk)];
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function resolvedDownloadPath(string $path, ?string $disk): string
    {
        if ($path !== '' && PathHelper::isAbsolute($path)) {
            return PathHelper::normalize($path);
        }

        return $this->storage->path($path, $disk);
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \Infocyph\Pathwise\Exceptions\DownloadException
     * @throws \Infocyph\Pathwise\Exceptions\FileNotFoundException
     * @throws \Infocyph\Pathwise\Exceptions\FileSizeExceededException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \LogicException
     * @throws \Throwable
     * @throws \League\Flysystem\FilesystemException
     * @throws \Infocyph\Runwire\Exception\CancelledException
     */
    private function respond(
        Request $request,
        string $path,
        ?string $downloadName,
        ?string $directory,
        ?string $disk,
        array $headers,
        bool $inline,
    ): Response {
        [$processor, $resolvedPath, $baseManifest, $shortCircuit] = $this->prepareInitialDownload(
            $request,
            $path,
            $downloadName,
            $directory,
            $disk,
            $headers,
            $inline,
        );

        if ($shortCircuit instanceof Response) {
            return $shortCircuit;
        }

        $rangeHeader = $this->freshRangeHeader($request, $baseManifest);
        $manifest = $rangeHeader === null
            ? $baseManifest
            : $this->prepareDownloadWithRunwire($processor, $resolvedPath, $downloadName, $rangeHeader);
        $mergedHeaders = $this->mergeHeaders($manifest->headers, $headers);

        if ($this->isHead($request)) {
            return new Response($manifest->status, '', $mergedHeaders);
        }

        $localPath = $this->localBodyPath($path, $disk);
        if ($localPath !== null) {
            return new Response(
                $manifest->status,
                new FileBody(
                    $localPath,
                    $manifest->range->start ?? 0,
                    $manifest->range->contentLength,
                ),
                $mergedHeaders,
            );
        }

        $borrowed = CacheRunwire::current();
        $runwire = $borrowed === null
            ? null
            : new RunwireExecutionContext($borrowed->runtime, $borrowed->request, $borrowed->scope);
        $response = Response::stream(
            producer: self::streamBoundChunks($processor, $manifest, $runwire),
            status: $manifest->status,
        );

        foreach ($mergedHeaders as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function shortCircuitResponse(Request $request, DownloadPreparation $manifest, array $headers): ?Response
    {
        $validator = new ConditionalValidator($manifest->etag, $manifest->lastModified);
        $outcome = $validator->evaluate($request);
        if ($outcome->state === Outcome::PASS) {
            return null;
        }

        $status = !$this->isGetOrHead($request) && $outcome->http === 304 ? 412 : $outcome->http;
        $response = Response::empty($status);
        foreach ($this->mergeHeaders($outcome->headers, $headers) as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
