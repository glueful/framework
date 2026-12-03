<?php

declare(strict_types=1);

namespace Glueful\Tests\Support\Bindings;

use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\Contracts\BindingProvider;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Symfony\Component\HttpFoundation\Request;

/**
 * In-suite binding provider, so core tests never depend on a concrete extension (tenancy).
 *
 * enforce() records its arguments and pins the binding as current(); `refuse` / `conflict`
 * make it throw instead. release() counts calls and clears the pin.
 */
final class FakeBindingProvider implements BindingProvider
{
    public bool $enforcingNow = true;
    public bool $refuse = false;
    public bool $conflict = false;
    public ?Binding $pinned = null;
    public int $releases = 0;

    /** @var list<array{binding: Binding, user: UserIdentity, request: Request}> */
    public array $enforced = [];

    public function __construct(private readonly string $type = 'tenant')
    {
    }

    public function type(): string
    {
        return $this->type;
    }

    public function isEnforcing(ApplicationContext $context): bool
    {
        return $this->enforcingNow;
    }

    public function enforce(ApplicationContext $context, Request $request, Binding $binding, UserIdentity $user): void
    {
        if ($this->refuse) {
            throw new BindingRefusedException('refused by fake');
        }
        if ($this->conflict) {
            throw new BindingConflictException('Conflicting selectors');
        }
        $this->enforced[] = ['binding' => $binding, 'user' => $user, 'request' => $request];
        $this->pinned = $binding;
    }

    public function release(ApplicationContext $context): void
    {
        $this->releases++;
        $this->pinned = null;
    }

    public function current(ApplicationContext $context): ?Binding
    {
        return $this->pinned;
    }
}
