<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Bindings;

use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\AmbiguousBindingException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Tests\Support\Bindings\FakeBindingProvider;
use Glueful\Tests\Support\Bindings\FakeTargetValidatingBindingProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class BindingRegistryTest extends TestCase
{
    private ApplicationContext $context;

    protected function setUp(): void
    {
        $this->context = ApplicationContext::forTesting(sys_get_temp_dir());
    }

    public function testTwoProvidersClaimingOneTypeFailAtConstruction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('"tenant"');

        new BindingRegistry([new FakeBindingProvider('tenant'), new FakeBindingProvider('tenant')]);
    }

    public function testANonProviderEntryFailsAtConstruction(): void
    {
        $this->expectException(LogicException::class);

        new BindingRegistry([new \stdClass()]);
    }

    public function testProvidersAreLookedUpByType(): void
    {
        $tenant = new FakeBindingProvider('tenant');
        $seller = new FakeBindingProvider('seller');
        $registry = new BindingRegistry([$tenant, $seller]);

        self::assertSame($tenant, $registry->providerFor('tenant'));
        self::assertSame($seller, $registry->providerFor('seller'));
        self::assertNull($registry->providerFor('org'));
        self::assertSame(['tenant', 'seller'], $registry->types());
    }

    public function testEnforcingNeedsAProviderThatIsEnforcingRightNow(): void
    {
        $tenant = new FakeBindingProvider('tenant');
        $registry = new BindingRegistry([$tenant]);

        self::assertTrue($registry->enforcing($this->context, 'tenant'));
        self::assertFalse($registry->enforcing($this->context, 'seller'), 'no provider owns the type');

        $tenant->enforcingNow = false;
        self::assertFalse($registry->enforcing($this->context, 'tenant'), 'registered but switched off');
    }

    public function testAcceptsNeedsAnEnforcedTypeAndAnIdItsProviderAccepts(): void
    {
        $tenant = new FakeTargetValidatingBindingProvider(['A']);
        $registry = new BindingRegistry([$tenant]);

        self::assertTrue($registry->accepts($this->context, new Binding('tenant', 'A')));
        self::assertFalse($registry->accepts($this->context, new Binding('tenant', 'B')), 'id not accepted');
        self::assertFalse($registry->accepts($this->context, new Binding('seller', 'A')), 'no provider owns it');

        $tenant->inner->enforcingNow = false;
        self::assertFalse($registry->accepts($this->context, new Binding('tenant', 'A')), 'not enforcing');
    }

    public function testAProviderThatDoesNotValidateTargetsAcceptsAnyId(): void
    {
        $registry = new BindingRegistry([new FakeBindingProvider('tenant')]);

        self::assertTrue($registry->accepts($this->context, new Binding('tenant', 'anything')));
    }

    public function testAnEmptyRegistryEnforcesNothingAndHasNoCurrentBinding(): void
    {
        $registry = new BindingRegistry();

        self::assertFalse($registry->enforcing($this->context, 'tenant'));
        self::assertNull($registry->current($this->context));
        self::assertNull($registry->current($this->context, 'tenant'));
        $registry->release($this->context); // no-op
    }

    public function testUntypedCurrentIsNullOrTheSingleActiveBinding(): void
    {
        $tenant = new FakeBindingProvider('tenant');
        $seller = new FakeBindingProvider('seller');
        $registry = new BindingRegistry([$tenant, $seller]);

        self::assertNull($registry->current($this->context));

        $tenant->pinned = new Binding('tenant', 'A');
        self::assertTrue($registry->current($this->context)?->equals(new Binding('tenant', 'A')) ?? false);
    }

    public function testUntypedCurrentThrowsWhenTwoBindingsAreActive(): void
    {
        $tenant = new FakeBindingProvider('tenant');
        $seller = new FakeBindingProvider('seller');
        $tenant->pinned = new Binding('tenant', 'A');
        $seller->pinned = new Binding('seller', 'S');
        $registry = new BindingRegistry([$tenant, $seller]);

        // Asking by type still works under two bindings.
        self::assertSame('S', $registry->current($this->context, 'seller')?->id);
        self::assertSame('A', $registry->current($this->context, 'tenant')?->id);

        $this->expectException(AmbiguousBindingException::class);
        $registry->current($this->context);
    }

    public function testReleaseAsksEveryProvider(): void
    {
        $tenant = new FakeBindingProvider('tenant');
        $seller = new FakeBindingProvider('seller');
        $tenant->pinned = new Binding('tenant', 'A');

        (new BindingRegistry([$tenant, $seller]))->release($this->context);

        self::assertSame(1, $tenant->releases);
        self::assertSame(1, $seller->releases);
        self::assertNull($tenant->pinned);
    }

    public function testFromContextUsesTheContainersRegistryOrAnEmptyOne(): void
    {
        self::assertSame([], BindingRegistry::fromContext($this->context)->types(), 'no container');

        $registry = new BindingRegistry([new FakeBindingProvider('tenant')]);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn(string $id): bool => $id === BindingRegistry::class);
        $container->method('get')->willReturn($registry);
        $this->context->setContainer($container);

        self::assertSame($registry, BindingRegistry::fromContext($this->context));
    }
}
