<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Validation;

use Glueful\Validation\Attributes\ArrayOf;
use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\FromRoute;
use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\RequestDataHydrator;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class NullRangeChildFixture implements RequestData
{
    public function __construct(public readonly string $name)
    {
    }
}

final class NullRangeFixture implements RequestData
{
    /**
     * @param list<int> $ids
     * @param list<NullRangeChildFixture> $kids
     */
    public function __construct(
        public readonly string $title = 't',
        public readonly int $count = 0,
        public readonly ?int $limit = 5,
        public readonly mixed $anything = 'x',
        #[FromQuery] public readonly int $page = 1,
        #[FromRoute] public readonly int $id = 1,
        #[ArrayOf('int')] public readonly array $ids = [],
        #[ArrayOf(NullRangeChildFixture::class)] public readonly array $kids = [],
    ) {
    }
}

/**
 * Two kinds of client input that cannot bind are a 422 for that field, checked before the DTO is
 * constructed:
 *
 * - `null` for a field that cannot hold it. It reached the constructor and failed there with a
 *   TypeError, a 500.
 * - an integer outside PHP's int range. It was quietly capped at PHP_INT_MAX (or PHP_INT_MIN), so
 *   `?page=99999999999999999999` read page 9223372036854775807.
 */
final class RequestDataNullAndRangeTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $route
     * @param array<string, mixed> $query
     * @return array<string, list<string>>
     */
    private function errorsFor(array $body, array $route = [], array $query = []): array
    {
        try {
            (new RequestDataHydrator())->hydrate(NullRangeFixture::class, $body, $route, $query);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        self::fail('expected a ValidationException');
    }

    private function hydrate(array $body, array $route = [], array $query = []): NullRangeFixture
    {
        /** @var NullRangeFixture */
        return (new RequestDataHydrator())->hydrate(NullRangeFixture::class, $body, $route, $query);
    }

    public function testNullForAFieldThatCannotHoldItIsA422(): void
    {
        self::assertSame(['title' => ['This field must not be null.']], $this->errorsFor(['title' => null]));
        self::assertSame(['count' => ['This field must not be null.']], $this->errorsFor(['count' => null]));
    }

    public function testNullInANestedDtoIsKeyedByItsPath(): void
    {
        self::assertSame(
            ['kids.1.name' => ['This field must not be null.']],
            $this->errorsFor(['kids' => [['name' => 'a'], ['name' => null]]])
        );
    }

    public function testEveryNullIsReportedWithTheOtherFieldErrors(): void
    {
        self::assertSame(
            ['title' => ['This field must not be null.'], 'count' => ['Expected type integer.']],
            $this->errorsFor(['title' => null, 'count' => 'abc'])
        );
    }

    public function testNullIsStillAcceptedWhereTheFieldAllowsIt(): void
    {
        $dto = $this->hydrate(['limit' => null, 'anything' => null]);

        self::assertNull($dto->limit);
        self::assertNull($dto->anything);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, mixed>, string}> */
    public static function outOfRange(): iterable
    {
        yield 'query, above' => [[], [], ['page' => '9223372036854775808'], 'page'];
        yield 'query, far above' => [[], [], ['page' => '99999999999999999999'], 'page'];
        yield 'query, below' => [[], [], ['page' => '-9223372036854775809'], 'page'];
        yield 'route, above' => [[], ['id' => '99999999999999999999'], [], 'id'];
        yield 'body string, above' => [['count' => '99999999999999999999'], [], [], 'count'];
        yield 'body number, above' => [['count' => 1e20], [], [], 'count'];
        yield 'body number, below' => [['count' => -1e20], [], [], 'count'];
        yield 'body numeric string in exponent form' => [['count' => '1e20'], [], [], 'count'];
        yield 'body, nullable int' => [['limit' => '99999999999999999999'], [], [], 'limit'];
        yield 'list element' => [['ids' => [1, '99999999999999999999']], [], [], 'ids.1'];
    }

    /**
     * @dataProvider outOfRange
     * @param array<string, mixed> $body
     * @param array<string, mixed> $route
     * @param array<string, mixed> $query
     */
    public function testAnIntegerOutOfRangeIsA422(array $body, array $route, array $query, string $field): void
    {
        self::assertSame([$field => ['Value is out of range.']], $this->errorsFor($body, $route, $query));
    }

    public function testTheEdgesOfTheRangeStillBind(): void
    {
        $dto = $this->hydrate(
            ['count' => '-9223372036854775808', 'ids' => ['9223372036854775807', -5]],
            ['id' => '-9223372036854775808'],
            ['page' => '9223372036854775807']
        );

        self::assertSame(PHP_INT_MIN, $dto->count);
        self::assertSame([PHP_INT_MAX, -5], $dto->ids);
        self::assertSame(PHP_INT_MIN, $dto->id);
        self::assertSame(PHP_INT_MAX, $dto->page);
        self::assertSame(7, $this->hydrate([], [], ['page' => '007'])->page);
        self::assertSame(5, $this->hydrate(['count' => 5.7])->count, 'an in-range fraction still truncates');
    }
}
