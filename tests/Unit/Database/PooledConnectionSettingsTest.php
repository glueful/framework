<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database;

use Glueful\Database\ConnectionPoolManager;
use Glueful\Database\PdoConnector;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Pooled connections (pooling is on by default) built their DSN and PDO options with their own
 * copy of the code, which never got the pgsql sslmode/connect_timeout or the connect-timeout
 * option: a production `sslmode=require` was dropped for every pooled connection. Both paths now
 * open handles through PdoConnector.
 */
final class PooledConnectionSettingsTest extends TestCase
{
    private const PGSQL = [
        'host' => '127.0.0.1',
        'port' => 5432,
        'db' => 'app',
        'sslmode' => 'require',
        'timeout' => 3,
    ];

    public function testThePgsqlDsnCarriesSslModeAndConnectTimeout(): void
    {
        $dsn = (new PdoConnector())->dsn('pgsql', self::PGSQL);

        self::assertStringContainsString(';sslmode=require', $dsn);
        self::assertStringContainsString(';connect_timeout=3', $dsn);
    }

    public function testTheOptionsCarryTheConnectTimeout(): void
    {
        $options = (new PdoConnector())->options('mysql', ['timeout' => 3]);

        self::assertSame(3, $options[PDO::ATTR_TIMEOUT] ?? null);
        self::assertSame(PDO::ERRMODE_EXCEPTION, $options[PDO::ATTR_ERRMODE] ?? null);
    }

    public function testThePoolManagerOpensHandlesThroughTheConnector(): void
    {
        // Building a real pool connects (and in CLI may fork a maintenance worker), so pin the
        // seam: the manager keeps no DSN/options builder of its own and uses PdoConnector.
        $manager = new \ReflectionClass(ConnectionPoolManager::class);

        self::assertFalse($manager->hasMethod('buildDSN'));
        self::assertFalse($manager->hasMethod('buildPDOOptions'));

        $source = (string) file_get_contents((string) $manager->getFileName());
        self::assertStringContainsString('$connector->dsn(', $source);
        self::assertStringContainsString('$connector->options(', $source);
    }
}
