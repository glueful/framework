<?php

declare(strict_types=1);

namespace Glueful\Logging;

use Glueful\Bootstrap\ApplicationContext;
use Psr\Log\LoggerInterface;

/**
 * The logger framework internals report through.
 *
 * Runtime code (cache nodes, the connection pool, session caching, the scheduler, ...) used to
 * write straight to error_log(), which bypasses the application's log channels, levels and
 * processors. This resolves the container's PSR-3 logger when the context has one bound, and
 * otherwise falls back to {@see ErrorLogLogger}, so nothing is lost where no logger exists
 * (early boot, code running without a context).
 *
 * Pass dynamic values in the context array, not in the message.
 */
final class FrameworkLogger
{
    public static function for(?ApplicationContext $context): LoggerInterface
    {
        if ($context !== null && $context->hasContainer()) {
            try {
                $container = $context->getContainer();
                if ($container->has(LoggerInterface::class)) {
                    $logger = $container->get(LoggerInterface::class);
                    if ($logger instanceof LoggerInterface) {
                        return $logger;
                    }
                }
            } catch (\Throwable) {
                // A logger that cannot be built must not turn a log call into a failure.
            }
        }

        return new ErrorLogLogger();
    }
}
