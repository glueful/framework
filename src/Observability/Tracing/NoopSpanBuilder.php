<?php

declare(strict_types=1);

namespace Glueful\Observability\Tracing;

class NoopSpanBuilder implements SpanBuilderInterface
{
    /**
     * @param array<string, mixed> $attrs Accepted for parity with real span builders; discarded (no-op).
     */
    public function __construct(array $attrs = []) // @phpstan-ignore constructor.unusedParameter (no-op discards)
    {
    }

    public function setAttribute(string $key, mixed $value): self
    {
        return $this;
    }

    public function setParent(?SpanInterface $parent): self
    {
        return $this;
    }

    public function startSpan(): SpanInterface
    {
        return new NoopSpan();
    }
}
