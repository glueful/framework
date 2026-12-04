<?php

declare(strict_types=1);

namespace Glueful\Logging;

use Psr\Log\AbstractLogger;

/**
 * PSR-3 logger that writes to PHP's error_log(). The fallback {@see FrameworkLogger} returns
 * when no application logger is available.
 *
 * Lines look like `[glueful.warning] Message {"key":"value"}`. `{placeholders}` in the message
 * are interpolated from the context, as PSR-3 describes.
 */
final class ErrorLogLogger extends AbstractLogger
{
    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $text = (string) $message;
        $replacements = [];
        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value instanceof \Stringable) {
                $replacements['{' . $key . '}'] = (string) $value;
            }
        }
        if ($replacements !== []) {
            $text = strtr($text, $replacements);
        }

        $levelName = is_string($level) ? $level : 'log';
        $line = "[glueful.{$levelName}] {$text}";

        $encodable = array_map(
            static fn(mixed $value): mixed => $value instanceof \Throwable ? $value->getMessage() : $value,
            $context
        );
        if ($encodable !== []) {
            $json = json_encode($encodable, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (is_string($json)) {
                $line .= ' ' . $json;
            }
        }

        error_log($line);
    }
}
