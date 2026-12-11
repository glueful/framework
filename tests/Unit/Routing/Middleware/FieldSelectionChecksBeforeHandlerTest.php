<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing\Middleware;

use Glueful\Http\Response;
use Glueful\Routing\Middleware\FieldSelectionMiddleware;
use Glueful\Support\FieldSelection\Projector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A bad `?fields=` is refused before the handler runs. The depth, field-count and whitelist
 * checks ran on the handler's response, so a POST committed its write and then returned 400; and
 * an unbalanced selection such as `author(name` was accepted.
 */
final class FieldSelectionChecksBeforeHandlerTest extends TestCase
{
    private int $handlerRuns = 0;

    /**
     * @param array<string, mixed> $routeFields per-route field options (maxDepth, strict, allowed, ...)
     */
    private function post(string $fields, array $routeFields = []): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/posts?fields=' . rawurlencode($fields), 'POST');
        if ($routeFields !== []) {
            $request->attributes->set('_route', ['fields' => $routeFields]);
        }

        return (new FieldSelectionMiddleware(new Projector()))->handle($request, function () {
            $this->handlerRuns++;
            return Response::created(['id' => 1, 'title' => 't', 'author' => ['name' => 'n']]);
        });
    }

    /** @return iterable<string, array{string, int}> selection, and the position reading fails at */
    public static function unbalanced(): iterable
    {
        yield 'unclosed group' => ['author(name', 11];
        yield 'unopened group' => ['name)', 4];
        yield 'nested, unclosed' => ['author(name,posts(id)', 21];
        yield 'closed before opened' => [')author(name', 0];
    }

    /** @dataProvider unbalanced */
    public function testAnUnbalancedSelectionIsRefusedBeforeTheHandler(string $fields, int $position): void
    {
        $response = $this->post($fields);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handlerRuns, 'the handler must not run');
        $body = json_decode((string) $response->getContent(), true);
        self::assertSame('INVALID_SYNTAX', $body['error']['code']);
        self::assertSame("Invalid field selection at position {$position}.", $body['error']['message']);
        self::assertSame(['reason' => 'INVALID_SYNTAX', 'position' => $position], $body['error']['meta']);
    }

    public function testASelectionTooDeepIsRefusedBeforeTheHandler(): void
    {
        $response = $this->post('a.b.c.d', ['maxDepth' => 3]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handlerRuns);
        self::assertSame('DEPTH_EXCEEDED', json_decode((string) $response->getContent(), true)['error']['code']);
    }

    public function testTooManyFieldsAreRefusedBeforeTheHandler(): void
    {
        $response = $this->post('a,b,c', ['maxFields' => 2]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handlerRuns);
        self::assertSame('FIELDS_LIMIT', json_decode((string) $response->getContent(), true)['error']['code']);
    }

    public function testAnUnknownFieldUnderAStrictWhitelistIsRefusedBeforeTheHandler(): void
    {
        $response = $this->post('id,secret', ['strict' => true, 'allowed' => ['id', 'title']]);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handlerRuns);
        self::assertSame('INVALID_FIELDS', json_decode((string) $response->getContent(), true)['error']['code']);
    }

    public function testAValidSelectionStillRunsTheHandlerOnceAndProjects(): void
    {
        $response = $this->post('id,author(name)', ['strict' => true, 'allowed' => ['id', 'author']]);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->handlerRuns);
        self::assertSame(
            ['id' => 1, 'author' => ['name' => 'n']],
            json_decode((string) $response->getContent(), true)['data']
        );
    }

    public function testBalancedAdvancedSyntaxIsStillAccepted(): void
    {
        $response = $this->post('id,title:uppercase');

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->handlerRuns);
    }
}
