<?php

declare(strict_types=1);

namespace Glueful\Container\Compile;

use Glueful\Container\Autowire\AutowireDefinition;
use Glueful\Container\Definition\AliasDefinition;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Definition\TaggedIteratorDefinition;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Support\Version;

/**
 * A cheap, process-stable signature of a definition set: what the compiled container was
 * built FROM. Names the compiled artifact, so a boot reuses the artifact while nothing changed
 * and compiles a new one — under a path OPcache has never cached — when a service, alias,
 * factory, tag or the framework version changes. Closures are identified by where they are
 * declared, live objects by their class: state is never serialized.
 *
 * An autowired service also carries its class file's modification time. The compiled container
 * bakes each constructor's arguments in, so a class that gains or loses a dependency must
 * produce a new artifact even though its definition is unchanged; otherwise the old build keeps
 * calling the constructor with the old arguments. The file is located through Composer's
 * class map without loading the class, so this is one stat per autowired service per boot. A
 * constructor inherited from a parent class in another file is not covered.
 */
final class DefinitionSignature
{
    /** @var array<string, string> Class name to declaring file ('' when not found), kept for the process. */
    private static array $files = [];

    /** @param array<string, mixed> $definitions */
    public static function of(array $definitions): string
    {
        $lines = [];
        foreach ($definitions as $id => $definition) {
            $lines[] = (string) $id . '=' . self::describe($definition);
        }
        sort($lines, SORT_STRING);
        $lines[] = 'framework=' . Version::VERSION;
        $lines[] = 'php=' . PHP_VERSION_ID;

        return substr(hash('sha256', implode("\n", $lines)), 0, 32);
    }

    private static function describe(mixed $definition): string
    {
        return match (true) {
            $definition instanceof AutowireDefinition
                => 'autowire:' . $definition->getClass() . ($definition->isShared() ? '' : ':transient')
                    . self::classFileStamp($definition->getClass()),
            $definition instanceof AliasDefinition
                => 'alias:' . $definition->getTarget(),
            $definition instanceof FactoryDefinition
                => 'factory:' . self::callable($definition->getFactory())
                    . ($definition->isShared() ? '' : ':transient'),
            $definition instanceof ValueDefinition
                => 'value:' . self::valueType($definition->getValue()),
            $definition instanceof TaggedIteratorDefinition
                => 'tagged:' . implode(',', array_map(
                    static fn (array $entry): string => $entry['service'] . '@' . $entry['priority'],
                    $definition->getTagged(),
                )),
            is_object($definition) => 'other:' . get_class($definition),
            default => 'raw:' . gettype($definition),
        };
    }

    /**
     * '@<mtime>' of the file that declares $class, or '' when it cannot be found. A class already
     * loaded is asked for its file directly; otherwise Composer's registered loaders are, which
     * resolve the path without including it.
     */
    private static function classFileStamp(string $class): string
    {
        if (!array_key_exists($class, self::$files)) {
            self::$files[$class] = self::locate($class);
        }
        $file = self::$files[$class];
        if ($file === '') {
            return '';
        }
        $mtime = @filemtime($file);

        return $mtime === false ? '' : '@' . $mtime;
    }

    private static function locate(string $class): string
    {
        if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
            $file = (new \ReflectionClass($class))->getFileName();
            return is_string($file) ? $file : '';
        }
        if (!class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            return '';
        }
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile($class);
            // The path as Composer gives it: realpath() would triple the cost and only tidy it.
            if (is_string($file)) {
                return $file;
            }
        }

        return '';
    }

    private static function callable(mixed $factory): string
    {
        if ($factory instanceof \Closure) {
            $ref = new \ReflectionFunction($factory);
            return 'closure@' . $ref->getFileName() . ':' . $ref->getStartLine();
        }
        if (is_string($factory)) {
            return $factory;
        }
        if (is_array($factory) && count($factory) === 2) {
            [$target, $method] = $factory;
            return (is_object($target) ? get_class($target) : (string) $target) . '::' . (string) $method;
        }
        if (is_object($factory)) {
            return get_class($factory) . '::__invoke';
        }
        return gettype($factory);
    }

    private static function valueType(mixed $value): string
    {
        if (is_object($value)) {
            return get_class($value);
        }
        if (is_scalar($value) || $value === null) {
            return gettype($value) . ':' . var_export($value, true);
        }
        return gettype($value);
    }
}
