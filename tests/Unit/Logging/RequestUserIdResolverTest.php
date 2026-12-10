<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Logging;

use Glueful\Auth\AuthenticationService;
use Glueful\Auth\TokenManager;
use Glueful\Auth\UserIdentity;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Container\Container;
use Glueful\Container\Definition\FactoryDefinition;
use Glueful\Logging\RequestUserIdResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A log record's user_id is the identity already on the request. Resolving it used to build the
 * authentication service and validate the request's bearer token again, on every log record.
 */
final class RequestUserIdResolverTest extends TestCase
{
    public function testTheAuthenticatedIdentityOnTheRequest(): void
    {
        $request = Request::create('/');
        $request->attributes->set('auth.user', new UserIdentity(uuid: 'user-1'));

        self::assertSame('user-1', $this->resolverFor($request)());
    }

    public function testTheLegacyUserAttributeAsAnArrayOrAnObject(): void
    {
        $request = Request::create('/');
        $request->attributes->set('user', ['uuid' => 'user-2']);
        self::assertSame('user-2', $this->resolverFor($request)());

        $request->attributes->set('user', new class {
            public function getId(): string
            {
                return 'user-3';
            }
        });
        self::assertSame('user-3', $this->resolverFor($request)());
    }

    public function testABearerTokenTheRequestWasNeverAuthenticatedWithIsNotLookedUp(): void
    {
        $request = Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer some.jwt.token']);
        $built = [];
        $resolver = $this->resolverFor($request, [
            AuthenticationService::class => new FactoryDefinition(
                AuthenticationService::class,
                static function () use (&$built): object {
                    $built[] = AuthenticationService::class;
                    return new \stdClass();
                }
            ),
            TokenManager::class => new FactoryDefinition(
                TokenManager::class,
                static function () use (&$built): object {
                    $built[] = TokenManager::class;
                    return new \stdClass();
                }
            ),
        ]);

        self::assertNull($resolver());
        self::assertSame([], $built, 'logging must not build an auth service');
    }

    public function testNoRequestNoUser(): void
    {
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer(new Container());

        self::assertNull((new RequestUserIdResolver($context))());
    }

    /** @param array<string, mixed> $extra */
    private function resolverFor(Request $request, array $extra = []): RequestUserIdResolver
    {
        $context = ApplicationContext::forTesting(dirname(__DIR__, 3));
        $context->setContainer(new Container(['request' => $request] + $extra));

        return new RequestUserIdResolver($context);
    }
}
