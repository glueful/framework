<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Routing\RouteCache;
use Glueful\Routing\Router;
use Glueful\Support\FieldSelection\FieldSelector;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * A controller that type-hints FieldSelector on a route without the field_selection
 * middleware got a selector with hardcoded limits (depth 6, 200 fields, 1000 items),
 * ignoring api.field_selection. An app that lowered the limits was not protected there.
 */
final class FieldSelectorFallbackConfigTest extends TestCase
{
    public function testTheFallbackSelectorUsesTheConfiguredLimits(): void
    {
        $context = new ApplicationContext(sys_get_temp_dir() . '/router_fs_test_' . uniqid());
        (new RouteCache($context))->clear();
        $context->overrideConfig('api.field_selection', [
            'strict' => true,
            'maxDepth' => 3,
            'maxFields' => 20,
            'maxItems' => 50,
        ]);

        $container = new class ($context) implements ContainerInterface {
            public function __construct(private readonly ApplicationContext $context)
            {
            }

            public function has(string $id): bool
            {
                return $id === ApplicationContext::class;
            }

            public function get(string $id): mixed
            {
                if ($id === ApplicationContext::class) {
                    return $this->context;
                }
                throw new class ("Service '{$id}' not found") extends \RuntimeException implements
                    NotFoundExceptionInterface {
                };
            }
        };

        $router = new Router($container);
        $router->get('/things', static fn(FieldSelector $selector): array => [
            'strict' => $selector->strict,
            'maxDepth' => $selector->maxDepth,
            'maxFields' => $selector->maxFields,
            'maxItems' => $selector->maxItems,
        ]);

        $response = $router->dispatch(Request::create('/things', 'GET'));
        $payload = json_decode((string) $response->getContent(), true);

        self::assertSame(
            ['strict' => true, 'maxDepth' => 3, 'maxFields' => 20, 'maxItems' => 50],
            $payload['data'] ?? $payload
        );
    }
}
