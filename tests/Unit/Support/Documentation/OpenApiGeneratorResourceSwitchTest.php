<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Support\Documentation;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Services\FileFinder;
use Glueful\Support\Documentation\DocGenerator;
use Glueful\Support\Documentation\OpenApiGenerator;
use PHPUnit\Framework\TestCase;

/**
 * With the generic table routes switched off (`resource.routes.enabled = false`), the API docs
 * never document them, whatever `documentation.options.include_resource_routes` says.
 */
final class OpenApiGeneratorResourceSwitchTest extends TestCase
{
    /** @return iterable<string, array{array<string, bool>, bool}> */
    public static function cases(): iterable
    {
        yield 'defaults document them' => [[], true];
        yield 'docs option off' => [['documentation.options.include_resource_routes' => false], false];
        yield 'routes switched off' => [['resource.routes.enabled' => false], false];
        yield 'routes off wins over docs option on' => [
            ['resource.routes.enabled' => false, 'documentation.options.include_resource_routes' => true],
            false,
        ];
    }

    /**
     * @dataProvider cases
     * @param array<string, bool> $config
     */
    public function testResourceRoutesAreDocumentedOnlyWhenTheyAreRegistered(array $config, bool $expected): void
    {
        $context = new ApplicationContext(sys_get_temp_dir(), environment: 'testing');
        foreach ($config as $key => $value) {
            $context->overrideConfig($key, $value);
        }
        $generator = new OpenApiGenerator($context, new DocGenerator(context: $context), new FileFinder());

        $method = new \ReflectionMethod(OpenApiGenerator::class, 'shouldIncludeResourceRoutes');

        self::assertSame($expected, $method->invoke($generator));
    }
}
