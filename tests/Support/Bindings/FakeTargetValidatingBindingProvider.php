<?php

declare(strict_types=1);

namespace Glueful\Tests\Support\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Contracts\BindingProvider;
use Glueful\Bindings\Contracts\ValidatesBindingTargets;
use Glueful\Bootstrap\ApplicationContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * A {@see FakeBindingProvider} that also validates targets: only the ids in `$acceptedIds` are
 * accepted (an existing, active owner, in a real provider).
 */
final class FakeTargetValidatingBindingProvider implements BindingProvider, ValidatesBindingTargets
{
    public readonly FakeBindingProvider $inner;

    /** @param list<string> $acceptedIds */
    public function __construct(public array $acceptedIds, string $type = 'tenant')
    {
        $this->inner = new FakeBindingProvider($type);
    }

    public function accepts(ApplicationContext $context, Binding $binding): bool
    {
        return in_array($binding->id, $this->acceptedIds, true);
    }

    public function type(): string
    {
        return $this->inner->type();
    }

    public function isEnforcing(ApplicationContext $context): bool
    {
        return $this->inner->isEnforcing($context);
    }

    public function enforce(ApplicationContext $context, Request $request, Binding $binding, UserIdentity $user): void
    {
        $this->inner->enforce($context, $request, $binding, $user);
    }

    public function release(ApplicationContext $context): void
    {
        $this->inner->release($context);
    }

    public function current(ApplicationContext $context): ?Binding
    {
        return $this->inner->current($context);
    }
}
