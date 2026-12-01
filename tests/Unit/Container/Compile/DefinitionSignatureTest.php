<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Container\Compile;

use Glueful\Container\Autowire\AutowireDefinition;
use Glueful\Container\Compile\DefinitionSignature;
use Glueful\Container\Definition\AliasDefinition;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Container\Definition\TaggedIteratorDefinition;
use Glueful\Container\Definition\ValueDefinition;
use PHPUnit\Framework\TestCase;

/**
 * The production container is compiled to a file named by a signature of the definitions it
 * was built from, so the artifact is reused across boots while nothing changed and replaced —
 * under a NEW path OPcache has never seen — the moment a service, alias, factory or tag changes.
 * The signature must be cheap (no serialization of closures) and stable across processes.
 */
final class DefinitionSignatureTest extends TestCase
{
    /** @return array<string, object> */
    private function defs(): array
    {
        return [
            'svc.a' => new AutowireDefinition('svc.a', \ArrayObject::class),
            'svc.alias' => new AliasDefinition('svc.alias', 'svc.a'),
            'svc.factory' => new FactoryDefinition('svc.factory', [self::class, 'make']),
            'svc.value' => new ValueDefinition('svc.value', 42),
            'tag.x' => new TaggedIteratorDefinition('tag.x', [['service' => 'svc.a', 'priority' => 0]]),
        ];
    }

    public static function make(): \ArrayObject
    {
        return new \ArrayObject();
    }

    public function testTheSameDefinitionsProduceTheSameSignatureRegardlessOfOrder(): void
    {
        $a = DefinitionSignature::of($this->defs());
        $b = DefinitionSignature::of(array_reverse($this->defs(), true));

        self::assertSame($a, $b);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16,64}$/', $a);
    }

    public function testAChangedTargetClassOrTagChangesTheSignature(): void
    {
        $base = DefinitionSignature::of($this->defs());

        $changedClass = $this->defs();
        $changedClass['svc.a'] = new AutowireDefinition('svc.a', \SplStack::class);
        self::assertNotSame($base, DefinitionSignature::of($changedClass));

        $changedAlias = $this->defs();
        $changedAlias['svc.alias'] = new AliasDefinition('svc.alias', 'svc.factory');
        self::assertNotSame($base, DefinitionSignature::of($changedAlias));

        $changedTag = $this->defs();
        $changedTag['tag.x'] = new TaggedIteratorDefinition('tag.x', [
            ['service' => 'svc.a', 'priority' => 0],
            ['service' => 'svc.factory', 'priority' => 5],
        ]);
        self::assertNotSame($base, DefinitionSignature::of($changedTag));

        $added = $this->defs();
        $added['svc.new'] = new ValueDefinition('svc.new', 'x');
        self::assertNotSame($base, DefinitionSignature::of($added));
    }

    public function testClosureFactoriesAreIdentifiedByPlaceNotByInstance(): void
    {
        $one = ['f' => new FactoryDefinition('f', static fn (): int => 1)];
        $same = ['f' => new FactoryDefinition('f', static fn (): int => 1)]; // different line
        $again = $one; // same closure instance

        self::assertSame(DefinitionSignature::of($one), DefinitionSignature::of($again));
        self::assertNotSame(DefinitionSignature::of($one), DefinitionSignature::of($same));
    }

    public function testLiveObjectValuesContributeTheirClassNotTheirState(): void
    {
        $a = ['ctx' => new ValueDefinition('ctx', new \ArrayObject([1]))];
        $b = ['ctx' => new ValueDefinition('ctx', new \ArrayObject([2, 3]))];

        self::assertSame(DefinitionSignature::of($a), DefinitionSignature::of($b));
    }

    /**
     * The compiled container bakes constructor arguments in, so an autowired class that gains a
     * dependency must produce a new artifact even though its definition is unchanged. Before
     * this, a deploy that only added a constructor argument kept the old build, which then called
     * the constructor with one argument too few on every request.
     */
    public function testEditingAnAutowiredClassFileChangesTheSignature(): void
    {
        [$class, $file, $loader] = $this->classOnDisk();
        try {
            $defs = ['svc' => new AutowireDefinition('svc', $class)];
            touch($file, 1_700_000_000);
            clearstatcache(true, $file);
            $before = DefinitionSignature::of($defs);

            self::assertSame($before, DefinitionSignature::of($defs), 'unchanged file, same signature');

            touch($file, 1_700_000_100);
            clearstatcache(true, $file);
            self::assertNotSame($before, DefinitionSignature::of($defs));
        } finally {
            $loader->unregister();
            @unlink($file);
            @rmdir(dirname($file));
        }
    }

    public function testTheSignatureDoesNotLoadAutowiredClasses(): void
    {
        [$class, $file, $loader] = $this->classOnDisk();
        try {
            DefinitionSignature::of(['svc' => new AutowireDefinition('svc', $class)]);

            self::assertFalse(class_exists($class, false), 'computing the signature must not autoload');
        } finally {
            $loader->unregister();
            @unlink($file);
            @rmdir(dirname($file));
        }
    }

    public function testAClassWithNoFileStillSigns(): void
    {
        $defs = ['svc' => new AutowireDefinition('svc', 'Glueful\\Tests\\Missing\\NoSuchClass')];

        self::assertSame(DefinitionSignature::of($defs), DefinitionSignature::of($defs));
    }

    /**
     * A uniquely named class written to a temp file and mapped by its own Composer loader, so the
     * signature finds it the way it finds application classes.
     *
     * @return array{0: string, 1: string, 2: \Composer\Autoload\ClassLoader}
     */
    private function classOnDisk(): array
    {
        $short = 'SignatureProbe' . bin2hex(random_bytes(6));
        $class = 'Glueful\\Tests\\Probe\\' . $short;
        $dir = sys_get_temp_dir() . '/glueful-signature-' . $short;
        @mkdir($dir, 0700, true);
        $file = $dir . '/' . $short . '.php';
        file_put_contents($file, "<?php\nnamespace Glueful\\Tests\\Probe;\nfinal class {$short} {}\n");

        $loader = new \Composer\Autoload\ClassLoader($dir);
        $loader->addClassMap([$class => $file]);
        $loader->register(true);

        return [$class, $file, $loader];
    }
}
