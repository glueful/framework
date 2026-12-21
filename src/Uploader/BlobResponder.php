<?php

declare(strict_types=1);

namespace Glueful\Uploader;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Exceptions\Domain\BusinessLogicException;
use Glueful\Http\Response;
use Glueful\Services\ImageSecurityValidator;
use Glueful\Storage\StorageManager;
use Glueful\Uploader\Contracts\MediaProcessorInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves a blob's bytes: the stored file (local BinaryFileResponse or a stream with Range
 * support), or a resized variant from the variant store or rendered on demand. Owns the
 * response headers: ETag, Cache-Control, Content-Disposition and nosniff.
 *
 * @internal Used by {@see \Glueful\Controllers\UploadController}.
 */
final class BlobResponder
{
    public function __construct(
        private readonly ApplicationContext $context,
        private readonly StorageManager $storage,
        private readonly ?MediaProcessorInterface $media = null,
        private readonly ?ImageSecurityValidator $imageSecurity = null,
    ) {
    }

    /**
     * A resized copy: the stored one when there is one (BlobVariantStore), else rendered and stored.
     * A stored copy anyone may see, on a disk that signs URLs, is a redirect to the store itself.
     *
     * @param array<string, mixed> $blob
     * @param array<string, int|string|null> $resize
     */
    public function variant(
        Request $request,
        array $blob,
        array $resize,
        ?string $cacheControl = null,
        bool $shareable = false,
    ): Response|SymfonyResponse {
        $storeEnabled = (bool) $this->getConfig('uploads.image_processing.cache_enabled', true);
        $cacheTtl = (int) $this->getConfig('uploads.image_processing.cache_ttl', 604800);
        $allowedFormats = (array) $this->getConfig('uploads.image_processing.allowed_formats', []);
        $etagEnabled = (bool) $this->getConfig('uploads.response.enable_etag', true);
        $cacheControl ??= $this->getCacheControl($cacheTtl);

        $format = $resize['format'] ?? null;
        if (
            $format !== null
            && $allowedFormats !== []
            && !in_array($format, $allowedFormats, true)
        ) {
            return Response::error('Unsupported image format', Response::HTTP_BAD_REQUEST);
        }

        // The blob's size and last update version the copy: an image changed in place keeps its
        // uuid, and must not be answered from the old copy or its ETag.
        $version = (string) ($blob['updated_at'] ?? '') . '|' . (string) ($blob['size'] ?? '');
        $etag = '"' . md5($this->buildCacheKey((string) ($blob['uuid'] ?? ''), $resize, $version)) . '"';

        if ($etagEnabled) {
            $ifNoneMatch = $request->headers->get('If-None-Match');
            if ($ifNoneMatch !== null && $ifNoneMatch === $etag) {
                return new SymfonyResponse('', 304, [
                    'ETag' => $etag,
                    'Cache-Control' => $cacheControl,
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        $expected = BlobVariantRenderer::expectedMime((string) ($blob['mime_type'] ?? ''), $resize);
        $store = $storeEnabled ? $this->variantStore() : null;
        // A signed URL is good for anyone holding it, so only a copy anyone may see is sent there.
        $signed = $shareable ? $store?->temporaryUrl($blob, $resize, $expected) : null;
        if ($signed !== null && $store !== null) {
            return new RedirectResponse($signed, 302, [
                // Half the URL's life, so a cache never hands out one that has expired.
                'Cache-Control' => 'public, max-age=' . max(1, intdiv($store->redirectTtl(), 2)),
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        $stored = $store?->get($blob, $resize, $expected);
        if ($stored !== null) {
            return $this->binaryResponse($stored, $expected, $cacheControl, $etagEnabled ? $etag : null);
        }

        // show() serves the original when the media seam is absent, so this path is unreachable
        // with a null processor — but say so loudly if it happens.
        if ($this->media === null) {
            throw new \RuntimeException('BlobResponder::variant() requires the media processor seam.');
        }
        $renderer = BlobVariantRenderer::fromContext($this->context, $this->media, $this->imageSecurity);
        if ($renderer === null) {
            throw new \RuntimeException('BlobResponder::variant() requires the media processor seam.');
        }
        try {
            ['data' => $data, 'mime' => $mime] = $renderer->render($blob, $resize);
        } catch (BusinessLogicException $e) {
            return Response::error($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // A copy that came back in another type than asked for would be stored under a name nothing
        // reads: it is served, not stored.
        if ($store !== null && $mime === $expected) {
            $store->put($blob, $resize, $mime, $data);
        }

        return $this->binaryResponse($data, $mime, $cacheControl, $etagEnabled ? $etag : null);
    }

    private function variantStore(): BlobVariantStore
    {
        $container = $this->context->getContainer();
        if ($container->has(BlobVariantStore::class)) {
            $store = $container->get(BlobVariantStore::class);
            if ($store instanceof BlobVariantStore) {
                return $store;
            }
        }

        return BlobVariantStore::fromContext($this->context);
    }

    /**
     * Serve a file with optional Range request support and ETag headers.
     *
     * The answer never holds the name the file is stored under, nor a hash of it: a bucket with a
     * CDN in front serves a file to whoever knows its name, private or not. A download is named
     * after the blob instead.
     *
     * @param array<string, mixed> $blob the blob's row; without it the download has no name of its own
     */
    public function file(
        Request $request,
        string $disk,
        string $path,
        string $mime,
        ?int $fileSize = null,
        ?string $cacheControl = null,
        array $blob = [],
    ): Response|BinaryFileResponse|StreamedResponse|SymfonyResponse {
        $rangeEnabled = (bool) $this->getConfig('uploads.response.enable_range_requests', true);
        $etagEnabled = (bool) $this->getConfig('uploads.response.enable_etag', true);
        $cacheControl ??= $this->getCacheControl();

        $uuid = (string) ($blob['uuid'] ?? '');
        $downloadName = self::downloadName($uuid, $path);
        $diskCfg = (array) $this->getConfig("storage.disks.{$disk}", []);

        // For local files, use BinaryFileResponse with Range support
        if (($diskCfg['driver'] ?? '') === 'local' && isset($diskCfg['root'])) {
            $fullPath = rtrim((string) $diskCfg['root'], '/') . '/' . ltrim($path, '/');
            if (is_file($fullPath)) {
                $response = new BinaryFileResponse($fullPath);
                $response->headers->set('Content-Type', $mime);
                $response->headers->set('Cache-Control', $cacheControl);
                $this->applyBlobSecurityHeaders($response, $mime, $downloadName);

                if ($etagEnabled && $uuid !== '') {
                    $etag = '"' . md5($uuid . '|' . BlobVersion::of($blob) . '|' . filemtime($fullPath)) . '"';
                    $response->headers->set('ETag', $etag);

                    $ifNoneMatch = $request->headers->get('If-None-Match');
                    if ($ifNoneMatch !== null && $ifNoneMatch === $etag) {
                        return new SymfonyResponse('', 304, [
                            'ETag' => $etag,
                            'Cache-Control' => $cacheControl,
                            'X-Content-Type-Options' => 'nosniff',
                        ]);
                    }
                }

                if ($rangeEnabled) {
                    $response->headers->set('Accept-Ranges', 'bytes');
                    // BinaryFileResponse handles Range requests automatically
                    $response->prepare($request);
                }

                return $response;
            }
        }

        // For non-local storage, use streaming with manual Range support
        try {
            $stream = $this->storage->disk($disk)->readStream($path);
        } catch (\Throwable) {
            return Response::notFound('Blob file not found');
        }
        if (!is_resource($stream)) {
            return Response::notFound('Blob file not found');
        }

        // Get file size if not provided
        if ($fileSize === null) {
            $stat = fstat($stream);
            $fileSize = $stat !== false ? ($stat['size'] ?? 0) : 0;
        }

        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => $cacheControl,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $this->contentDispositionFor($mime, $downloadName),
        ];

        if ($etagEnabled && $fileSize > 0 && $uuid !== '') {
            $etag = '"' . md5($uuid . '|' . BlobVersion::of($blob) . '|' . $fileSize) . '"';
            $headers['ETag'] = $etag;

            $ifNoneMatch = $request->headers->get('If-None-Match');
            if ($ifNoneMatch !== null && $ifNoneMatch === $etag) {
                fclose($stream);
                return new SymfonyResponse('', 304, [
                    'ETag' => $etag,
                    'Cache-Control' => $cacheControl,
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        // Handle Range requests for streaming
        if ($rangeEnabled && $fileSize > 0) {
            $headers['Accept-Ranges'] = 'bytes';
            $rangeHeader = $request->headers->get('Range');

            if ($rangeHeader !== null && preg_match('/bytes=(\d+)-(\d*)/', $rangeHeader, $matches) === 1) {
                $start = (int) $matches[1];
                $end = $matches[2] !== '' ? (int) $matches[2] : $fileSize - 1;

                if ($start >= $fileSize || $end >= $fileSize || $start > $end) {
                    fclose($stream);
                    return new SymfonyResponse(
                        'Range Not Satisfiable',
                        416,
                        ['Content-Range' => "bytes */{$fileSize}"]
                    );
                }

                $length = $end - $start + 1;
                if (!$this->advanceStream($stream, $start)) {
                    fclose($stream);
                    return Response::error('Failed to read blob', Response::HTTP_INTERNAL_SERVER_ERROR);
                }

                $response = new StreamedResponse(function () use ($stream, $length) {
                    $remaining = $length;
                    while ($remaining > 0 && !feof($stream)) {
                        $chunk = fread($stream, min(8192, $remaining));
                        if ($chunk === false) {
                            break;
                        }
                        echo $chunk;
                        $remaining -= strlen($chunk);
                    }
                    fclose($stream);
                }, 206);

                $response->headers->add($headers);
                $response->headers->set('Content-Length', (string) $length);
                $response->headers->set('Content-Range', "bytes {$start}-{$end}/{$fileSize}");

                return $response;
            }
        }

        // Full file response
        $response = new StreamedResponse(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        });
        $response->headers->add($headers);
        if ($fileSize > 0) {
            $response->headers->set('Content-Length', (string) $fileSize);
        }

        return $response;
    }

    /** What a blob's file is called in an answer: its uuid, with the stored file's extension. */
    public static function downloadName(string $uuid, string $path): string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $name = $uuid !== '' ? $uuid : 'download';

        return preg_match('/\A[A-Za-z0-9]{1,16}\z/', $extension) === 1 ? $name . '.' . $extension : $name;
    }

    /**
     * Move a read stream forward to $offset.
     *
     * Remote disks (S3, R2) hand back streams that cannot seek, so those read
     * forward and discard instead.
     *
     * @param resource $stream
     */
    private function advanceStream($stream, int $offset): bool
    {
        if (stream_get_meta_data($stream)['seekable']) {
            return fseek($stream, $offset) === 0;
        }

        $remaining = $offset;
        while ($remaining > 0) {
            $chunk = fread($stream, min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                return false;
            }
            $remaining -= strlen($chunk);
        }

        return true;
    }

    private function binaryResponse(
        string $data,
        string $mime,
        string $cacheControl,
        ?string $etag = null
    ): SymfonyResponse {
        $headers = [
            'Content-Type' => $mime,
            'Cache-Control' => $cacheControl,
            'Content-Length' => (string) strlen($data),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $this->contentDispositionFor($mime, 'variant'),
        ];

        if ($etag !== null) {
            $headers['ETag'] = $etag;
        }

        return new SymfonyResponse($data, 200, $headers);
    }

    private function applyBlobSecurityHeaders(
        SymfonyResponse $response,
        string $mime,
        string $filename
    ): void {
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', $this->contentDispositionFor($mime, $filename));
    }

    private function contentDispositionFor(string $mime, string $filename): string
    {
        $disposition = $this->isSafeInlineMime($mime)
            ? ResponseHeaderBag::DISPOSITION_INLINE
            : ResponseHeaderBag::DISPOSITION_ATTACHMENT;

        $safeFilename = $filename !== '' ? $filename : 'download';

        return (new ResponseHeaderBag())->makeDisposition($disposition, $safeFilename);
    }

    private function isSafeInlineMime(string $mime): bool
    {
        $normalized = strtolower(trim(explode(';', $mime, 2)[0]));

        return in_array($normalized, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    /**
     * The Cache-Control a blob's answer may carry, or null for the configured one. Only an answer
     * an anonymous, unsigned visitor would also get may sit in a shared cache (a CDN or proxy):
     * anything served because the request is signed in or signed is `private`, and the browser
     * revalidates it, so a lost permission applies on the next view. A public answer at the
     * blob's current version (`?v=`, see BlobVersion) is immutable: that URL never changes bytes.
     *
     * @param array<string, mixed> $blob
     */
    public function cacheControlFor(Request $request, array $blob, bool $shareable): ?string
    {
        if (!$shareable) {
            $private = $this->getConfig('uploads.response.private_cache_control');
            return is_string($private) && $private !== '' ? $private : 'private, no-cache';
        }

        $version = $request->query->get('v');
        if (is_string($version) && $version !== '' && hash_equals(BlobVersion::of($blob), $version)) {
            $immutable = $this->getConfig('uploads.response.immutable_cache_control');
            return is_string($immutable) && $immutable !== '' ? $immutable : 'public, max-age=31536000, immutable';
        }

        return null;
    }

    /**
     * Get Cache-Control header value from config or default.
     */
    private function getCacheControl(?int $maxAge = null): string
    {
        $configured = $this->getConfig('uploads.response.cache_control');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $maxAge = $maxAge ?? 86400;
        return 'public, max-age=' . $maxAge;
    }

    /**
     * @param array<string, mixed> $resize
     */
    private function buildCacheKey(string $uuid, array $resize, string $version): string
    {
        return 'blob_variant:' . sha1($uuid . '|' . $version . '|' . json_encode($resize));
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        return config($this->context, $key, $default);
    }
}
