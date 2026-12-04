<?php

declare(strict_types=1);

namespace Glueful\Lock;

use Symfony\Component\Lock\LockInterface as SymfonyLockInterface;

class Lock implements LockInterface
{
    /**
     * @param float|null $ttl Deprecated and unused (the TTL is applied to the underlying Symfony lock);
     *        kept for backward compatibility. Will be removed in the next major version.
     */
    public function __construct( // @phpstan-ignore constructor.unusedParameter ($ttl: BC only)
        private SymfonyLockInterface $lock,
        private string $key,
        ?float $ttl = null
    ) {
    }

    public function acquire(bool $blocking = false): bool
    {
        return $this->lock->acquire($blocking);
    }

    public function refresh(?float $ttl = null): void
    {
        $this->lock->refresh($ttl);
    }

    public function isAcquired(): bool
    {
        return $this->lock->isAcquired();
    }

    public function release(): void
    {
        $this->lock->release();
    }

    public function isExpired(): bool
    {
        return $this->lock->isExpired();
    }

    public function getRemainingLifetime(): ?float
    {
        return $this->lock->getRemainingLifetime();
    }

    public function getKey(): string
    {
        return $this->key;
    }
}
