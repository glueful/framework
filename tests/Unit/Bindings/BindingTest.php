<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Bindings;

use Glueful\Bindings\Binding;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BindingTest extends TestCase
{
    public function testHoldsTypeAndIdAndComparesByValue(): void
    {
        $a = new Binding('tenant', 'abc');

        self::assertSame(['type' => 'tenant', 'id' => 'abc'], $a->toArray());
        self::assertSame('tenant:abc', (string) $a);
        self::assertTrue($a->equals(new Binding('tenant', 'abc')));
        self::assertFalse($a->equals(new Binding('tenant', 'abd')));
        self::assertFalse($a->equals(new Binding('seller', 'abc')));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function invalid(): iterable
    {
        yield 'empty type' => ['', 'x'];
        yield 'type too long' => [str_repeat('t', 33), 'x'];
        yield 'colon in type' => ['a:b', 'x'];
        yield 'empty id' => ['tenant', ''];
        yield 'id too long' => ['tenant', str_repeat('i', 65)];
    }

    #[DataProvider('invalid')]
    public function testRejectsInvalidParts(string $type, string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Binding($type, $id);
    }

    public function testAcceptsTheColumnMaximums(): void
    {
        $b = new Binding(str_repeat('t', 32), str_repeat('i', 64));

        self::assertSame(32, strlen($b->type));
        self::assertSame(64, strlen($b->id));
    }

    public function testParsesTypeColonIdSplittingOnTheFirstColon(): void
    {
        $b = Binding::fromString('tenant:a:b');

        self::assertSame('tenant', $b->type);
        self::assertSame('a:b', $b->id);
    }

    public function testFromStringRequiresAColon(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Binding::fromString('tenant');
    }

    public function testFromArrayRequiresStringTypeAndId(): void
    {
        self::assertTrue(Binding::fromArray(['type' => 't', 'id' => '1'])->equals(new Binding('t', '1')));

        $this->expectException(InvalidArgumentException::class);
        Binding::fromArray(['type' => 't', 'id' => 1]);
    }

    public function testFromColumnsTreatsBothEmptyAsUnboundAndRefusesAHalfSetPair(): void
    {
        self::assertNull(Binding::fromColumns(null, null));
        self::assertNull(Binding::fromColumns('', ''));
        self::assertTrue(Binding::fromColumns('t', '1')?->equals(new Binding('t', '1')) ?? false);

        $this->expectException(InvalidArgumentException::class);
        Binding::fromColumns('t', null);
    }
}
