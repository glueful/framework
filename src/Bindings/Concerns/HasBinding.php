<?php

declare(strict_types=1);

namespace Glueful\Bindings\Concerns;

use Glueful\Bindings\Binding;
use InvalidArgumentException;
use LogicException;

/**
 * For ORM models with nullable `binding_type` / `binding_id` columns (API keys, webhook
 * subscriptions): reads the binding, and makes it immutable once the row exists.
 *
 * A binding is set when the row is created and never changes: a change of owner is a new row.
 * performUpdate() refuses any update that would change either column, whichever path calls save()
 * (events on or off). Writes through the raw query builder bypass the model and are not covered.
 */
trait HasBinding
{
    /**
     * Whether the row carries any binding column at all. A row whose columns are half-set is
     * "bound" here but has no valid {@see getBinding()}, so callers fail closed.
     */
    public function isBound(): bool
    {
        return $this->getAttribute('binding_type') !== null || $this->getAttribute('binding_id') !== null;
    }

    /**
     * The binding, or null for an unbound row (and for a half-set or invalid pair, which
     * {@see isBound()} still reports).
     */
    public function getBinding(): ?Binding
    {
        try {
            return Binding::fromColumns($this->getAttribute('binding_type'), $this->getAttribute('binding_id'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Whether this row matches `$binding`: an unbound row matches only null, a bound row only an
     * equal binding. A half-set or invalid pair matches nothing.
     */
    public function hasBinding(?Binding $binding): bool
    {
        if (!$this->isBound()) {
            return $binding === null;
        }
        $own = $this->getBinding();

        return $own !== null && $binding !== null && $own->equals($binding);
    }

    /** @throws LogicException when the update would change the binding of an existing row */
    protected function performUpdate(): bool
    {
        if ($this->isDirty(['binding_type', 'binding_id'])) {
            throw new LogicException(sprintf(
                'The binding of %s %s is immutable; create a new one instead.',
                static::class,
                (string) ($this->getAttribute('uuid') ?? '')
            ));
        }

        return parent::performUpdate();
    }
}
