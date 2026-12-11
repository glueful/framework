<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Support\FieldSelection;

use Glueful\Support\FieldSelection\FieldSelector;
use Glueful\Support\FieldSelection\Parsers\GraphQLProjectionParser;
use Glueful\Support\FieldSelection\Parsers\RestProjectionParser;
use Glueful\Support\FieldSelection\Projector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Dotted paths lost their children while the tree was built, so `fields=author.name`
 * returned `author` whole. A dotted path now narrows exactly like the parenthesised form.
 */
final class RestProjectionParserDottedPathTest extends TestCase
{
    /** @var array<string, mixed> */
    private const ROW = [
        'id' => 1,
        'title' => 'Hi',
        'author' => ['id' => 9, 'name' => 'z', 'profile' => ['bio' => 'b', 'site' => 's']],
    ];

    /** @return array<mixed> */
    private function rest(string $fields): array
    {
        $selector = new FieldSelector((new RestProjectionParser())->parse($fields, null));
        /** @var array<mixed> */
        return (new Projector())->project(self::ROW, $selector);
    }

    /** @return array<mixed> */
    private function graphql(string $fields): array
    {
        $selector = new FieldSelector((new GraphQLProjectionParser())->parse($fields));
        /** @var array<mixed> */
        return (new Projector())->project(self::ROW, $selector);
    }

    public function testADottedPathNarrowsTheNestedObject(): void
    {
        self::assertSame(['author' => ['name' => 'z']], $this->rest('author.name'));
    }

    public function testDottedPathsNarrowAtEveryLevel(): void
    {
        self::assertSame(
            ['id' => 1, 'author' => ['profile' => ['bio' => 'b']]],
            $this->rest('id,author.profile.bio')
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function equivalentForms(): iterable
    {
        yield 'one child' => ['author.name', 'author(name)'];
        yield 'two children' => ['author.name,author.id', 'author(name,id)'];
    }

    #[DataProvider('equivalentForms')]
    public function testDottedAndParenthesisedFormsMatch(string $dotted, string $parenthesised): void
    {
        self::assertSame($this->graphql($parenthesised), $this->rest($dotted));
    }

    public function testAFieldSelectedWholeStaysWhole(): void
    {
        self::assertSame(['author' => self::ROW['author']], $this->rest('author,author.name'));
        self::assertSame(['author' => self::ROW['author']], $this->rest('author.name,author'));
    }
}
