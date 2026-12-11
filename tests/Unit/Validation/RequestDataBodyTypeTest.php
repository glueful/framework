<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Validation;

use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\RequestDataHydrator;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class BodyTypesFixture implements RequestData
{
    /** @param array<mixed> $tags */
    public function __construct(
        public readonly int $count = 0,
        public readonly float $ratio = 0.0,
        public readonly string $title = '',
        public readonly bool $draft = false,
        public readonly array $tags = [],
        public readonly ?int $limit = null,
    ) {
    }
}

/**
 * A body value PHP cannot convert to the field's declared type is a 422 for that field. It was a
 * constructor TypeError, so `{"count": "abc"}` for an int field was a 500. The conversions PHP
 * already makes ("5" to 5, 5 to "5", 5.7 to 5, any value to a bool) are unchanged.
 */
final class RequestDataBodyTypeTest extends TestCase
{
    /** @param array<string, mixed> $body @return array<string, list<string>> */
    private function errorsFor(array $body): array
    {
        try {
            (new RequestDataHydrator())->hydrate(BodyTypesFixture::class, $body);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        self::fail('expected a ValidationException');
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function unconvertible(): iterable
    {
        yield 'non-numeric string for int' => [['count' => 'abc'], 'count', 'Expected type integer.'];
        yield 'array for int' => [['count' => [1]], 'count', 'Expected type integer.'];
        yield 'object for int' => [['count' => ['n' => 1]], 'count', 'Expected type integer.'];
        yield 'non-numeric string for float' => [['ratio' => 'half'], 'ratio', 'Expected type number.'];
        yield 'array for string' => [['title' => ['a']], 'title', 'Expected type string.'];
        yield 'string for array' => [['tags' => 'a,b'], 'tags', 'Expected type array.'];
        yield 'non-numeric string for ?int' => [['limit' => 'ten'], 'limit', 'Expected type integer.'];
    }

    /**
     * @dataProvider unconvertible
     * @param array<string, mixed> $body
     */
    public function testAValueThatCannotBeConvertedIsA422ForThatField(array $body, string $field, string $message): void
    {
        self::assertSame([$field => [$message]], $this->errorsFor($body));
    }

    public function testEveryUnconvertibleFieldIsReportedTogether(): void
    {
        self::assertSame(
            ['count' => ['Expected type integer.'], 'title' => ['Expected type string.']],
            $this->errorsFor(['count' => 'abc', 'title' => ['x']])
        );
    }

    public function testTheConversionsPhpAlreadyMakesAreUnchanged(): void
    {
        $dto = (new RequestDataHydrator())->hydrate(BodyTypesFixture::class, [
            'count' => '5',
            'ratio' => '0.25',
            'title' => 5,
            'draft' => 'yes',
            'tags' => ['a'],
            'limit' => null,
        ]);

        self::assertSame(5, $dto->count);
        self::assertSame(0.25, $dto->ratio);
        self::assertSame('5', $dto->title);
        self::assertTrue($dto->draft);
        self::assertSame(['a'], $dto->tags);
        self::assertNull($dto->limit);

        self::assertSame(5, (new RequestDataHydrator())->hydrate(BodyTypesFixture::class, ['count' => 5.7])->count);
        self::assertSame(1, (new RequestDataHydrator())->hydrate(BodyTypesFixture::class, ['count' => true])->count);
    }
}
