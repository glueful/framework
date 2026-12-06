<?php

declare(strict_types=1);

namespace Glueful\Bindings;

use Glueful\Bindings\Contracts\BindingProvider;
use Glueful\Bindings\Contracts\ValidatesBindingTargets;
use Glueful\Bindings\Exceptions\AmbiguousBindingException;
use Glueful\Bootstrap\ApplicationContext;
use LogicException;
use Throwable;

/**
 * The binding providers registered under the {@see BindingProvider::CONTAINER_TAG} tag, indexed
 * by the one type each owns.
 *
 * With no provider registered, current() is always null and nothing is enforced: a single-owner
 * install, where every binding is refused.
 */
final class BindingRegistry
{
    /** @var array<string, BindingProvider> */
    private array $providers = [];

    /**
     * @param iterable<mixed> $providers
     * @throws LogicException when an entry is not a BindingProvider or two claim the same type
     */
    public function __construct(iterable $providers = [])
    {
        foreach ($providers as $provider) {
            if (!$provider instanceof BindingProvider) {
                throw new LogicException(sprintf(
                    'Services tagged "%s" must implement %s; got %s.',
                    BindingProvider::CONTAINER_TAG,
                    BindingProvider::class,
                    get_debug_type($provider)
                ));
            }
            $type = $provider->type();
            if (isset($this->providers[$type])) {
                throw new LogicException(sprintf(
                    'Binding type "%s" is claimed by both %s and %s; one provider per type.',
                    $type,
                    get_class($this->providers[$type]),
                    get_class($provider)
                ));
            }
            $this->providers[$type] = $provider;
        }
    }

    /**
     * The container's registry, or an empty one when the context has no container or the
     * container has no registry (so callers never need to special-case a bare context).
     */
    public static function fromContext(ApplicationContext $context): self
    {
        if ($context->hasContainer()) {
            $container = $context->getContainer();
            if ($container->has(self::class)) {
                $registry = $container->get(self::class);
                if ($registry instanceof self) {
                    return $registry;
                }
            }
        }

        return new self();
    }

    public function providerFor(string $type): ?BindingProvider
    {
        return $this->providers[$type] ?? null;
    }

    /** @return list<string> the registered binding types */
    public function types(): array
    {
        return array_keys($this->providers);
    }

    /** True only when a provider owns `$type` AND it is enforcing right now. */
    public function enforcing(ApplicationContext $context, string $type): bool
    {
        $provider = $this->providers[$type] ?? null;

        return $provider !== null && $provider->isEnforcing($context);
    }

    /**
     * Whether something may be bound to `$binding`: its type is being enforced (see
     * {@see self::enforcing()}) and, when the provider implements {@see ValidatesBindingTargets},
     * the provider accepts that id. Gates creating bound webhook subscriptions and API keys.
     */
    public function accepts(ApplicationContext $context, Binding $binding): bool
    {
        if (!$this->enforcing($context, $binding->type)) {
            return false;
        }
        $provider = $this->providers[$binding->type];

        return !$provider instanceof ValidatesBindingTargets || $provider->accepts($context, $binding);
    }

    /**
     * The binding the current execution runs inside.
     *
     * With `$type`, asks that type's provider only (null when none owns it). Without, returns the
     * single active binding across all providers: null when none is active.
     *
     * @throws AmbiguousBindingException untyped, when more than one provider reports a binding
     */
    public function current(ApplicationContext $context, ?string $type = null): ?Binding
    {
        if ($type !== null) {
            return ($this->providers[$type] ?? null)?->current($context);
        }

        $found = null;
        foreach ($this->providers as $provider) {
            $binding = $provider->current($context);
            if ($binding === null) {
                continue;
            }
            if ($found !== null) {
                throw new AmbiguousBindingException(sprintf(
                    'More than one binding is active (%s and %s); ask by type.',
                    $found->type,
                    $binding->type
                ));
            }
            $found = $binding;
        }

        return $found;
    }

    /**
     * Ask every provider to undo what enforce() wrote for this request. Every provider is asked
     * even when one throws; the first failure is rethrown afterwards.
     */
    public function release(ApplicationContext $context): void
    {
        $failure = null;
        foreach ($this->providers as $provider) {
            try {
                $provider->release($context);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }
}
