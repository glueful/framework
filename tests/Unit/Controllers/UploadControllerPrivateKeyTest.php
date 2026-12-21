<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Controllers;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Controllers\DTOs\BlobInfoData;
use Glueful\Controllers\ResourceController;
use Glueful\Controllers\UploadController;
use Glueful\Database\Connection;
use Glueful\Framework;
use Glueful\Repository\BlobRepository;
use Glueful\Routing\RouteManifest;
use Glueful\Services\ImageSecurityValidator;
use Glueful\Storage\PathGuard;
use Glueful\Storage\StorageDriverRegistry;
use Glueful\Storage\StorageManager;
use Glueful\Storage\Support\UrlGenerator;
use Glueful\Support\SignedUrl;
use Glueful\Tests\Unit\Storage\Fixtures\SigningMemoryDriverFactory;
use Glueful\Uploader\BlobVariantStore;
use Glueful\Uploader\BlobVersion;
use Glueful\Uploader\Contracts\BlobAccessContext;
use Glueful\Uploader\Contracts\BlobAccessPolicy;
use Glueful\Uploader\Contracts\BlobAction;
use Glueful\Uploader\Contracts\MediaProcessorInterface;
use Glueful\Uploader\FileUploader;
use Glueful\Uploader\MediaMetadata;
use Glueful\Uploader\Storage\StorageInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A bucket with a CDN in front serves every object to whoever knows its name, and knows nothing of
 * a blob being private. So no answer about a private blob may hold the name its file is stored
 * under, or what it takes to work one out.
 */
final class UploadControllerPrivateKeyTest extends TestCase
{
    private const KEY = 'albums/photos/1797120000_9f86d081884c7d65.png';
    private const SECRET_PART = '9f86d081884c7d65';
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private string $appPath;
    private ApplicationContext $context;

    /** @var array<string, array{mixed, string|false}> what forgetTheEnvironmentsSecrets() took away */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->boot([]);
    }

    /** @param array<string, mixed> $changes to the configuration */
    private function boot(array $changes): void
    {
        $this->shared = null;
        if (isset($this->appPath)) {
            $this->removeApp();
        }
        RouteManifest::reset();
        $this->appPath = sys_get_temp_dir() . '/glueful-private-key-' . uniqid('', true);
        mkdir($this->appPath . '/config', 0755, true);
        mkdir($this->appPath . '/disk/albums/photos', 0755, true);
        $db = $this->appPath . '/app.sqlite';
        putenv('DB_DATABASE=' . $db);
        putenv('DB_SQLITE_DATABASE=' . $db);
        $_ENV['DB_DATABASE'] = $db;
        $_ENV['DB_SQLITE_DATABASE'] = $db;

        $config = [
            'app' => ['name' => 'T', 'version_full' => '1.0.0', 'env' => 'testing', 'debug' => true,
                'key' => '0123456789abcdef0123456789abcdef'],
            'database' => ['engine' => 'sqlite', 'sqlite' => ['primary' => $db], 'pooling' => ['enabled' => false]],
            'cache' => ['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
            'security' => ['csrf' => ['enabled' => false]],
            'session' => ['jwt_key' => 'test'],
            'storage' => ['default' => 'uploads', 'disks' => [
                'uploads' => ['driver' => 'local', 'root' => $this->appPath . '/disk', 'visibility' => 'private',
                    'base_url' => 'https://cdn.example'],
                'bucket' => ['driver' => 'signing-memory', 'cdn_base_url' => 'https://cdn.example'],
                'closed' => ['driver' => 'signing-memory'],
            ]],
            'uploads' => ['enabled' => true, 'disk' => 'uploads', 'path_prefix' => '', 'access' => 'upload_only',
                'allowed_types' => ['image/*'], 'max_size' => 10485760,
                'thumbnails' => ['enabled' => true, 'width' => 120, 'height' => 90],
                'native_urls' => ['max_private_ttl' => 900, 'disks' => [
                    'bucket' => ['enabled' => true, 'public' => true, 'private' => true],
                    'closed' => ['enabled' => true, 'public' => true, 'private' => true],
                ]]],
        ];
        $config = array_replace_recursive($config, $changes);
        foreach ($config as $name => $values) {
            file_put_contents(
                $this->appPath . "/config/{$name}.php",
                '<?php return ' . var_export($values, true) . ";\n",
            );
        }

        $shared = new \ReflectionProperty(\Glueful\Repository\BaseRepository::class, 'sharedConnection');
        $shared->setValue(null, null);

        $this->context = Framework::create($this->appPath)->boot(allowReboot: true)->getContext();
        Connection::fromContext($this->context)->getSchemaBuilder()->createTable('blobs', function ($table): void {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('uuid', 12);
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('mime_type', 127);
            $table->bigInteger('size');
            $table->string('url', 2048);
            $table->string('storage_type', 20)->default('local');
            $table->string('visibility', 10)->default('private');
            $table->string('status', 20)->default('active');
            $table->string('created_by', 12)->nullable();
            $table->timestamp('created_at')->default('CURRENT_TIMESTAMP');
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });

        $this->signInAs('usr123456789');
    }

    protected function tearDown(): void
    {
        putenv('DB_DATABASE=:memory:');
        putenv('DB_SQLITE_DATABASE');
        $_ENV['DB_DATABASE'] = ':memory:';
        unset($_ENV['DB_SQLITE_DATABASE']);
        foreach ($this->environment as $name => [$inEnv, $inProcess]) {
            if ($inEnv !== null) {
                $_ENV[$name] = $inEnv;
            }
            putenv($inProcess === false ? $name : "{$name}={$inProcess}");
        }
        $this->removeApp();
        parent::tearDown();
    }

    private function removeApp(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->appPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->appPath);
    }

    /** @return array<string, array{string}> */
    public static function disks(): array
    {
        return ['a local disk' => ['uploads'], 'a bucket' => ['bucket']];
    }

    /** @dataProvider disks */
    public function testADownloadIsNamedAfterTheBlobAndNotItsFile(string $disk): void
    {
        $uuid = $this->blob('private', $disk);

        foreach (['', 'bytes=0-9', 'bytes=5000-'] as $range) {
            $response = $this->download($uuid, $range);
            self::assertLessThan(500, $response->getStatusCode());
            self::assertStringNotContainsString(self::SECRET_PART, (string) $response->headers);
            if ($range === '') {
                self::assertSame(200, $response->getStatusCode());
                self::assertSame('inline; filename=' . $uuid . '.png', $response->headers->get('Content-Disposition'));
                $etag = (string) $response->headers->get('ETag');
            }
        }
        self::assertSame(304, $this->download($uuid, '', $etag ?? '')->getStatusCode());
    }

    /** @dataProvider disks */
    public function testAnETagIsNoHashOfTheFilesName(string $disk): void
    {
        $etag = trim((string) $this->download($this->blob('private', $disk))->headers->get('ETag'), '"');

        $size = strlen((string) base64_decode(self::PNG));
        $full = $this->appPath . '/disk/' . self::KEY;
        self::assertNotSame(md5(self::KEY . $size), $etag);
        self::assertNotSame(md5($full . (is_file($full) ? filemtime($full) : '')), $etag);
    }

    public function testADownloadOfAFileWithAStrangeNameWorks(): void
    {
        $key = 'albums/photos/50% été.p g';
        $uuid = $this->blob('private', 'uploads', $key);

        $response = $this->download($uuid);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('inline; filename=' . $uuid, $response->headers->get('Content-Disposition'));
    }

    public function testAPrivateUploadIsAnsweredWithASignedLinkAndNoFileName(): void
    {
        $data = $this->upload('private');
        $uuid = $data['blob_uuid'];
        $stored = $this->row($uuid)['url'];

        self::assertSame($uuid . '.png', $data['filename']);
        self::assertNull($data['path']);
        self::assertStringStartsWith('https://api.example' . api_prefix($this->context) . '/blobs/' . $uuid, $data['url']);
        self::assertTrue(SignedUrl::make($this->context)->validate($data['url']));
        self::assertStringNotContainsString(pathinfo($stored, PATHINFO_FILENAME), json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('cdn.example', json_encode($data, JSON_THROW_ON_ERROR));

        $this->signInAs(null);
        self::assertSame(200, $this->makeController()->show(Request::create($data['url']), $uuid)->getStatusCode());
    }

    public function testAPrivateUploadMakesNoThumbnailFileAndLinksToAResizedCopy(): void
    {
        $media = new PrivateKeyMediaProcessor();

        $data = $this->upload('private', $media);

        self::assertSame(0, $media->thumbnails, 'a thumbnail file has no row, so nothing would keep it private');
        self::assertStringContainsString('width=120', (string) $data['thumb_url']);
        self::assertStringContainsString('height=90', (string) $data['thumb_url']);
        self::assertStringContainsString('fit=cover', (string) $data['thumb_url']);
        $this->signInAs(null);
        $copy = $this->makeController($media)->show(Request::create($data['thumb_url']), $data['blob_uuid']);
        self::assertSame(200, $copy->getStatusCode());
        self::assertSame('VARIANT', $copy->getContent());
        $this->signInAs('usr123456789');
        self::assertNull($this->upload('private')['thumb_url'], 'no media processor, no thumbnail');
    }

    public function testAnUploaderWhoMayNotSignGetsAnUnsignedLink(): void
    {
        $policy = new class implements BlobAccessPolicy {
            public function authorizeAccess(array $blob, BlobAccessContext $context): bool
            {
                return $context->action !== BlobAction::SIGN;
            }
        };

        $data = $this->upload('private', null, $policy);

        self::assertSame(
            'https://api.example' . api_prefix($this->context) . '/blobs/' . $data['blob_uuid'],
            $data['url'],
        );
    }

    /**
     * @dataProvider configurationsThatCannotSign
     * @param array<string, mixed> $config
     */
    public function testWithoutSigningTheLinkIsThePlainRoute(array $config): void
    {
        $this->forgetTheEnvironmentsSecrets();
        $this->boot($config);

        $data = $this->upload('private');

        self::assertSame(
            'https://api.example' . api_prefix($this->context) . '/blobs/' . $data['blob_uuid'],
            $data['url'],
        );
        self::assertNull($data['path']);
    }

    public function testALinkSignedWithAnEmptySecretOpensNothing(): void
    {
        $this->forgetTheEnvironmentsSecrets();
        $this->boot(['app' => ['key' => '']]);
        $uuid = $this->blob('private', 'uploads');
        $this->signInAs(null);
        $path = '/v1/blobs/' . $uuid;
        $expires = time() + 600;
        $link = "https://api.example{$path}?expires={$expires}&signature="
            . hash_hmac('sha256', "{$path}?expires={$expires}", '');

        $response = $this->makeController()->show(Request::create($link), $uuid);

        self::assertContains($response->getStatusCode(), [401, 403, 404]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function configurationsThatCannotSign(): array
    {
        return [
            'signed URLs off' => [['uploads' => ['signed_urls' => ['enabled' => false]]]],
            'no secret' => [['app' => ['key' => '']]],
        ];
    }

    public function testASignedUrlAnswerHasNoNativeUrlForAPrivateBlobWithAPublicAddress(): void
    {
        $answers = [];
        foreach (['bucket', 'closed'] as $disk) {
            $uuid = $this->blob('private', $disk);
            $request = Request::create("https://api.example/v1/blobs/{$uuid}/signed-url", 'POST');
            $answer = $this->makeController()->signedUrl($request, $uuid);
            self::assertInstanceOf(\Glueful\Controllers\DTOs\SignedUrlData::class, $answer);
            $answers[$disk] = (array) json_decode((string) json_encode($answer), true);
        }

        self::assertArrayNotHasKey('native_url', $answers['bucket']);
        self::assertStringNotContainsString(self::SECRET_PART, json_encode($answers['bucket'], JSON_THROW_ON_ERROR));
        self::assertArrayHasKey('native_url', $answers['closed']);
    }

    public function testAFailedUploadDoesNotSayWhereTheFileWasToGo(): void
    {
        chmod($this->appPath . '/disk/albums/photos', 0500);
        try {
            $response = $this->makeController()->upload($this->uploadRequest('private'));
        } finally {
            chmod($this->appPath . '/disk/albums/photos', 0755);
        }

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('Upload failed', (string) $response->getContent());
        self::assertStringNotContainsString('photos', (string) $response->getContent());
    }

    public function testTheGenericResourceRouteLeavesOutThePrivateNames(): void
    {
        $private = $this->blob('private', 'bucket');
        $public = $this->blob('public', 'bucket', 'albums/photos/public.png');
        $controller = new class ($this->context) extends ResourceController {
            protected function can(string $permission, string $resource = 'system', array $context = []): bool
            {
                return true;
            }

            protected function getCurrentUserUuid(): ?string
            {
                return 'usr123456789';
            }

            protected function applyOwnershipValidation(string $table, string $uuid, array $record): void
            {
            }
        };
        $request = static fn(string $uuid = ''): Request
            => new Request([], [], ['table' => 'blobs', 'uuid' => $uuid]);

        $list = json_decode((string) $controller->index($request())->getContent(), true);
        $urls = array_column($list['data'], 'url', 'uuid');
        self::assertSame([$public => 'albums/photos/public.png'], $urls);
        self::assertCount(2, $list['data']);

        $one = json_decode((string) $controller->show($request($private))->getContent(), true);
        self::assertSame($private, $one['data']['uuid']);
        self::assertArrayNotHasKey('url', $one['data']);
    }

    public function testWithoutASecretNoCopyOfAPrivateImageIsStored(): void
    {
        $store = new BlobVariantStore($this->storage(), 'closed');
        $blob = ['uuid' => 'blob00000001', 'storage_type' => 'closed', 'updated_at' => '2026-11-01 10:00:00',
            'size' => 1000, 'visibility' => 'private'];

        self::assertFalse($store->put($blob, ['width' => 40], 'image/webp', 'X'));
        self::assertTrue($store->put(['visibility' => 'public'] + $blob, ['width' => 40], 'image/webp', 'X'));
    }

    public function testAPublicUploadIsAnsweredAsBefore(): void
    {
        $media = new PrivateKeyMediaProcessor();

        $data = $this->upload('public', $media);
        $stored = $this->row($data['blob_uuid'])['url'];

        self::assertSame('https://cdn.example/' . $stored, $data['url']);
        self::assertSame($stored, $data['path']);
        self::assertSame(basename($stored), $data['filename']);
        self::assertSame('https://cdn.example/thumb.png', $data['thumb_url']);
        self::assertSame(1, $media->thumbnails);
    }

    public function testInfoHoldsTheStorageAddressOfPublicBlobsOnly(): void
    {
        $private = $this->info($this->blob('private', 'bucket'));
        self::assertStringNotContainsString(self::SECRET_PART, json_encode($private, JSON_THROW_ON_ERROR));
        self::assertSame(
            'https://api.example' . api_prefix($this->context) . '/blobs/' . $private['uuid'],
            $private['url'],
            'reading the details is no permission to hand out a signed link',
        );
        self::assertArrayNotHasKey('native_url', $private, 'it holds the name, which the CDN serves for ever');

        $public = $this->info($this->blob('public', 'bucket'));
        self::assertSame('https://cdn.example/' . self::KEY, $public['url']);
        self::assertArrayHasKey('native_url', $public);

        // Without a public address the name opens nothing, and the disk's own opt-in holds.
        self::assertArrayHasKey('native_url', $this->info($this->blob('private', 'closed')));
    }

    public function testTheNameOfAStoredCopyCannotBeWorkedOutFromALink(): void
    {
        $names = [];
        foreach (['one' => 'secret-one', 'two' => 'secret-two', 'again' => 'secret-one'] as $which => $secret) {
            $storage = $this->storage();
            $blob = ['uuid' => 'blob00000001', 'storage_type' => 'closed', 'updated_at' => '2026-11-01 10:00:00',
                'size' => 1000, 'mime_type' => 'image/png'];
            $settings = ['width' => 40, 'height' => 40, 'format' => 'webp'];
            $store = new BlobVariantStore($storage, 'closed', secret: $secret);
            self::assertTrue($store->put($blob, $settings, 'image/webp', 'X'));
            self::assertSame('X', $store->get($blob, $settings, 'image/webp'));

            foreach ($storage->disk('closed')->listContents('_variants', true) as $item) {
                if ($item->isFile()) {
                    $names[$which] = $item->path();
                }
            }
            $guess = '_variants/blob00000001/' . BlobVersion::of($blob) . '/'
                . substr(sha1((string) json_encode(BlobVariantStore::normalize($settings))), 0, 16) . '.webp';
            self::assertNotSame($guess, $names[$which]);
        }
        self::assertSame($names['one'], $names['again']);
        self::assertNotSame($names['one'], $names['two']);
        self::assertMatchesRegularExpression('~/[a-f0-9]{32}\.webp$~', $names['one']);
    }

    public function testTheApplicationsKeyNamesTheStoredCopies(): void
    {
        $secret = new \ReflectionProperty(BlobVariantStore::class, 'secret');

        self::assertSame(
            '0123456789abcdef0123456789abcdef',
            $secret->getValue(BlobVariantStore::fromContext($this->context)),
        );
    }

    /** The signer falls back to them when the configuration has no secret. */
    private function forgetTheEnvironmentsSecrets(): void
    {
        foreach (['SIGNED_URL_SECRET', 'APP_KEY'] as $name) {
            $this->environment[$name] = [$_ENV[$name] ?? null, getenv($name)];
            unset($_ENV[$name]);
            putenv($name);
        }
    }

    private function signInAs(?string $uuid): void
    {
        $request = new Request();
        if ($uuid !== null) {
            $request->attributes->set('user', ['uuid' => $uuid]);
        }
        /** @var \Glueful\Container\Container $container */
        $container = $this->context->getContainer();
        $container->load(['request' => new ValueDefinition('request', $request)]);
    }

    private function storage(): StorageManager
    {
        $registry = StorageDriverRegistry::withBuiltIns();
        $registry->register('signing-memory', new SigningMemoryDriverFactory());

        return new StorageManager((array) config($this->context, 'storage'), new PathGuard(), $registry);
    }

    private ?StorageManager $shared = null;

    private function makeController(
        ?MediaProcessorInterface $media = null,
        ?BlobAccessPolicy $policy = null,
    ): UploadController {
        $this->shared ??= $this->storage();

        return new UploadController(
            $this->context,
            new FileUploader(storageDriver: 'uploads', context: $this->context, media: $media),
            new BlobRepository(null, $this->context),
            $this->shared,
            new UrlGenerator((array) config($this->context, 'storage'), new PathGuard()),
            $media,
            $this->context->getContainer()->get(ImageSecurityValidator::class),
            null,
            $policy,
        );
    }

    private function blob(string $visibility, string $disk, string $key = self::KEY): string
    {
        static $n = 0;
        $uuid = sprintf('blob%08d', ++$n);
        $this->shared ??= $this->storage();
        $this->shared->disk($disk)->write($key, (string) base64_decode(self::PNG));
        Connection::fromContext($this->context)->table('blobs')->insert([
            'uuid' => $uuid, 'name' => 'x.png', 'mime_type' => 'image/png',
            'size' => strlen((string) base64_decode(self::PNG)), 'url' => $key, 'storage_type' => $disk,
            'visibility' => $visibility, 'status' => 'active', 'created_by' => 'usr123456789',
        ]);

        return $uuid;
    }

    /** @return array<string, mixed> */
    private function row(string $uuid): array
    {
        return (array) Connection::fromContext($this->context)->table('blobs')->where('uuid', '=', $uuid)->first();
    }

    private function download(string $uuid, string $range = '', string $etag = ''): SymfonyResponse
    {
        $request = Request::create('https://api.example/v1/blobs/' . $uuid);
        if ($range !== '') {
            $request->headers->set('Range', $range);
        }
        if ($etag !== '') {
            $request->headers->set('If-None-Match', $etag);
        }

        return $this->makeController()->show($request, $uuid);
    }

    /** @return array<string, mixed> */
    private function info(string $uuid): array
    {
        $info = $this->makeController()->info(Request::create("https://api.example/v1/blobs/{$uuid}/info"), $uuid);
        self::assertInstanceOf(BlobInfoData::class, $info);

        return $info->toArray();
    }

    /** @return array<string, mixed> */
    private function upload(
        string $visibility,
        ?MediaProcessorInterface $media = null,
        ?BlobAccessPolicy $policy = null,
    ): array {
        $response = $this->makeController($media, $policy)->upload($this->uploadRequest($visibility));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['data'];
    }

    private function uploadRequest(string $visibility): Request
    {
        $file = $this->appPath . '/in-' . uniqid('', true) . '.png';
        file_put_contents($file, base64_decode(self::PNG));

        return Request::create(
            'https://api.example/v1/blobs',
            'POST',
            ['visibility' => $visibility, 'path_prefix' => 'albums/photos'],
            files: ['file' => new UploadedFile($file, 'in.png', 'image/png', null, true)],
        );
    }
}

final class PrivateKeyMediaProcessor implements MediaProcessorInterface
{
    public int $thumbnails = 0;

    public function extractMetadata(string $filepath, string $mimeType): MediaMetadata
    {
        return new MediaMetadata('image', 1, 1);
    }

    /** @param array<string, mixed> $options */
    public function generateThumbnail(
        StorageInterface $storage,
        string $sourcePath,
        string $storagePath,
        string $originalFilename,
        array $options = []
    ): ?string {
        $this->thumbnails++;

        return $storage->getUrl('thumb.png');
    }

    public function supportsThumbnail(string $mimeType): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{data: string, mime: string}
     */
    public function renderVariant(string $sourcePath, array $options): array
    {
        return ['data' => 'VARIANT', 'mime' => 'image/png'];
    }
}
