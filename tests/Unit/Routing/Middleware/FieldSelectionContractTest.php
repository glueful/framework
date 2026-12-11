<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing\Middleware;

use Glueful\Http\Exceptions\Handler;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\FieldSelectionMiddleware;
use Glueful\Support\FieldSelection\Exceptions\InvalidFieldSelectionException;
use Glueful\Support\FieldSelection\Projector;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * - Selection errors use the standard error envelope, with the reason in `error.details`. They
 *   were `{"error": {"code": "<REASON>", "message", "meta"}}`, and a selection error thrown
 *   outside the middleware reached the exception handler as a 500.
 * - `fields=*` selects every field. Without a whitelist it returned `[]`; with one it still
 *   selects only the whitelisted fields.
 * - A selected response keeps the response's JSON encoding: it was re-encoded with plain
 *   json_encode(), so `/` and non-ASCII characters came out escaped only when `?fields=` was used.
 */
final class FieldSelectionContractTest extends TestCase
{
    private const POST = [
        'id' => 1,
        'title' => 'Café',
        'url' => 'https://example.test/posts/1',
        'password' => 'secret',
        'author' => ['id' => 9, 'name' => 'Ada'],
    ];

    /**
     * @param array<string, mixed> $routeFields
     */
    private function get(string $query, array $routeFields = [], ?Response $response = null): \Symfony\Component\HttpFoundation\Response
    {
        $request = Request::create('/posts/1' . ($query === '' ? '' : '?' . $query));
        if ($routeFields !== []) {
            $request->attributes->set('_route', ['fields' => $routeFields]);
        }

        return (new FieldSelectionMiddleware(new Projector()))->handle(
            $request,
            static fn() => $response ?? Response::success(self::POST)
        );
    }

    /** @return array<string, mixed> */
    private static function body(\Symfony\Component\HttpFoundation\Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true);
    }

    // Δ28 ------------------------------------------------------------------------------------

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function selectionErrors(): iterable
    {
        yield 'syntax' => ['fields=' . rawurlencode('author(name'), [], 'INVALID_SYNTAX'];
        yield 'depth' => ['fields=a.b.c.d.e.f.g', [], 'DEPTH_EXCEEDED'];
        yield 'too many' => ['fields=a,b,c', ['maxFields' => 2], 'FIELDS_LIMIT'];
        yield 'unknown' => ['fields=id,secret', ['strict' => true, 'allowed' => ['id', 'title']], 'INVALID_FIELDS'];
    }

    /**
     * @dataProvider selectionErrors
     * @param array<string, mixed> $routeFields
     */
    public function testSelectionErrorsUseTheErrorEnvelope(string $query, array $routeFields, string $reason): void
    {
        $response = $this->get($query, $routeFields);
        $body = self::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertFalse($body['success']);
        self::assertIsString($body['message']);
        self::assertSame(['code', 'error_code', 'timestamp', 'request_id', 'details'], array_keys($body['error']));
        self::assertSame(400, $body['error']['code']);
        self::assertSame('BAD_REQUEST', $body['error']['error_code']);
        self::assertSame($reason, $body['error']['details']['reason']);
    }

    public function testTheDetailsCarryTheReasonsOwnMembers(): void
    {
        $details = self::body($this->get('fields=' . rawurlencode('author(name')))['error']['details'];
        self::assertSame(['reason' => 'INVALID_SYNTAX', 'position' => 11], $details);

        $details = self::body($this->get('fields=a,b,c', ['maxFields' => 2]))['error']['details'];
        self::assertSame(['reason' => 'FIELDS_LIMIT', 'max' => 2, 'got' => 3], $details);
    }

    public function testASelectionErrorThrownOutsideTheMiddlewareIsA400NotA500(): void
    {
        $response = (new Handler(debug: false))->render(InvalidFieldSelectionException::depthExceeded(6));
        $body = self::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('BAD_REQUEST', $body['error']['error_code']);
        self::assertSame(['reason' => 'DEPTH_EXCEEDED', 'max' => 6], $body['error']['details']);
    }

    // Δ29 ------------------------------------------------------------------------------------

    public function testStarSelectsEveryFieldWithoutAWhitelist(): void
    {
        self::assertSame(self::POST, self::body($this->get('fields=*'))['data']);
        self::assertSame(self::POST, self::body($this->get('fields=' . rawurlencode('*,author.name')))['data']);
    }

    public function testStarSelectsEveryItemOfAList(): void
    {
        $list = [self::POST, ['id' => 2, 'title' => 'B']];
        self::assertSame($list, self::body($this->get('fields=*', [], Response::success($list)))['data']);
    }

    public function testStarNeverGetsAroundALiteralWhitelist(): void
    {
        self::assertSame(
            ['id' => 1, 'title' => 'Café'],
            self::body($this->get('fields=*', ['allowed' => ['id', 'title']]))['data']
        );
    }

    public function testStarNeverGetsAroundAnAdvancedWhitelist(): void
    {
        $data = self::body($this->get('fields=*', ['allowed' => ['*,-password'], 'useAdvancedPatterns' => true]))['data'];

        self::assertArrayNotHasKey('password', $data);
    }

    // Δ38 ------------------------------------------------------------------------------------

    public function testASelectedResponseIsEncodedAsTheUnselectedOneIs(): void
    {
        $whole = (string) $this->get('')->getContent();
        $selected = (string) $this->get('fields=title,url')->getContent();

        foreach ([$whole, $selected] as $json) {
            self::assertStringContainsString('"Café"', $json);
            self::assertStringContainsString('"https://example.test/posts/1"', $json);
            self::assertStringNotContainsString('\\/', $json);
            self::assertStringNotContainsString('\\u00e9', $json);
        }
        self::assertSame(['title' => 'Café', 'url' => 'https://example.test/posts/1'], self::body($this->get('fields=title,url'))['data']);
    }
}
