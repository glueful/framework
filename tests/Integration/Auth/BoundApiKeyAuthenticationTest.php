<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Auth;

use Glueful\Application;
use Glueful\Auth\ApiKey\ApiKey;
use Glueful\Auth\ApiKey\ApiKeyService;
use Glueful\Auth\ApiKeyAuthenticationProvider;
use Glueful\Auth\AuthenticationManager;
use Glueful\Auth\UserIdentity;
use Glueful\Bindings\Binding;
use Glueful\Bindings\BindingRegistry;
use Glueful\Bindings\Exceptions\BindingConflictException;
use Glueful\Bindings\Exceptions\BindingRefusedException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Console\Commands\ApiKey\CreateCommand;
use Glueful\Container\Container;
use Glueful\Framework;
use Glueful\Routing\Middleware\AuthMiddleware;
use Glueful\Routing\RouteManifest;
use Glueful\Tests\Support\Auth\InMemoryUserProvider;
use Glueful\Tests\Support\Bindings\FakeBindingProvider;
use Glueful\Tests\Support\Bindings\FakeTargetValidatingBindingProvider;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bound API keys (design 2026-12-03 §4.3): a key bound to a binding only works inside it. The
 * binding provider is an in-suite fake, so these tests never depend on the tenancy extension.
 * The api_keys table is created inline with the columns of migrations 003 + 004.
 */
final class BoundApiKeyAuthenticationTest extends TestCase
{
    private const USER = 'u-bound00001';

    private string $appPath;
    private Application $app;
    private ApplicationContext $context;
    private FakeBindingProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        RouteManifest::reset();
        $this->bootFramework();
        $this->createSchemaInline();
        $this->provider = new FakeBindingProvider('tenant');
        $this->useRegistry(new BindingRegistry([$this->provider]));
    }

    protected function tearDown(): void
    {
        if (isset($this->appPath) && is_dir($this->appPath)) {
            exec('rm -rf ' . escapeshellarg($this->appPath));
        }
        parent::tearDown();
    }

    // ── Create / rotate ──

    public function testTheContainerRegistryIsEmptyWithoutTaggedProviders(): void
    {
        $registry = $this->app->getContainer()->get(BindingRegistry::class);

        self::assertInstanceOf(BindingRegistry::class, $registry);
        self::assertSame([], $registry->types());
    }

    public function testCreatingABoundKeyStoresTheBinding(): void
    {
        $key = $this->createBound('A')['key'];

        self::assertSame('tenant', $key->binding_type);
        self::assertSame('A', $key->binding_id);
        $verified = ApiKeyService::verify($this->context, $this->createBound('A')['plain'], '1.2.3.4');
        self::assertTrue($verified->getBinding()?->equals(new Binding('tenant', 'A')) ?? false);
    }

    public function testCreatingAKeyForATypeNoProviderOwnsIsRefused(): void
    {
        $this->expectException(BindingRefusedException::class);
        ApiKeyService::create($this->context, [
            'user_uuid' => self::USER,
            'name' => 'X',
            'binding' => new Binding('seller', 'S'),
        ]);
    }

    public function testCreatingAKeyWhileTheProviderIsNotEnforcingIsRefused(): void
    {
        $this->provider->enforcingNow = false;

        $this->expectException(BindingRefusedException::class);
        $this->createBound('A');
    }

    public function testCreatingAKeyForAnIdTheProviderDoesNotAcceptIsRefused(): void
    {
        $this->useRegistry(new BindingRegistry([new FakeTargetValidatingBindingProvider(['A'])]));
        self::assertSame('A', $this->createBound('A')['key']->binding_id);

        $this->expectException(BindingRefusedException::class);
        $this->expectExceptionMessage('does not accept that id');
        $this->createBound('unknown');
    }

    public function testRotatingABoundKeyKeepsTheBinding(): void
    {
        $original = $this->createBound('A');
        $rotation = ApiKeyService::rotate($this->context, $original['key']);

        $successor = ApiKeyService::verify($this->context, $rotation['new_plain'], '1.2.3.4');
        self::assertSame('tenant', $successor->binding_type);
        self::assertSame('A', $successor->binding_id);
    }

    public function testRotatingAnUnboundKeyKeepsItUnbound(): void
    {
        $original = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'U']);
        $rotation = ApiKeyService::rotate($this->context, $original['key']);

        $successor = ApiKeyService::verify($this->context, $rotation['new_plain'], '1.2.3.4');
        self::assertFalse($successor->isBound());
    }

    public function testAKeysBindingCannotBeChangedThroughTheModel(): void
    {
        $key = $this->createBound('A')['key'];
        $key->binding_id = 'B';

        $this->expectException(LogicException::class);
        $key->save();
    }

    public function testAnUnboundKeyCannotBeBoundAfterCreation(): void
    {
        $key = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'U'])['key'];
        $fresh = ApiKey::query($this->context)->where('uuid', $key->uuid)->first();
        self::assertInstanceOf(ApiKey::class, $fresh);

        $this->expectException(LogicException::class);
        $fresh->update(['binding_type' => 'tenant', 'binding_id' => 'A']);
    }

    // ── Authenticate ──

    public function testABoundKeyIsEnforcedWithTheResolvedIdentityAndCarriesItsBinding(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);

        $userData = $this->authProvider()->authenticate($request);

        self::assertNotNull($userData);
        self::assertCount(1, $this->provider->enforced);
        $call = $this->provider->enforced[0];
        self::assertTrue($call['binding']->equals(new Binding('tenant', 'A')));
        self::assertInstanceOf(UserIdentity::class, $call['user']);
        self::assertSame(self::USER, $call['user']->uuid());
        self::assertSame($request, $call['request']);
        self::assertSame(['type' => 'tenant', 'id' => 'A'], $request->attributes->get('api_key_binding'));
        self::assertSame('api_key', $request->attributes->get('auth_method'));
        self::assertSame(0, $this->provider->releases);
    }

    public function testABoundKeyIsRefusedWhenNoProviderOwnsItsType(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);
        $provider = $this->authProvider();
        $provider->setBindingRegistry(new BindingRegistry());

        self::assertNull($provider->authenticate($request));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertFalse($request->attributes->has('authenticated'));
    }

    public function testABoundKeyIsRefusedWhenTheProviderIsNotEnforcing(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);
        $this->provider->enforcingNow = false;
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($request));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertSame([], $this->provider->enforced, 'enforce() is never reached');
        self::assertFalse($request->attributes->has('authenticated'));
    }

    public function testARefusedBindingGivesTheGenericInvalidKeyFailure(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);
        $this->provider->refuse = true;
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($request));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertFalse($request->attributes->has('authenticated'));
        self::assertFalse($request->attributes->has('api_key_binding'));
    }

    public function testAKeyWithAHalfSetBindingIsRefused(): void
    {
        $created = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'Half']);
        $this->pdo()->exec("UPDATE api_keys SET binding_type = 'tenant' WHERE uuid = '{$created['key']->uuid}'");
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($this->requestWith($created['plain'])));
        self::assertSame('Invalid API key', $provider->getError());
        self::assertSame([], $this->provider->enforced);
    }

    public function testAConflictingSelectorIsRethrownByTheProvider(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);
        $this->provider->conflict = true;

        $this->expectException(BindingConflictException::class);
        $this->authProvider()->authenticate($request);
    }

    public function testAConflictingSelectorSurvivesAuthMiddlewareAsA403(): void
    {
        $plain = $this->createBound('A')['plain'];
        $this->provider->conflict = true;
        $manager = new AuthenticationManager($this->authProvider());
        $manager->registerProvider('api_key', $this->authProvider());
        $middleware = new AuthMiddleware($manager, null, ['api_key'], [], $this->context);
        $request = $this->requestWith($plain);
        $request->headers->set('Authorization', 'Bearer ' . $plain);

        try {
            $middleware->handle($request, static fn(): Response => new Response('reached'));
            self::fail('A binding conflict must not be turned into a response by the middleware');
        } catch (BindingConflictException $e) {
            self::assertSame(403, $e->getStatusCode());
        }
    }

    public function testEnforcementIsReleasedWhenALaterAuthenticationStepFails(): void
    {
        $request = $this->requestWith($this->createBound('A')['plain']);
        $request->attributes = new class extends ParameterBag {
            public function set(string $key, mixed $value): void
            {
                if ($key === 'authenticated') {
                    throw new \RuntimeException('late failure');
                }
                parent::set($key, $value);
            }
        };
        $provider = $this->authProvider();

        self::assertNull($provider->authenticate($request));
        self::assertCount(1, $this->provider->enforced);
        self::assertSame(1, $this->provider->releases);
        self::assertNull($this->provider->pinned, 'no binding state left behind');
    }

    public function testABoundKeyNeverPassesTheRequestlessTokenChecks(): void
    {
        $bound = $this->createBound('A')['plain'];
        $unbound = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'U'])['plain'];
        $provider = $this->authProvider();

        self::assertFalse($provider->validateToken($bound));
        self::assertNull($provider->refreshTokens($bound, []));
        self::assertTrue($provider->validateToken($unbound));
        self::assertNotNull($provider->refreshTokens($unbound, []));
    }

    public function testAnUnboundKeyBehavesAsBefore(): void
    {
        $created = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'Plain']);
        $request = $this->requestWith($created['plain']);
        // Even with no provider at all, an unbound key authenticates.
        $provider = $this->authProvider();
        $provider->setBindingRegistry(new BindingRegistry());

        self::assertNotNull($provider->authenticate($request));
        self::assertSame([], $this->provider->enforced);
        self::assertFalse($request->attributes->has('api_key_binding'));
        self::assertSame($created['key']->uuid, $request->attributes->get('api_key_uuid'));
    }

    // ── auth middleware with API-key credentials ──

    public function testAnXApiKeyHeaderAloneAuthenticatesThroughTheMiddleware(): void
    {
        $created = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'Header']);
        $request = $this->requestWith($created['plain']);

        $response = $this->apiKeyMiddleware()->handle($request, static fn(): Response => new Response('reached'));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame('reached', $response->getContent());
        self::assertSame(self::USER, $request->attributes->get('auth.user.uuid'));
        $identity = $request->attributes->get('auth.user');
        self::assertInstanceOf(UserIdentity::class, $identity);
        self::assertSame(self::USER, $identity->uuid());
    }

    public function testAnApiKeyAuthorizationSchemeAuthenticatesThroughTheMiddleware(): void
    {
        $created = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'Scheme']);
        $request = Request::create('/x', 'GET');
        $request->headers->set('Authorization', 'ApiKey ' . $created['plain']);

        $response = $this->apiKeyMiddleware()->handle($request, static fn(): Response => new Response('reached'));

        self::assertInstanceOf(Response::class, $response);
        self::assertSame('reached', $response->getContent());
        self::assertSame(self::USER, $request->attributes->get('auth.user.uuid'));
    }

    public function testAnUnknownXApiKeyIsInvalidCredentialsNotMissingOnes(): void
    {
        $response = $this->apiKeyMiddleware()->handle(
            $this->requestWith('not-a-real-key'),
            static fn(): Response => new Response('reached')
        );

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Invalid credentials', (string) $response->getContent());
    }

    public function testTheMiddlewareIgnoresXApiKeyWhenTheApiKeyProviderIsNotConfigured(): void
    {
        $created = ApiKeyService::create($this->context, ['user_uuid' => self::USER, 'name' => 'JwtOnly']);
        $manager = new AuthenticationManager($this->authProvider());
        $middleware = new AuthMiddleware($manager, null, ['jwt'], [], $this->context);

        $response = $middleware->handle(
            $this->requestWith($created['plain']),
            static fn(): Response => new Response('reached')
        );

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Authentication required', (string) $response->getContent());
    }

    private function apiKeyMiddleware(): AuthMiddleware
    {
        $manager = new AuthenticationManager($this->authProvider());
        $manager->registerProvider('api_key', $this->authProvider());

        return new AuthMiddleware($manager, null, ['api_key'], [], $this->context);
    }

    // ── Harness ──

    /** @return array{plain: string, key: ApiKey} */
    // ── CLI: apikey:create --binding ──

    public function testTheCliCreatesABoundKey(): void
    {
        $tester = $this->cli();
        $exit = $tester->execute(['--user' => self::USER, '--name' => 'CLI', '--binding' => 'tenant:A']);

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        self::assertStringContainsString('Binding: tenant:A', $tester->getDisplay());
        $key = ApiKey::query($this->context)->where('name', 'CLI')->first();
        self::assertInstanceOf(ApiKey::class, $key);
        self::assertSame('tenant', $key->binding_type);
        self::assertSame('A', $key->binding_id);
    }

    public function testTheCliRejectsAMalformedBinding(): void
    {
        $tester = $this->cli();
        $exit = $tester->execute(['--user' => self::USER, '--name' => 'CLI', '--binding' => 'no-colon']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('--binding', $tester->getDisplay());
        self::assertNull(ApiKey::query($this->context)->where('name', 'CLI')->first());
    }

    public function testTheCliRefusesABindingTypeThatIsNotEnforced(): void
    {
        $this->provider->enforcingNow = false;
        $tester = $this->cli();
        $exit = $tester->execute(['--user' => self::USER, '--name' => 'CLI', '--binding' => 'tenant:A']);

        self::assertSame(Command::FAILURE, $exit);
        self::assertNull(ApiKey::query($this->context)->where('name', 'CLI')->first());
    }

    public function testTheCliCreatesAnUnboundKeyWithoutTheOption(): void
    {
        $tester = $this->cli();
        $exit = $tester->execute(['--user' => self::USER, '--name' => 'CLI']);

        self::assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $key = ApiKey::query($this->context)->where('name', 'CLI')->first();
        self::assertInstanceOf(ApiKey::class, $key);
        self::assertFalse($key->isBound());
    }

    private function cli(): CommandTester
    {
        return new CommandTester(new CreateCommand($this->context->getContainer(), $this->context));
    }

    private function createBound(string $id): array
    {
        return ApiKeyService::create($this->context, [
            'user_uuid' => self::USER,
            'name' => 'Bound ' . $id,
            'binding' => new Binding('tenant', $id),
        ]);
    }

    private function authProvider(): ApiKeyAuthenticationProvider
    {
        $provider = new ApiKeyAuthenticationProvider($this->context);
        $provider->setUserProvider((new InMemoryUserProvider())->add(
            new UserIdentity(self::USER, email: 'bound@example.com', username: 'bound', status: 'active')
        ));

        return $provider;
    }

    private function requestWith(string $plain): Request
    {
        $request = Request::create('/x', 'GET');
        $request->headers->set('X-API-Key', $plain);

        return $request;
    }

    /** Layer a registry over the booted container, so ApiKeyService and the provider both see it. */
    private function useRegistry(BindingRegistry $registry): void
    {
        $container = $this->app->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $this->context->setContainer($container->with([BindingRegistry::class => $registry]));
    }

    private function pdo(): \PDO
    {
        return $this->app->getContainer()->get('database')->getPDO();
    }

    private function bootFramework(): void
    {
        $this->appPath = sys_get_temp_dir() . '/glueful-bound-apikey-' . uniqid();
        $configPath = $this->appPath . '/config';
        mkdir($configPath, 0755, true);

        file_put_contents(
            $configPath . '/app.php',
            "<?php\nreturn ['name'=>'T','version_full'=>'1.0.0','env'=>'testing','debug'=>true];"
        );
        file_put_contents(
            $configPath . '/database.php',
            "<?php\nreturn ['engine'=>'sqlite','sqlite'=>['primary'=>':memory:'],'pooling'=>['enabled'=>false]];"
        );
        file_put_contents(
            $configPath . '/cache.php',
            "<?php\nreturn ['enabled'=>true,'default'=>'array','stores'=>['array'=>['driver'=>'array']]];"
        );
        file_put_contents($configPath . '/security.php', "<?php\nreturn ['csrf'=>['enabled'=>false]];");
        file_put_contents($configPath . '/session.php', "<?php\nreturn ['jwt_key'=>'test'];");

        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);
        $this->context = $this->app->getContainer()->get(ApplicationContext::class);
    }

    private function createSchemaInline(): void
    {
        $connection = $this->app->getContainer()->get('database');

        // Pre-seed BaseRepository's static shared connection so ApiKeyService reuses the SAME
        // in-memory PDO (see ApiKeyAuthenticationTest).
        new class ($connection, $this->context) extends \Glueful\Repository\BaseRepository {
            public function getTableName(): string
            {
                return 'api_keys';
            }
        };

        $connection->getPDO()->exec('
            CREATE TABLE api_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                uuid VARCHAR(12) NOT NULL UNIQUE,
                user_uuid VARCHAR(12) NOT NULL,
                name VARCHAR(255) NOT NULL,
                key_prefix VARCHAR(24) NOT NULL,
                key_hash VARCHAR(64) NOT NULL UNIQUE,
                scopes TEXT NULL,
                allowed_ips TEXT NULL,
                expires_at TIMESTAMP NULL,
                rotated_from_id INTEGER NULL,
                revoked_at TIMESTAMP NULL,
                binding_type VARCHAR(32) NULL,
                binding_id VARCHAR(64) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
    }
}
