<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Container;

use Glueful\Container\Container;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\TracksResolvedServices;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

/**
 * isResolved() says whether a shared service already exists, without building it.
 */
final class TracksResolvedServicesTest extends TestCase
{
    public function testADefinedServiceIsNotResolvedUntilBuilt(): void
    {
        $built = 0;
        $c = new Container(['svc' => new FactoryDefinition('svc', static function () use (&$built): object {
            $built++;
            return new \stdClass();
        })]);

        self::assertInstanceOf(TracksResolvedServices::class, $c);
        self::assertFalse($c->isResolved('svc'));
        self::assertSame(0, $built, 'asking does not build');

        $c->get('svc');
        self::assertTrue($c->isResolved('svc'));
    }

    public function testUnknownAndNonSharedServicesAreNeverResolved(): void
    {
        $c = new Container([
            'fresh' => new FactoryDefinition('fresh', static fn() => new \stdClass(), shared: false),
        ]);
        $c->get('fresh');

        self::assertFalse($c->isResolved('fresh'));
        self::assertFalse($c->isResolved('missing'));
    }

    public function testARePinForgetsTheBuiltInstance(): void
    {
        $c = new Container(['svc' => new FactoryDefinition('svc', static fn() => new \stdClass())]);
        $c->get('svc');

        $c->load(['svc' => new FactoryDefinition('svc', static fn() => new \stdClass())]);

        self::assertFalse($c->isResolved('svc'));
    }

    public function testAChildReadsThroughToItsParent(): void
    {
        $parent = new Container(['svc' => new FactoryDefinition('svc', static fn() => new \stdClass())]);
        $child = $parent->with([]);
        self::assertFalse($child->isResolved('svc'));

        $parent->get('svc');
        self::assertTrue($child->isResolved('svc'));
    }

    public function testADelegateThatCannotTellCountsAsBuilt(): void
    {
        // So callers fall back to get(), what they did before this check existed.
        $delegate = new class implements ContainerInterface {
            public function has(string $id): bool
            {
                return $id === 'svc';
            }

            public function get(string $id): mixed
            {
                return new \stdClass();
            }
        };
        $c = new Container([], $delegate);

        self::assertTrue($c->isResolved('svc'));
        self::assertFalse($c->isResolved('other'));
    }
}
