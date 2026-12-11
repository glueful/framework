<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Validation;

use Glueful\Validation\Attributes\ArrayOf;
use Glueful\Validation\Attributes\FromQuery;
use Glueful\Validation\Attributes\FromRoute;
use Glueful\Validation\Attributes\Rule;
use Glueful\Validation\Contracts\RequestData;
use Glueful\Validation\RequestDataHydrator;
use Glueful\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class WordingFieldFixture implements RequestData
{
    public function __construct(
        public readonly string $name,
        #[Rule('required|string')] public readonly string $type = '',
    ) {
    }
}

final class WordingSchemaFixture implements RequestData
{
    /** @param list<WordingFieldFixture> $fields */
    public function __construct(
        public readonly string $name,
        #[ArrayOf(WordingFieldFixture::class)] public readonly array $fields = [],
    ) {
    }
}

final class WordingSourcesFixture implements RequestData
{
    /**
     * @param list<int> $ids
     * @param list<bool> $flags
     */
    public function __construct(
        #[FromRoute] public readonly int $id = 1,
        #[FromQuery] public readonly int $page = 1,
        #[FromQuery] public readonly float $ratio = 1.0,
        #[FromQuery] public readonly bool $archived = false,
        #[FromQuery] #[ArrayOf('int')] public readonly array $ids = [],
        #[ArrayOf('bool')] public readonly array $flags = [],
    ) {
    }
}

/**
 * One problem, one message, whatever the field's source or whether it has a `required` rule:
 *
 * - a missing field reported "The {name} field is required." unless it had a `required` rule
 *   ("This field is required."), and a nested one used its local name;
 * - a path or query value that did not convert reported "The page field must be an integer." and
 *   the like, where a body value reports "Expected type integer.".
 */
final class RequestDataMessageWordingTest extends TestCase
{
    /**
     * @param class-string<RequestData> $dto
     * @param array<string, mixed> $body
     * @param array<string, mixed> $route
     * @param array<string, mixed> $query
     * @return array<string, list<string>>
     */
    private function errorsFor(string $dto, array $body, array $route = [], array $query = []): array
    {
        try {
            (new RequestDataHydrator())->hydrate($dto, $body, $route, $query);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        self::fail('expected a ValidationException');
    }

    public function testEveryMissingFieldReportsTheSameMessageKeyedByItsPath(): void
    {
        // The spec's example: one element lacks `type` (a `required` rule), the other lacks
        // `name` (no rule, non-nullable, no default). Both read the same.
        $errors = $this->errorsFor(WordingSchemaFixture::class, [
            'name' => 'posts',
            'fields' => [['name' => 'title'], ['type' => 'string']],
        ]);

        self::assertSame([
            'fields.0.type' => ['This field is required.'],
            'fields.1.name' => ['This field is required.'],
        ], $errors);
    }

    public function testATopLevelMissingFieldWithoutARuleReadsTheSame(): void
    {
        self::assertSame(['name' => ['This field is required.']], $this->errorsFor(WordingSchemaFixture::class, []));
    }

    public function testPathAndQueryValuesReportTheTypeAsBodyValuesDo(): void
    {
        $errors = $this->errorsFor(
            WordingSourcesFixture::class,
            [],
            ['id' => 'abc'],
            ['page' => 'two', 'ratio' => 'half', 'archived' => 'perhaps', 'ids' => ['1', 'x']]
        );

        self::assertSame([
            'id' => ['Expected type integer.'],
            'page' => ['Expected type integer.'],
            'ratio' => ['Expected type number.'],
            'archived' => ['Expected type boolean.'],
            'ids.1' => ['Expected type integer.'],
        ], $errors);
    }

    public function testListElementsOfAWrongTypeReadTheSame(): void
    {
        self::assertSame(
            ['flags.0' => ['Expected type boolean.']],
            $this->errorsFor(WordingSourcesFixture::class, ['flags' => ['yes']])
        );
    }

    public function testGoodPathAndQueryValuesStillBind(): void
    {
        /** @var WordingSourcesFixture $dto */
        $dto = (new RequestDataHydrator())->hydrate(
            WordingSourcesFixture::class,
            [],
            ['id' => '7'],
            ['page' => '2', 'ratio' => '0.5', 'archived' => 'true', 'ids' => ['1', '2']]
        );

        self::assertSame([7, 2, 0.5, true, [1, 2]], [$dto->id, $dto->page, $dto->ratio, $dto->archived, $dto->ids]);
    }
}
