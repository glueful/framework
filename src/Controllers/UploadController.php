<?php

declare(strict_types=1);

namespace Glueful\Controllers;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Controllers\DTOs\BlobDeletedData;
use Glueful\Controllers\DTOs\BlobInfoData;
use Glueful\Controllers\DTOs\SignedUrlData;
use Glueful\Controllers\DTOs\UploadResultData;
use Glueful\Helpers\RequestHelper;
use Glueful\Helpers\Utils;
use Glueful\Http\Response;
use Glueful\Repository\BlobRepository;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiRequestBody;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\QueryParam;
use Glueful\Services\ImageSecurityValidator;
use Glueful\Storage\Contracts\NativeSignedUrlProviderInterface;
use Glueful\Storage\Contracts\StorageDriverRegistryInterface;
use Glueful\Storage\StorageManager;
use Glueful\Storage\Support\UrlGenerator;
use Glueful\Uploader\Contracts\MediaProcessorInterface;
use Glueful\Uploader\Contracts\BlobAccessContext;
use Glueful\Uploader\Contracts\BlobAction;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobCreatedHook;
use Glueful\Uploader\Contracts\BlobPublicUrlProvider;
use Glueful\Uploader\Contracts\NullBlobAccessPolicy;
use Glueful\Uploader\Contracts\NullBlobCreatedHook;
use Glueful\Uploader\BlobAccessGate;
use Glueful\Uploader\BlobResponder;
use Glueful\Uploader\BlobVariantRenderer;
use Glueful\Uploader\BlobVersion;
use Glueful\Uploader\FileUploader;
use Glueful\Uploader\Jobs\GenerateBlobVariantsJob;
use Glueful\Uploader\UploadException;
use Glueful\Validation\ValidationException;
use Glueful\Support\SignedUrl;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

class UploadController extends BaseController
{
    private FileUploader $uploader;
    private BlobRepository $blobs;
    private StorageManager $storage;
    private UrlGenerator $urls;
    private BlobCreatedHook $createdHook;
    private BlobAccessPolicy $accessPolicy;
    private LoggerInterface $logger;
    private BlobResponder $responder;
    private BlobAccessGate $access;

    public function __construct(
        ApplicationContext $context,
        FileUploader $uploader,
        BlobRepository $blobRepository,
        StorageManager $storage,
        UrlGenerator $urls,
        private readonly ?MediaProcessorInterface $media = null,
        ?ImageSecurityValidator $imageSecurity = null,
        ?BlobCreatedHook $createdHook = null,
        ?BlobAccessPolicy $accessPolicy = null,
        ?LoggerInterface $logger = null,
        private readonly ?BlobPublicUrlProvider $publicUrlProvider = null,
    ) {
        parent::__construct($context);
        $this->uploader = $uploader;
        $this->blobs = $blobRepository;
        $this->storage = $storage;
        $this->urls = $urls;
        $this->createdHook = $createdHook ?? new NullBlobCreatedHook();
        $this->accessPolicy = $accessPolicy ?? new NullBlobAccessPolicy();
        $this->logger = $logger ?? new NullLogger();
        $this->responder = new BlobResponder($context, $storage, $media, $imageSecurity);
        $this->access = new BlobAccessGate($context, $this->accessPolicy);
    }

    #[ApiOperation(
        summary: 'Upload File',
        description: 'Upload a file via multipart form data or base64 encoding.',
        tags: ['Blobs'],
    )]
    #[ApiRequestBody(
        contentType: 'multipart/form-data',
        inlineSchema: [
            'type' => 'object',
            'properties' => [
                'file' => ['type' => 'string', 'format' => 'binary'],
                'path_prefix' => ['type' => 'string'],
                'visibility' => ['type' => 'string', 'enum' => ['public', 'private']],
            ],
            'required' => ['file'],
        ],
    )]
    #[ApiResponse(201, UploadResultData::class, description: 'Upload successful')]
    #[ApiResponse(400, description: 'Missing file upload or invalid base64 data')]
    #[ApiResponse(401, description: 'Authentication required')]
    #[ApiResponse(413, description: 'File too large')]
    #[ApiResponse(415, description: 'Unsupported file type')]
    public function upload(Request $request): Response
    {
        if (!(bool) $this->getConfig('uploads.enabled', true)) {
            return Response::notFound('Uploads are disabled');
        }

        if ($this->access->requiresAuthFor('upload') && Utils::getUser() === null) {
            return Response::unauthorized('Authentication required');
        }

        $payload = RequestHelper::getRequestData($request);
        $fileInput = $request->files->get('file');
        $tempFile = null;

        try {
            if ($fileInput === null) {
                if (($payload['type'] ?? '') !== 'base64') {
                    return Response::error('Missing file upload', Response::HTTP_BAD_REQUEST);
                }

                $base64 = (string) ($payload['data'] ?? '');
                if ($base64 === '') {
                    return Response::error('Missing base64 data', Response::HTTP_BAD_REQUEST);
                }

                $tempFile = $this->uploader->handleBase64Upload($base64);
                $mime = (string) ($payload['mime_type'] ?? $this->detectMime($tempFile));
                $filename = (string) ($payload['filename'] ?? ('upload.' . $this->extensionFromMime($mime)));
                $size = filesize($tempFile) ?: 0;

                $fileInput = [
                    'name' => $filename,
                    'type' => $mime,
                    'tmp_name' => $tempFile,
                    'error' => UPLOAD_ERR_OK,
                    'size' => $size,
                ];
            }

            $pathPrefix = $this->buildPathPrefix(
                is_string($payload['path_prefix'] ?? null) ? $payload['path_prefix'] : null
            );

            $disk = (string) $this->getConfig('uploads.disk', 'uploads');
            $defaultDisk = (string) $this->getConfig('storage.default', 'uploads');
            $uploader = $disk !== '' && $disk !== $defaultDisk
                ? new FileUploader(storageDriver: $disk, context: $this->getContext(), media: $this->media)
                : $this->uploader;

            // Determine visibility
            $visibility = $payload['visibility'] ?? null;
            if (!is_string($visibility) || !in_array($visibility, ['public', 'private'], true)) {
                $visibility = (string) $this->getConfig('uploads.default_visibility', 'private');
            }

            $thumbCfg = (array) $this->getConfig('uploads.thumbnails', []);
            $result = $uploader->uploadMedia($fileInput, $pathPrefix, [
                'generate_thumbnail' => false,
                'thumbnail_width' => $thumbCfg['width'] ?? null,
                'thumbnail_height' => $thumbCfg['height'] ?? null,
                'thumbnail_quality' => $thumbCfg['quality'] ?? null,
                'save_to_blobs' => true,
                'visibility' => $visibility,
            ]);

            $blobUuid = (string) ($result['blob_uuid'] ?? '');
            try {
                $this->createdHook->onBlobCreated($blobUuid, $this->access->authenticatedUserUuid());
            } catch (\Throwable $exception) {
                $this->compensateOwnerlessBlob($uploader, $blobUuid, (string) ($result['path'] ?? ''));
                $this->logger->error('upload.tenant_attribution_failed', [
                    'blob_uuid' => $blobUuid,
                    'error' => $exception->getMessage(),
                ]);

                return Response::error(
                    'Upload could not be attributed to a tenant',
                    Response::HTTP_INTERNAL_SERVER_ERROR,
                );
            }

            // The image's resized copies, made by the queue ahead of the first request for them.
            if (BlobVariantRenderer::formatFromMime((string) ($result['mime_type'] ?? '')) !== null) {
                GenerateBlobVariantsJob::dispatchFor($this->getContext(), $blobUuid);
            }

            // Read back as the route will read it: the database may fill timestamps itself, and the
            // hook may have changed the visibility.
            $stored = $blobUuid !== '' ? $this->blobs->findByUuidWithDeleteFilter($blobUuid) : null;

            // A thumbnail file has no row of its own, so nothing could keep it private: a private
            // image gets a link to a resized copy instead.
            $private = $visibility !== 'public' || ($stored['visibility'] ?? 'public') !== 'public';
            if (!$private && (bool) ($thumbCfg['enabled'] ?? true)) {
                try {
                    $result['thumb_url'] = $uploader->generateThumbnailFor(
                        $fileInput,
                        $pathPrefix,
                        (string) ($result['filename'] ?? ''),
                        (string) ($result['mime_type'] ?? ''),
                        [
                            'thumbnail_width' => $thumbCfg['width'] ?? null,
                            'thumbnail_height' => $thumbCfg['height'] ?? null,
                            'thumbnail_quality' => $thumbCfg['quality'] ?? null,
                        ],
                    );
                } catch (\Throwable $exception) {
                    $this->logger->warning('upload.thumbnail.deferred_failed', [
                        'blob_uuid' => $blobUuid,
                        'error' => $exception->getMessage(),
                    ]);
                    $result['thumb_url'] = null;
                }
            }

            // Add visibility to response, and the version a `?v=` URL names (see BlobVersion).
            $result['visibility'] = $stored['visibility'] ?? $visibility;
            if ($stored !== null) {
                $result['version'] = BlobVersion::of($stored);
            }
            if ($private) {
                $result = $this->withoutStorageName($request, $result, $stored ?? ['uuid' => $blobUuid], $thumbCfg);
            }

            return Response::created($result, 'Upload successful');
        } catch (ValidationException $e) {
            return Response::error($e->getMessage(), Response::HTTP_BAD_REQUEST);
        } catch (UploadException $e) {
            // The storage's message holds the name the file was to be stored under, and a write that
            // failed late may have left it there.
            $this->logger->error('upload.failed', ['error' => $e->getMessage()]);

            return Response::error('Upload failed', Response::HTTP_INTERNAL_SERVER_ERROR);
        } finally {
            if ($tempFile !== null && is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    #[ApiOperation(
        summary: 'Blob Metadata',
        description: 'Retrieve blob metadata without downloading the file content',
        tags: ['Blobs'],
    )]
    #[ApiResponse(200, BlobInfoData::class, description: 'Blob metadata retrieved')]
    #[ApiResponse(401, description: 'Authentication required')]
    #[ApiResponse(404, description: 'Blob not found')]
    public function info(Request $request, string $uuid): BlobInfoData|Response
    {
        if ($this->access->requiresAuthFor('info') && Utils::getUser() === null) {
            return Response::unauthorized('Authentication required');
        }

        $blob = $this->blobs->findByUuidWithDeleteFilter($uuid);
        if ($blob === null) {
            return Response::notFound('Blob not found');
        }

        $allowed = $this->accessPolicy->authorizeAccess(
            $blob,
            new BlobAccessContext(BlobAction::INFO, $this->access->authenticatedUserUuid(), false),
        );
        if (!$allowed) {
            return Response::notFound('Blob not found');
        }

        $rawPath = (string) ($blob['url'] ?? '');
        // The storage address of a private blob never expires where its bucket has a public one.
        // Its route decides who may have it. A signed link is another permission (signedUrl()).
        $blob['url'] = ($blob['visibility'] ?? 'private') === 'public'
            ? $this->resolveBlobUrl($blob)
            : $this->blobRoute($request, $blob);
        $blob['version'] = BlobVersion::of($blob);

        $native = $this->maybeNativeUrl($blob, $rawPath);
        if ($native !== null) {
            $blob['native_url'] = $native;
        }

        return new BlobInfoData($blob);
    }

    /**
     * @return Response|BinaryFileResponse|StreamedResponse|\Symfony\Component\HttpFoundation\Response
     */
    #[ApiOperation(
        summary: 'Retrieve Blob',
        description: 'Retrieve blob file content with optional image resizing.',
        tags: ['Blobs'],
    )]
    #[QueryParam('width', 'integer', 'Resize target width in pixels (images only)')]
    #[QueryParam('height', 'integer', 'Resize target height in pixels (images only)')]
    #[QueryParam('quality', 'integer', 'Output quality 1-100 (images only)')]
    #[QueryParam('format', 'string', 'Output format for conversion (images only)')]
    #[QueryParam('fit', 'string', 'Resize fit mode (images only)')]
    #[ApiResponse(
        200,
        contentType: 'application/octet-stream',
        body: 'binary',
        description: 'File content with appropriate Content-Type header',
    )]
    #[ApiResponse(401, description: 'Authentication required for private blob')]
    #[ApiResponse(404, description: 'Blob not found')]
    public function show(
        Request $request,
        string $uuid
    ): Response|BinaryFileResponse|StreamedResponse|\Symfony\Component\HttpFoundation\Response {
        $blob = $this->blobs->findByUuidWithDeleteFilter($uuid);
        if ($blob === null) {
            return Response::notFound('Blob not found');
        }

        // Check access based on visibility and auth
        $signatureValid = $this->access->hasValidSignature($request);
        $accessDenied = $this->access->checkBlobAccess($request, $blob, $signatureValid);
        if ($accessDenied !== null) {
            return $accessDenied;
        }
        $allowed = $this->accessPolicy->authorizeAccess(
            $blob,
            new BlobAccessContext(BlobAction::VIEW, $this->access->authenticatedUserUuid(), $signatureValid),
        );
        if (!$allowed) {
            return Response::notFound('Blob not found');
        }
        $shareable = $this->access->isShareable($blob, $signatureValid, $allowed);
        $cacheControl = $this->responder->cacheControlFor($request, $blob, $shareable);

        $disk = $this->resolveDisk($blob);
        $path = (string) ($blob['url'] ?? '');
        if ($path === '') {
            return Response::notFound('Blob file not found');
        }

        $mime = (string) ($blob['mime_type'] ?? 'application/octet-stream');
        // Only raster formats have variants. A vector image (SVG) served with a width hint
        // is the original: the raster validator would refuse it with a 422 otherwise.
        $isImage = $this->formatFromMime($mime) !== null;
        $resize = $this->getResizeParams($request);

        if (
            $isImage
            && $resize !== null
            && $this->media !== null
            && (bool) $this->getConfig('uploads.image_processing.enabled', true)
        ) {
            // The blob's size and last update version the variant: an image changed in place
            // keeps its uuid, and must not be answered from the old variant or its ETag.
            return $this->responder->variant($request, $blob, $resize, $cacheControl, $shareable);
        }

        // No media processor bound: width/height/quality fall through to serving
        // the ORIGINAL. An explicit format conversion, however, cannot be honored
        // without a processor — fail loudly rather than serve a differently-typed
        // original.
        if ($isImage && $resize !== null && $this->media === null && ($resize['format'] ?? null) !== null) {
            return Response::error('Image format conversion is not available', 415);
        }

        $size = isset($blob['size']) ? (int) $blob['size'] : null;

        return $this->responder->file($request, $disk, $path, $mime, $size, $cacheControl, $blob);
    }

    /**
     * Generate a signed URL for temporary access to a private blob.
     */
    #[ApiOperation(
        summary: 'Generate Signed URL',
        description: 'Generate a temporary signed URL for accessing a private blob.',
        tags: ['Blobs'],
    )]
    #[QueryParam('ttl', 'integer', 'URL lifetime in seconds (default: 3600, max: 604800)')]
    #[ApiResponse(200, SignedUrlData::class, description: 'Signed URL generated')]
    #[ApiResponse(400, description: 'Signed URLs are disabled')]
    #[ApiResponse(401, description: 'Authentication required')]
    #[ApiResponse(404, description: 'Blob not found')]
    public function signedUrl(Request $request, string $uuid): SignedUrlData|Response
    {
        if (Utils::getUser() === null) {
            return Response::unauthorized('Authentication required');
        }

        if (!(bool) $this->getConfig('uploads.signed_urls.enabled', true)) {
            return Response::error('Signed URLs are disabled', Response::HTTP_BAD_REQUEST);
        }

        $blob = $this->blobs->findByUuidWithDeleteFilter($uuid);
        if ($blob === null) {
            return Response::notFound('Blob not found');
        }

        $allowed = $this->accessPolicy->authorizeAccess(
            $blob,
            new BlobAccessContext(BlobAction::SIGN, $this->access->authenticatedUserUuid(), false),
        );
        if (!$allowed) {
            return Response::notFound('Blob not found');
        }

        $ttl = $request->query->getInt('ttl', 0);
        if ($ttl <= 0) {
            $ttl = (int) $this->getConfig('uploads.signed_urls.ttl', 3600);
        }

        // Cap TTL at 7 days
        $maxTtl = 7 * 24 * 60 * 60;
        if ($ttl > $maxTtl) {
            $ttl = $maxTtl;
        }

        $signedUrl = SignedUrl::make($this->getContext())->generate($this->blobRoute($request, $blob), $ttl);

        $rawPath = (string) ($blob['url'] ?? '');
        $native = $this->maybeNativeUrl($blob, $rawPath);

        return (new SignedUrlData(
            uuid: $uuid,
            signed_url: $signedUrl,
            expires_in: $ttl,
            expires_at: date('Y-m-d H:i:s', time() + $ttl),
        ))->withNativeUrl($native);
    }

    #[ApiOperation(
        summary: 'Delete Blob',
        description: 'Soft-delete a blob and remove its underlying file from storage',
        tags: ['Blobs'],
    )]
    #[ApiResponse(200, BlobDeletedData::class, description: 'Blob deleted')]
    #[ApiResponse(401, description: 'Authentication required')]
    #[ApiResponse(404, description: 'Blob not found')]
    public function delete(Request $request, string $uuid): BlobDeletedData|Response
    {
        if ($this->access->requiresAuthFor('delete') && Utils::getUser() === null) {
            return Response::unauthorized('Authentication required');
        }

        $blob = $this->blobs->findByUuidWithDeleteFilter($uuid, true);
        if ($blob === null) {
            return Response::notFound('Blob not found');
        }

        $allowed = $this->accessPolicy->authorizeAccess(
            $blob,
            new BlobAccessContext(BlobAction::DELETE, $this->access->authenticatedUserUuid(), false),
        );
        if (!$allowed) {
            return Response::notFound('Blob not found');
        }

        $disk = $this->resolveDisk($blob);
        $path = (string) ($blob['url'] ?? '');
        if ($path !== '') {
            $this->storage->disk($disk)->delete($path);
        }

        $this->blobs->updateStatus($uuid, 'deleted');

        return new BlobDeletedData($uuid);
    }

    /**
     * @return array{width: int|null, height: int|null, quality: int|null, format: string|null, fit: string|null}|null
     */
    private function getResizeParams(Request $request): ?array
    {
        $width = $request->query->getInt('width', 0);
        $height = $request->query->getInt('height', 0);
        $quality = $request->query->getInt('quality', 0);
        $format = $request->query->get('format');
        $fit = $request->query->get('fit');

        if ($width <= 0 && $height <= 0 && $quality <= 0 && $format === null && $fit === null) {
            return null;
        }

        return [
            'width' => $width > 0 ? $width : null,
            'height' => $height > 0 ? $height : null,
            'quality' => $quality > 0 ? $quality : null,
            'format' => is_string($format) && $format !== '' ? $format : null,
            'fit' => is_string($fit) && $fit !== '' ? $fit : null,
        ];
    }

    /**
     * @param array<string, mixed> $blob
     */
    private function resolveDisk(array $blob): string
    {
        $disk = (string) ($blob['storage_type'] ?? '');
        if ($disk !== '') {
            return $disk;
        }

        return (string) $this->getConfig('uploads.disk', 'uploads');
    }

    /**
     * @param array<string, mixed> $blob
     */
    private function resolveBlobUrl(array $blob): string
    {
        $path = (string) ($blob['url'] ?? '');
        $disk = $this->resolveDisk($blob);

        return $path !== '' ? $this->urls->url($path, $disk) : '';
    }

    /**
     * The blob's own route, on the origin its links are made for.
     *
     * @param array<string, mixed> $blob
     */
    private function blobRoute(Request $request, array $blob): string
    {
        $origin = $this->publicUrlProvider?->publicBaseUrl($blob) ?? $request->getSchemeAndHttpHost();

        return self::blobUrl($this->getContext(), $origin, (string) ($blob['uuid'] ?? ''));
    }

    /**
     * The answer to a private upload, without the name its file is stored under: `url` is a signed
     * link, or the plain route when the uploader may not have one, `thumb_url` the same for a
     * resized copy, `filename` the blob's uuid and extension, and `path` null.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $blob
     * @param array<string, mixed> $thumbCfg
     * @return array<string, mixed>
     */
    private function withoutStorageName(Request $request, array $result, array $blob, array $thumbCfg): array
    {
        $mime = (string) ($result['mime_type'] ?? '');
        $resized = (bool) ($thumbCfg['enabled'] ?? true)
            && (bool) $this->getConfig('filesystem.uploader.thumbnail_enabled', true)
            && (bool) $this->getConfig('uploads.image_processing.enabled', true)
            && $this->formatFromMime($mime) !== null
            && $this->media?->supportsThumbnail($mime) === true;

        $result['url'] = $this->linkForUploader($request, $blob);
        $size = array_filter([
            'width' => (int) ($thumbCfg['width'] ?? 400),
            'height' => (int) ($thumbCfg['height'] ?? 400),
            'quality' => (int) ($thumbCfg['quality'] ?? 0),
        ], static fn(int $value): bool => $value > 0);
        // Cropped to fill the size, as a thumbnail file is.
        $result['thumb_url'] = !$resized
            ? null
            : $this->linkForUploader($request, $blob, array_map('strval', $size) + ['fit' => 'cover']);
        $result['filename'] = BlobResponder::downloadName((string) ($blob['uuid'] ?? ''), (string) $result['filename']);
        $result['path'] = null;

        return $result;
    }

    /**
     * @param array<string, mixed> $blob
     * @param array<string, string> $params
     */
    private function linkForUploader(Request $request, array $blob, array $params = []): string
    {
        $url = $this->blobRoute($request, $blob);
        $maySign = (bool) $this->getConfig('uploads.signed_urls.enabled', true)
            && $this->accessPolicy->authorizeAccess(
                $blob,
                new BlobAccessContext(BlobAction::SIGN, $this->access->authenticatedUserUuid(), false),
            );
        if ($maySign) {
            try {
                $ttl = max(1, (int) $this->getConfig('uploads.signed_urls.ttl', 3600));

                return SignedUrl::make($this->getContext())->generate($url, $ttl, $params);
            } catch (\RuntimeException $exception) {
                // No signing secret is configured. The file is stored, so the upload has worked.
                $this->logger->warning('upload.link_not_signed', ['error' => $exception->getMessage()]);
            }
        }

        return $params === [] ? $url : $url . '?' . http_build_query($params);
    }

    /**
     * The URL of a blob's `GET /blobs/{uuid}` route on the given origin. routes/blobs.php is
     * mounted under the API prefix (RouteManifest), so the path carries api_prefix(). Given the
     * blob row, the URL names its current version (`?v=`), which a public blob answers with a
     * year-long immutable cache.
     *
     * @param array<string, mixed>|null $blob
     */
    public static function blobUrl(
        ApplicationContext $context,
        string $origin,
        string $uuid,
        ?array $blob = null,
    ): string {
        $url = rtrim($origin, '/') . api_prefix($context) . '/blobs/' . rawurlencode($uuid);

        return $blob === null ? $url : $url . '?v=' . BlobVersion::of($blob);
    }

    /**
     * Decide whether to expose a native object-store URL for a blob, and mint it.
     *
     * @param array<string, mixed> $policy
     * @param callable(int): (string|null) $signer
     */
    public static function nativeUrlFor(
        array $policy,
        string $disk,
        string $visibility,
        callable $signer,
        int $defaultTtl
    ): ?string {
        /** @var array<string, array<string, mixed>> $disks */
        $disks = (array) ($policy['disks'] ?? []);
        $diskPolicy = $disks[$disk] ?? null;
        if (!is_array($diskPolicy) || ($diskPolicy['enabled'] ?? false) !== true) {
            return null;
        }

        if ($visibility === 'public') {
            if (($diskPolicy['public'] ?? false) !== true) {
                return null;
            }

            return $signer($defaultTtl);
        }

        if (($diskPolicy['private'] ?? false) !== true) {
            return null;
        }

        $maxTtl = (int) ($policy['max_private_ttl'] ?? 900);
        $ttl = (int) ($diskPolicy['private_ttl'] ?? $defaultTtl);
        if ($ttl <= 0 || $ttl > $maxTtl) {
            $ttl = $maxTtl;
        }

        return $signer($ttl);
    }

    /**
     * Resolve a disk factory and sign the raw stored object path.
     *
     * @param array<string, mixed> $policy
     * @param array<string, mixed> $diskConfig
     */
    public static function nativeUrlViaRegistry(
        StorageDriverRegistryInterface $registry,
        array $policy,
        string $disk,
        array $diskConfig,
        string $visibility,
        string $rawPath,
        int $defaultTtl
    ): ?string {
        if ($rawPath === '') {
            return null;
        }

        $driver = (string) ($diskConfig['driver'] ?? '');
        if (!$registry->has($driver)) {
            return null;
        }

        $factory = $registry->get($driver);
        if (!$factory instanceof NativeSignedUrlProviderInterface) {
            return null;
        }

        return self::nativeUrlFor(
            $policy,
            $disk,
            $visibility,
            function (int $ttl) use ($factory, $rawPath, $diskConfig): ?string {
                try {
                    return $factory->temporaryUrl($rawPath, $ttl, $diskConfig);
                } catch (\Throwable) {
                    return null;
                }
            },
            $defaultTtl
        );
    }

    /**
     * @param array<string, mixed> $blob
     */
    private function maybeNativeUrl(array $blob, string $rawPath): ?string
    {
        /** @var array<string, mixed> $policy */
        $policy = (array) $this->getConfig('uploads.native_urls', []);
        if (($policy['disks'] ?? []) === []) {
            return null;
        }

        $disk = $this->resolveDisk($blob);
        $diskConfig = (array) $this->urls->diskConfig($disk);
        // A native URL holds the file's name. On a disk with a public address that name opens the
        // file for ever, whatever the URL's own expiry.
        $publicAddress = (string) ($diskConfig['cdn_base_url'] ?? $diskConfig['base_url'] ?? '');
        if (($blob['visibility'] ?? 'private') !== 'public' && $publicAddress !== '') {
            return null;
        }

        return self::nativeUrlViaRegistry(
            $this->storage->drivers(),
            $policy,
            $disk,
            $diskConfig,
            (string) ($blob['visibility'] ?? 'private'),
            $rawPath,
            (int) $this->getConfig('uploads.signed_urls.ttl', 3600)
        );
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        return config($this->getContext(), $key, $default);
    }

    private function compensateOwnerlessBlob(FileUploader $uploader, string $blobUuid, string $path): void
    {
        if ($path !== '' && !$uploader->getStorage()->delete($path)) {
            $this->logger->critical('upload.compensation.object_orphaned', [
                'blob_uuid' => $blobUuid,
                'path' => $path,
            ]);
        }

        if ($blobUuid !== '' && $this->blobs->forceDelete($blobUuid)) {
            return;
        }

        $updated = $blobUuid !== '' && $this->blobs->updateStatus($blobUuid, 'deleted');
        $row = $blobUuid !== ''
            ? $this->blobs->findByUuidWithDeleteFilter($blobUuid, includeDeleted: true)
            : null;
        $quarantined = $updated && $row !== null && ($row['status'] ?? null) === 'deleted';

        $this->logger->critical('upload.compensation.blob_quarantined', [
            'blob_uuid' => $blobUuid,
            'quarantined' => $quarantined,
        ]);
    }

    private function buildPathPrefix(?string $override): string
    {
        $base = (string) $this->getConfig('uploads.path_prefix', 'uploads');
        $base = trim($base, '/');

        if ($override === null || $override === '') {
            return $base;
        }

        $segment = preg_replace('/[^a-zA-Z0-9_\\/-]+/', '', $override) ?? '';
        $segment = trim($segment, '/');

        if ($segment === '') {
            return $base;
        }

        // With no base prefix the override is the whole path; a leading slash
        // would otherwise become an empty top-level "folder" in the bucket.
        return $base === '' ? $segment : $base . '/' . $segment;
    }

    private function detectMime(string $path): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    private function extensionFromMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'audio/mpeg' => 'mp3',
            'audio/mp4' => 'm4a',
            'audio/wav' => 'wav',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }

    private function formatFromMime(string $mime): ?string
    {
        $mime = strtolower(trim(explode(';', $mime, 2)[0]));

        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            default => null,
        };
    }
}
