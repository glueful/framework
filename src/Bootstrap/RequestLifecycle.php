<?php

declare(strict_types=1);

namespace Glueful\Bootstrap;

/**
 * Manages request lifecycle for long-running servers.
 */
final class RequestLifecycle
{
    /** @var array<callable> */
    private array $onBegin = [];

    /** @var array<callable> */
    private array $onEnd = [];

    public function __construct(
        private readonly ApplicationContext $context,
    ) {
    }

    public function onBeginRequest(callable $callback): void
    {
        $this->onBegin[] = $callback;
    }

    public function onEndRequest(callable $callback): void
    {
        $this->onEnd[] = $callback;
    }

    /**
     * Run every begin-request callback. One that throws doesn't stop the rest; the first
     * failure is rethrown once they have all run.
     */
    public function beginRequest(): void
    {
        $this->runAll($this->onBegin);
    }

    /**
     * Run every end-request callback, then reset request state. One that throws doesn't stop
     * the rest or the reset; the first failure is rethrown afterwards.
     */
    public function endRequest(): void
    {
        try {
            $this->runAll($this->onEnd);
        } finally {
            $this->context->resetRequestState();
        }
    }

    /**
     * @param array<callable> $callbacks
     */
    private function runAll(array $callbacks): void
    {
        $failure = null;
        foreach ($callbacks as $callback) {
            try {
                $callback($this->context);
            } catch (\Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    public function getContext(): ApplicationContext
    {
        return $this->context;
    }
}
