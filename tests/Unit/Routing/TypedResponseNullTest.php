<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Contracts\ResponseData;
use Glueful\Http\Exceptions\Handler;
use Glueful\Http\Responses\CollectionResponse;
use Glueful\Http\Responses\PaginatedResponse;
use Glueful\Routing\Router;
use Glueful\Routing\RouteCache;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class TypedNullPostData implements ResponseData
{
    public function __construct(public readonly int $id = 1)
    {
    }
}

final class TypedNullController
{
    public function missing(): ?TypedNullPostData
    {
        return null;
    }

    public function found(): ?TypedNullPostData
    {
        return new TypedNullPostData(7);
    }

    public function nothing(): void
    {
    }

    public function untyped(): mixed
    {
        return null;
    }
}

/**
 * A handler that declares a typed response (a ResponseData DTO, CollectionResponse or
 * PaginatedResponse) and returns null has broken its contract: that is a 500, not an empty 200.
 * Handlers that declare no typed response keep their behaviour.
 */
final class TypedResponseNullTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir() . '/typed_null_test_' . uniqid());
        (new RouteCache($context))->clear();

        $container = new class implements ContainerInterface {
            /** @var array<string, mixed> */
            public array $services = [];

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }

            public function get(string $id): mixed
            {
                if ($this->has($id)) {
                    return $this->services[$id];
                }
                throw new class ("Service '{$id}' not found") extends \RuntimeException implements
                    \Psr\Container\NotFoundExceptionInterface {
                };
            }
        };
        $container->services[ApplicationContext::class] = $context;
        $container->services[TypedNullController::class] = new TypedNullController();
        $this->router = new Router($container);
    }

    private function get(string $path): Response
    {
        try {
            return $this->router->dispatch(Request::create($path, 'GET'));
        } catch (\Throwable $e) {
            return (new Handler(debug: false))->render($e);
        }
    }

    public function testANullFromATypedResponseHandlerIsA500(): void
    {
        $this->router->get('/missing', [TypedNullController::class, 'missing']);

        $response = $this->get('/missing');
        $body = json_decode((string) $response->getContent(), true);

        self::assertSame(500, $response->getStatusCode());
        self::assertFalse($body['success']);
        self::assertSame('INTERNAL_SERVER_ERROR', $body['error']['error_code']);
    }

    public function testTheSameHoldsForClosuresAndCollectionTypes(): void
    {
        $this->router->get('/closure', static fn(): ?TypedNullPostData => null);
        $this->router->get('/collection', static fn(): ?CollectionResponse => null);
        $this->router->get('/page', static fn(): ?PaginatedResponse => null);

        foreach (['/closure', '/collection', '/page'] as $path) {
            self::assertSame(500, $this->get($path)->getStatusCode(), $path);
        }
    }

    public function testTheErrorNamesTheHandler(): void
    {
        $this->router->get('/missing', [TypedNullController::class, 'missing']);

        try {
            $this->router->dispatch(Request::create('/missing', 'GET'));
            self::fail('expected the null to be refused');
        } catch (\LogicException $e) {
            self::assertStringContainsString(TypedNullController::class . '::missing', $e->getMessage());
            self::assertStringContainsString(TypedNullPostData::class, $e->getMessage());
        }
    }

    public function testAReturnedDtoIsUnaffected(): void
    {
        $this->router->get('/found', [TypedNullController::class, 'found']);

        $response = $this->get('/found');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id' => 7], json_decode((string) $response->getContent(), true)['data']);
    }

    public function testHandlersWithoutATypedResponseKeepTheirBehaviour(): void
    {
        $this->router->get('/void', [TypedNullController::class, 'nothing']);
        $this->router->get('/untyped', [TypedNullController::class, 'untyped']);
        $this->router->get('/closure', static fn() => null);

        foreach (['/void', '/untyped', '/closure'] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame('', $response->getContent(), $path);
        }
    }
}
