<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Routing\Middleware;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Contracts\ResponseData;
use Glueful\Http\Response;
use Glueful\Routing\Middleware\FieldSelectionMiddleware;
use Glueful\Routing\Router;
use Glueful\Support\FieldSelection\Projector;
use Glueful\Validation\Attributes\ArrayOf;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

enum ContractStatus: string
{
    case Draft = 'draft';
}

final class ContractAuthor implements ResponseData
{
    public function __construct(public string $name = 'Ada', public int $id = 9)
    {
    }
}

final class ContractTag implements ResponseData
{
    public function __construct(public string $label = 'php')
    {
    }
}

final class ContractPost implements ResponseData
{
    /** @param list<ContractTag> $tags */
    public function __construct(
        public int $id = 1,
        public string $title = 'Hello',
        public ?ContractAuthor $author = null,
        public ContractStatus $status = ContractStatus::Draft,
        #[ArrayOf(ContractTag::class)] public array $tags = [],
        public array $extra = [],
        public mixed $meta = null,
    ) {
    }
}

final class ContractCustomShape implements ResponseData
{
    public int $id = 1;

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['anything' => true];
    }
}

final class ContractController
{
    public function store(): ContractPost
    {
        return new ContractPost();
    }

    public function maybe(): ?ContractPost
    {
        return new ContractPost();
    }

    public function custom(): ContractCustomShape
    {
        return new ContractCustomShape();
    }

    /** @return array<string, mixed> */
    public function untyped(): array
    {
        return ['id' => 1];
    }
}

/**
 * A handler that declares a ResponseData return type gives the route a field contract: in strict
 * mode, a selection naming a field the DTO does not have is refused before the handler runs, at
 * any depth, as a whitelist is. Without strict mode, or without such a return type, unknown
 * fields stay permitted, as before.
 */
final class FieldSelectionResponseContractTest extends TestCase
{
    private Router $router;
    private int $handlerRuns = 0;

    protected function setUp(): void
    {
        $container = new class implements ContainerInterface {
            /** @var array<string, mixed> */
            public array $services = [];

            public function has(string $id): bool
            {
                return array_key_exists($id, $this->services);
            }

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new class ("'{$id}' not found") extends \RuntimeException implements
                    \Psr\Container\NotFoundExceptionInterface {
                };
            }
        };
        $container->services[ApplicationContext::class] =
            new ApplicationContext(sys_get_temp_dir() . '/fields_contract_' . uniqid());
        $this->router = new Router($container);
    }

    /**
     * @param array<string, mixed> $fieldsConfig
     */
    private function post(mixed $handler, string $fields, array $fieldsConfig = ['strict' => true]): \Symfony\Component\HttpFoundation\Response
    {
        $route = $this->router->post('/posts/' . uniqid(), $handler)->setFieldsConfig($fieldsConfig);
        $request = Request::create('/posts?fields=' . rawurlencode($fields), 'POST');
        $request->attributes->set('_route', $route);

        return (new FieldSelectionMiddleware(new Projector()))->handle($request, function () {
            $this->handlerRuns++;
            return Response::created(['id' => 1, 'title' => 'Hello', 'author' => ['name' => 'Ada', 'id' => 9]]);
        });
    }

    /** @return array<string, mixed> */
    private static function body(\Symfony\Component\HttpFoundation\Response $response): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $response->getContent(), true);
    }

    public function testUnknownFieldsAreRefusedBeforeTheHandlerAtAnyDepth(): void
    {
        $response = $this->post([ContractController::class, 'store'], 'id,colour,author.name,author.colour,tags.colour');
        $body = self::body($response);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->handlerRuns, 'the handler must not run');
        self::assertSame('INVALID_FIELDS', $body['error']['details']['reason']);
        self::assertSame(['author.colour', 'colour', 'tags.colour'], $body['error']['details']['unknown']);
        self::assertSame('Unknown fields: author.colour, colour, tags.colour.', $body['message']);
    }

    public function testKnownFieldsRunTheHandlerOnce(): void
    {
        $response = $this->post([ContractController::class, 'store'], 'id,title,author.name,tags.label,status');

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->handlerRuns);
    }

    public function testTheParenthesisedFormIsCheckedTheSame(): void
    {
        $response = $this->post([ContractController::class, 'store'], 'id,author(name,colour)');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['author.colour'], self::body($response)['error']['details']['unknown']);
        self::assertSame(201, $this->post([ContractController::class, 'store'], 'id,author(name,id)')->getStatusCode());
    }

    public function testAScalarFieldHasNoChildren(): void
    {
        $response = $this->post([ContractController::class, 'store'], 'title.length,status.x');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['status.x', 'title.length'], self::body($response)['error']['details']['unknown']);
    }

    public function testFieldsWhoseShapeIsNotDeclaredAcceptAnyChild(): void
    {
        // An untyped array and a mixed value: their children cannot be known before the handler.
        $response = $this->post([ContractController::class, 'store'], 'extra.anything,meta.whatever,*');

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->handlerRuns);
    }

    public function testANullableReturnTypeAndAClosureCountToo(): void
    {
        self::assertSame(400, $this->post([ContractController::class, 'maybe'], 'colour')->getStatusCode());
        self::assertSame(400, $this->post(static fn(): ContractPost => new ContractPost(), 'colour')->getStatusCode());
        self::assertSame(0, $this->handlerRuns);
    }

    /** @return iterable<string, array{mixed, array<string, mixed>}> */
    public static function noContract(): iterable
    {
        yield 'not strict' => [[ContractController::class, 'store'], []];
        yield 'no ResponseData return type' => [[ContractController::class, 'untyped'], ['strict' => true]];
        yield 'a DTO that shapes itself with toArray()' => [[ContractController::class, 'custom'], ['strict' => true]];
        yield 'an untyped closure' => [static fn() => ['id' => 1], ['strict' => true]];
    }

    /**
     * @dataProvider noContract
     * @param array<string, mixed> $fieldsConfig
     */
    public function testWithoutAContractUnknownFieldsArePermittedAsBefore(mixed $handler, array $fieldsConfig): void
    {
        $response = $this->post($handler, 'id,colour', $fieldsConfig);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(1, $this->handlerRuns);
    }

    public function testALiteralWhitelistIsStillCheckedAlongsideTheContract(): void
    {
        $response = $this->post(
            [ContractController::class, 'store'],
            'title',
            ['strict' => true, 'allowed' => ['id']]
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(['title'], self::body($response)['error']['details']['unknown']);
    }
}
