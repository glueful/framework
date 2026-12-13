<?php

declare(strict_types=1);

namespace Glueful\Tests\Support\Auth;

use Glueful\Application;
use Glueful\Auth\Contracts\TwoFactorServiceInterface;
use Glueful\Auth\Contracts\UserProviderInterface;
use Glueful\Auth\UserIdentity;
use Glueful\Container\Definition\ValueDefinition;
use Glueful\Container\RebindableContainer;
use Glueful\Database\Connection;
use Glueful\Framework;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A booted app with the auth tables, one user (amy, password "secret-123") and, optionally, a
 * two-factor service, so authentication is tested through its routes and the real services.
 */
abstract class AuthAppTestCase extends TestCase
{
    protected const USER = 'u-amy0000001';
    protected const PASSWORD = 'secret-123';

    protected string $appPath;
    protected Application $app;
    protected InMemoryUserProvider $users;

    protected function setUp(): void
    {
        parent::setUp();

        $this->appPath = sys_get_temp_dir() . '/glueful-auth-app-' . uniqid('', true);
        mkdir($this->appPath . '/config', 0755, true);
        $this->writeConfig('app', [
            'name' => 'T',
            'version_full' => '1.0.0',
            'env' => 'testing',
            'debug' => true,
            'paths' => ['logs' => $this->appPath . '/logs/'],
        ]);
        $this->writeConfig('database', [
            'engine' => 'sqlite',
            'sqlite' => ['primary' => $this->appPath . '/test.sqlite'],
            'pooling' => ['enabled' => false],
        ]);
        $this->writeConfig('cache', [
            'enabled' => true,
            'default' => 'array',
            'stores' => ['array' => ['driver' => 'array']],
        ]);
        $this->writeConfig('session', ['jwt_key' => 'test-key-that-is-long-enough-for-hs256']);
        $this->beforeBoot();

        $this->app = Framework::create($this->appPath)->boot(allowReboot: true);

        $schema = $this->db()->getSchemaBuilder();
        $migrations = dirname(__DIR__, 3) . '/migrations/auth';
        require_once $migrations . '/001_CreateAuthSessionsTable.php';
        require_once $migrations . '/002_CreateAuthRefreshTokensTable.php';
        (new \Glueful\Migrations\CreateAuthSessionsTable())->up($schema);
        (new \Glueful\Migrations\CreateAuthRefreshTokensTable())->up($schema);

        $this->users = new InMemoryUserProvider();
        $this->setUserStatus('active');
        $this->bind(UserProviderInterface::class, $this->users);
    }

    /** Where a test writes the config it needs on top of the one above. */
    protected function beforeBoot(): void
    {
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->appPath, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->appPath);

        parent::tearDown();
    }

    protected function setUserStatus(string $status): void
    {
        $this->users->add(
            new UserIdentity(self::USER, email: 'amy@x.test', username: 'amy', status: $status),
            self::PASSWORD,
            'amy',
            'amy@x.test',
        );
    }

    /** Two-factor is on for the user; a login gets a challenge. */
    protected function enableTwoFactor(): void
    {
        $this->bind(TwoFactorServiceInterface::class, new class implements TwoFactorServiceInterface {
            public function isEnabled(string $userUuid): bool
            {
                return true;
            }

            public function beginLogin(array $user, ?string $preferredProvider = null): array
            {
                return ['token' => 'challenge', 'expires_in' => 300, 'delivered_to' => 'a**@x.test'];
            }
        });
    }

    protected function bind(string $id, object $service): void
    {
        $container = $this->app->getContainer();
        self::assertInstanceOf(RebindableContainer::class, $container);
        $container->load([$id => new ValueDefinition($id, $service)]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, data: array<string, mixed>}
     */
    protected function post(string $path, array $body, string $accessToken = ''): array
    {
        $response = $this->app->handle(Request::create($path, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ] + ($accessToken !== '' ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken] : []), content: json_encode($body, JSON_THROW_ON_ERROR)));
        $decoded = json_decode((string) $response->getContent(), true);

        return [
            'status' => $response->getStatusCode(),
            'data' => is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
        ];
    }

    protected function sessionCount(): int
    {
        return $this->db()->table('auth_sessions')->count();
    }

    protected function db(): Connection
    {
        return $this->app->getContainer()->get(Connection::class);
    }

    /** @param array<string, mixed> $config */
    protected function writeConfig(string $name, array $config): void
    {
        file_put_contents(
            $this->appPath . '/config/' . $name . '.php',
            "<?php\nreturn " . var_export($config, true) . ";\n"
        );
    }
}
