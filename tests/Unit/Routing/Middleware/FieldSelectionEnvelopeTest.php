<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing\Middleware;

use Glueful\Http\Response;
use Glueful\Routing\Middleware\FieldSelectionMiddleware;
use Glueful\Support\FieldSelection\Projector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * `?fields=` projected the whole response envelope, so `fields=id,name` on a
 * `{success, message, data}` response returned `[]`. Selection now applies inside `data`.
 */
final class FieldSelectionEnvelopeTest extends TestCase
{
    /** @var array<string, mixed> */
    private const POST = ['id' => 1, 'name' => 'a', 'email' => 'e', 'author' => ['id' => 9, 'name' => 'z']];

    /** @return array<mixed> */
    private function project(string $fields, \Symfony\Component\HttpFoundation\Response $response): array
    {
        $request = Request::create('/posts', 'GET', ['fields' => $fields]);
        $projected = (new FieldSelectionMiddleware(new Projector()))->handle(
            $request,
            static fn() => $response
        );

        /** @var array<mixed> */
        return json_decode((string) $projected->getContent(), true);
    }

    public function testSelectsInsideDataOfASingleObjectEnvelope(): void
    {
        self::assertSame(
            ['success' => true, 'message' => 'Success', 'data' => ['id' => 1, 'name' => 'a']],
            $this->project('id,name', Response::success(self::POST))
        );
    }

    public function testSelectsEachItemOfAListEnvelope(): void
    {
        $other = ['id' => 2, 'name' => 'b', 'email' => 'f', 'author' => ['id' => 8, 'name' => 'y']];

        self::assertSame(
            ['success' => true, 'message' => 'Success', 'data' => [['id' => 1], ['id' => 2]]],
            $this->project('id', Response::success([self::POST, $other]))
        );
    }

    public function testKeepsThePaginationKeys(): void
    {
        $body = $this->project('id', Response::paginated([self::POST], 87, 1, 25));

        self::assertSame([['id' => 1]], $body['data']);
        self::assertTrue($body['success']);
        self::assertSame('Data retrieved successfully', $body['message']);
        self::assertSame(1, $body['current_page']);
        self::assertSame(25, $body['per_page']);
        self::assertSame(87, $body['total']);
        self::assertEquals(4, $body['total_pages']);
        self::assertTrue($body['has_next_page']);
        self::assertFalse($body['has_previous_page']);
    }

    public function testDottedPathsNarrowInsideTheEnvelope(): void
    {
        self::assertSame(
            ['success' => true, 'message' => 'Success', 'data' => ['id' => 1, 'author' => ['name' => 'z']]],
            $this->project('id,author.name', Response::success(self::POST))
        );
    }

    public function testAScalarDataIsLeftAlone(): void
    {
        self::assertSame(
            ['success' => true, 'message' => 'Success', 'data' => 'ok'],
            $this->project('id', Response::success('ok'))
        );
    }

    public function testANonEnvelopePayloadIsProjectedWhole(): void
    {
        self::assertSame(['id' => 1], $this->project('id', new JsonResponse(['id' => 1, 'name' => 'a'])));
    }
}
