<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Schema;

use Glueful\Database\Schema\Generators\MySQLSqlGenerator;
use PHPUnit\Framework\TestCase;

/**
 * MySQL refuses a literal default on a TEXT, BLOB or JSON column (error 1101) and accepts the
 * same value as an expression, in parentheses.
 */
final class MySQLTextDefaultTest extends TestCase
{
    /** @return iterable<string, array{string, mixed, string}> */
    public static function defaults(): iterable
    {
        foreach (['text', 'tinyText', 'mediumText', 'longText', 'blob', 'longBlob', 'json'] as $type) {
            yield $type => [$type, 'jwt', "('jwt')"];
        }
        yield 'escaped' => ['text', "it's", "('it\\'s')"];
        yield 'null needs none' => ['text', null, 'NULL'];
        yield 'string' => ['string', 'jwt', "'jwt'"];
        yield 'integer' => ['integer', 1, '1'];
        yield 'timestamp' => ['timestamp', 'CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'];
    }

    /** @dataProvider defaults */
    public function testTheDefaultIsOneMySqlAccepts(string $type, mixed $value, string $expected): void
    {
        self::assertSame($expected, (new MySQLSqlGenerator())->formatDefaultValue($value, $type));
    }
}
