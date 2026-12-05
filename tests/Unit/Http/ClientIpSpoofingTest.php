<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Http;

use Glueful\Helpers\Utils;
use Glueful\Http\RequestContext;
use Glueful\Http\ServerRequestFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * RequestContext::getClientIp() (the IP stored on sessions and sent in auth-failure events) and
 * Utils::getClientIp() took the first X-Forwarded-For / X-Real-IP / Client-IP entry from any
 * client, so a caller could record whatever address it liked. Forwarding headers now count only
 * from a configured trusted proxy, as in Symfony's Request::getClientIp().
 */
final class ClientIpSpoofingTest extends TestCase
{
    private const HEADERS = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        Request::setTrustedProxies([], self::HEADERS);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        Request::setTrustedProxies([], self::HEADERS);
    }

    public function testForwardingHeadersFromAnUntrustedClientAreIgnored(): void
    {
        $server = $this->server('203.0.113.7');

        self::assertSame('203.0.113.7', $this->context($server)->getClientIp());

        $_SERVER = $server;
        self::assertSame('203.0.113.7', Utils::getClientIp());
    }

    public function testATrustedProxysForwardedForIsHonoured(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], self::HEADERS);
        $server = $this->server('10.0.0.1');

        self::assertSame('198.51.100.25', $this->context($server)->getClientIp());

        $_SERVER = $server;
        self::assertSame('198.51.100.25', Utils::getClientIp());
    }

    /**
     * @return array<string, string>
     */
    private function server(string $remoteAddr): array
    {
        return [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'SERVER_NAME' => 'example.test',
            'REMOTE_ADDR' => $remoteAddr,
            'HTTP_X_FORWARDED_FOR' => '198.51.100.25',
            'HTTP_X_REAL_IP' => '198.51.100.26',
            'HTTP_CLIENT_IP' => '198.51.100.27',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.28',
        ];
    }

    /**
     * @param array<string, string> $server
     */
    private function context(array $server): RequestContext
    {
        return new RequestContext(ServerRequestFactory::fromSymfony(new Request(server: $server)));
    }
}
