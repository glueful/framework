<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Http;

use Glueful\Framework;
use Glueful\Http\Exceptions\Handler;
use Glueful\Http\Exceptions\HttpException;
use Glueful\Http\RequestId;
use Glueful\Http\Response;
use Glueful\Routing\RouteManifest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * The error envelope's `error` block is the same wherever an error is made:
 *
 * - `error_code` is derived from the status. `Response::error()` (and so the router's 404 and 405)
 *   had none, and 413 and 415 fell through to the bare status ("413") with "An error occurred".
 * - `timestamp` is UTC (`+00:00`); it followed the server's timezone.
 * - every response carries `X-Request-Id`, the same value as an error body's `request_id`.
 */
final class ErrorEnvelopeContractTest extends TestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York'); // a server not on UTC
        RequestId::reset();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        RequestId::reset();
    }

    /** @return array<string, mixed> */
    private static function body(\Symfony\Component\HttpFoundation\Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true);
    }

    /** @return iterable<string, array{int, string}> */
    public static function codes(): iterable
    {
        yield '400' => [400, 'BAD_REQUEST'];
        yield '404' => [404, 'NOT_FOUND'];
        yield '405' => [405, 'METHOD_NOT_ALLOWED'];
        yield '413' => [413, 'PAYLOAD_TOO_LARGE'];
        yield '415' => [415, 'UNSUPPORTED_MEDIA_TYPE'];
        yield '429' => [429, 'TOO_MANY_REQUESTS'];
    }

    /** @dataProvider codes */
    public function testResponseErrorCarriesTheDerivedErrorCode(int $status, string $code): void
    {
        $error = self::body(Response::error('Nope', $status))['error'];

        self::assertSame($status, $error['code']);
        self::assertSame($code, $error['error_code']);
    }

    public function testResponseErrorKeepsItsDetailsAndOrder(): void
    {
        $error = self::body(Response::error('Method Not Allowed', 405, ['allowed_methods' => ['GET']]))['error'];

        self::assertSame(['code', 'error_code', 'timestamp', 'request_id', 'details'], array_keys($error));
        self::assertSame(['allowed_methods' => ['GET']], $error['details']);
    }

    public function testErrorTimestampsAreUtc(): void
    {
        $fromResponse = self::body(Response::error('Nope', 404))['error']['timestamp'];
        $fromHandler = self::body((new Handler(debug: false))->render(new \RuntimeException('x')))['error']['timestamp'];

        foreach ([$fromResponse, $fromHandler] as $timestamp) {
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+00:00$/', $timestamp);
            self::assertEqualsWithDelta(time(), strtotime($timestamp), 5);
        }
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function payloadStatuses(): iterable
    {
        yield '413' => [413, 'Payload Too Large', 'PAYLOAD_TOO_LARGE'];
        yield '415' => [415, 'Unsupported Media Type', 'UNSUPPORTED_MEDIA_TYPE'];
    }

    /** @dataProvider payloadStatuses */
    public function testTheHandlerNames413And415(int $status, string $message, string $code): void
    {
        $handler = new Handler(debug: false);

        foreach ([new HttpException($status, ''), new \RuntimeException('internal detail', $status)] as $e) {
            $response = $handler->render($e);
            $body = self::body($response);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($message, $body['message']);
            self::assertSame($code, $body['error']['error_code']);
        }
    }

    public function testEveryResponseThroughTheAppCarriesTheRequestIdOfItsErrorBody(): void
    {
        RouteManifest::reset();
        $path = sys_get_temp_dir() . '/glueful-request-id-' . uniqid('', true);
        mkdir($path . '/config', 0755, true);
        file_put_contents($path . '/config/app.php', "<?php return ['name' => 'T', 'env' => 'testing', 'debug' => false, 'key' => str_repeat('k', 32)];");
        file_put_contents($path . '/config/database.php', "<?php return ['engine' => 'sqlite', 'sqlite' => ['primary' => ':memory:'], 'pooling' => ['enabled' => false]];");
        file_put_contents($path . '/config/cache.php', "<?php return ['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]];");
        try {
            $app = Framework::create($path)->boot(allowReboot: true);

            $notFound = $app->handle(Request::create('/definitely-not-a-route'));
            $body = self::body($notFound);
            self::assertSame(404, $notFound->getStatusCode());
            self::assertSame('NOT_FOUND', $body['error']['error_code']);
            self::assertNotEmpty($notFound->headers->get('X-Request-Id'));
            self::assertSame($body['error']['request_id'], $notFound->headers->get('X-Request-Id'));

            $notAllowed = $app->handle(Request::create('/healthz', 'DELETE'));
            $body = self::body($notAllowed);
            self::assertSame(405, $notAllowed->getStatusCode());
            self::assertSame('METHOD_NOT_ALLOWED', $body['error']['error_code']);
            self::assertContains('GET', $body['error']['details']['allowed_methods']);
            self::assertStringContainsString('GET', (string) $notAllowed->headers->get('Allow'));
            self::assertSame($body['error']['request_id'], $notAllowed->headers->get('X-Request-Id'));

            $ok = $app->handle(Request::create('/healthz'));
            self::assertSame(200, $ok->getStatusCode());
            self::assertNotEmpty($ok->headers->get('X-Request-Id'), 'a success carries one too');

            $ids = [
                $notFound->headers->get('X-Request-Id'),
                $notAllowed->headers->get('X-Request-Id'),
                $ok->headers->get('X-Request-Id'),
            ];
            self::assertSame($ids, array_unique($ids), 'each request has its own id');
        } finally {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }

    public function testAClientSuppliedRequestIdIsNotEchoed(): void
    {
        RouteManifest::reset();
        $path = sys_get_temp_dir() . '/glueful-request-id-' . uniqid('', true);
        mkdir($path . '/config', 0755, true);
        file_put_contents($path . '/config/app.php', "<?php return ['name' => 'T', 'env' => 'testing', 'debug' => false, 'key' => str_repeat('k', 32)];");
        file_put_contents($path . '/config/database.php', "<?php return ['engine' => 'sqlite', 'sqlite' => ['primary' => ':memory:'], 'pooling' => ['enabled' => false]];");
        file_put_contents($path . '/config/cache.php', "<?php return ['enabled' => true, 'default' => 'array', 'stores' => ['array' => ['driver' => 'array']]];");
        try {
            $app = Framework::create($path)->boot(allowReboot: true);
            $request = Request::create('/definitely-not-a-route');
            $request->headers->set('X-Request-Id', 'client<script>');

            $response = $app->handle($request);

            self::assertNotSame('client<script>', $response->headers->get('X-Request-Id'));
            self::assertSame(self::body($response)['error']['request_id'], $response->headers->get('X-Request-Id'));
        } finally {
            exec('rm -rf ' . escapeshellarg($path));
        }
    }
}
