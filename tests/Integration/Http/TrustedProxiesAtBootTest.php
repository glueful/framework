<?php

declare(strict_types=1);

namespace Glueful\Tests\Integration\Http;

use Glueful\Application;
use Glueful\Framework;
use Glueful\Http\RequestContext;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * TRUSTED_PROXIES (security.trusted_proxies) was applied by the container's Request factory, which
 * never runs for a request handed to Application::handle(): a client behind a proxy was seen as
 * the proxy, by rate limits and everything else that asks for the client's address.
 */
final class TrustedProxiesAtBootTest extends TestCase
{
    private const HEADERS = Request::HEADER_X_FORWARDED_FOR;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Request::setTrustedProxies([], self::HEADERS);
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], self::HEADERS);
        foreach ($this->paths as $path) {
            exec('rm -rf ' . escapeshellarg($path));
        }
        parent::tearDown();
    }

    public function testTheClientBehindAConfiguredProxyIsSeen(): void
    {
        $app = $this->boot(['10.0.0.1']);
        $request = $this->requestThrough('10.0.0.1');

        $app->handle($request);

        self::assertSame('198.51.100.25', $request->getClientIp());
        self::assertSame(
            '198.51.100.25',
            $app->getContainer()->get(RequestContext::class)->getClientIp()
        );
        self::assertTrue($request->isSecure());
    }

    public function testACommaSeparatedStringIsAccepted(): void
    {
        $this->boot('10.0.0.1, 10.1.0.0/16');

        self::assertSame('198.51.100.25', $this->requestThrough('10.1.2.3')->getClientIp());
    }

    public function testForwardedHeadersFromAnyoneElseAreIgnored(): void
    {
        $this->boot(['10.0.0.1']);

        self::assertSame('203.0.113.7', $this->requestThrough('203.0.113.7')->getClientIp());
    }

    public function testClientsBehindAProxyDoNotShareARateLimit(): void
    {
        $app = $this->boot(['127.0.0.1']);
        $statuses = [];
        foreach (['198.51.100.1', '198.51.100.1', '198.51.100.2'] as $client) {
            $statuses[] = $app->handle($this->requestThrough('127.0.0.1', $client, '/limited'))->getStatusCode();
        }

        self::assertSame([200, 429, 200], $statuses);
    }

    /** An entry script that trusts its proxies itself, with nothing configured, keeps doing so. */
    public function testNoConfiguredProxyLeavesTheApplicationsOwnSettingAlone(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], self::HEADERS);

        $this->boot([]);

        self::assertSame(['10.0.0.1'], Request::getTrustedProxies());
    }

    public function testResetStaticsForgetsTheProxiesOfTheLastApp(): void
    {
        $this->boot(['10.0.0.1']);

        Framework::resetStatics();

        self::assertSame([], Request::getTrustedProxies());
    }

    private function requestThrough(string $proxy, string $client = '198.51.100.25', string $path = '/health'): Request
    {
        return Request::create($path, 'GET', server: [
            'REMOTE_ADDR' => $proxy,
            'HTTP_X_FORWARDED_FOR' => $client,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
    }

    /** @param list<string>|string $proxies */
    private function boot(array|string $proxies): Application
    {
        $path = sys_get_temp_dir() . '/glueful-trusted-proxies-' . uniqid('', true);
        $this->paths[] = $path;
        mkdir($path . '/config', 0755, true);
        mkdir($path . '/routes', 0755, true);
        $configs = [
            'app' => ['name' => 'T', 'env' => 'testing', 'debug' => true],
            'database' => [
                'engine' => 'sqlite',
                'sqlite' => ['primary' => ':memory:'],
                'pooling' => ['enabled' => false],
            ],
            'cache' => [
                'enabled' => true,
                'default' => 'array',
                'stores' => ['array' => ['driver' => 'array']],
            ],
            'session' => ['jwt_key' => 'test'],
            'security' => ['trusted_proxies' => $proxies, 'csrf' => ['enabled' => false]],
        ];
        foreach ($configs as $name => $config) {
            file_put_contents("$path/config/$name.php", "<?php\nreturn " . var_export($config, true) . ";\n");
        }
        file_put_contents($path . '/routes/api.php', <<<'PHP'
<?php
$router->get('/limited', static fn() => new \Symfony\Component\HttpFoundation\Response('ok'))
    ->middleware('rate_limit:1,60');
PHP);

        return Framework::create($path)->boot(allowReboot: true);
    }
}
