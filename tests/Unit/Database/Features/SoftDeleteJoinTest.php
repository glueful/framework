<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Features;

use Glueful\Database\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The soft-delete filter names the primary table's `deleted_at`, so a join with another table
 * that also has `deleted_at` is not ambiguous (SQLite and PostgreSQL both reject an unqualified
 * reference), and an aliased primary table is still filtered.
 *
 * Runs on SQLite by default; set GLUEFUL_TEST_DB_DRIVER=pgsql or mysql to run it on a server.
 */
final class SoftDeleteJoinTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $this->conn = new Connection(self::config());
        $schema = $this->conn->getSchemaBuilder();
        $schema->dropTableIfExists('member_profiles');
        $schema->dropTableIfExists('members');
        $schema->createTable('members', function ($table) {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('name', 50);
            $table->timestamp('deleted_at')->nullable();
        });
        $schema->createTable('member_profiles', function ($table) {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->bigInteger('member_id');
            $table->string('bio', 50);
            $table->timestamp('deleted_at')->nullable();
        });

        $this->conn->table('members')->insert(['id' => 1, 'name' => 'kept']);
        $this->conn->table('members')->insert(['id' => 2, 'name' => 'gone', 'deleted_at' => '2026-01-01 00:00:00']);
        $this->conn->table('member_profiles')->insert(['member_id' => 1, 'bio' => 'a']);
        $this->conn->table('member_profiles')->insert(['member_id' => 2, 'bio' => 'b']);
    }

    public function testAJoinWithAnotherSoftDeletableTableIsNotAmbiguous(): void
    {
        $rows = $this->conn->table('members')
            ->select(['members.name', 'member_profiles.bio'])
            ->join('member_profiles', 'member_profiles.member_id', '=', 'members.id')
            ->get();

        self::assertSame([['name' => 'kept', 'bio' => 'a']], $rows);
    }

    public function testAnAliasedPrimaryTableIsStillFiltered(): void
    {
        $rows = $this->conn->table('members m')
            ->select(['m.name', 'p.bio'])
            ->join('member_profiles p', 'p.member_id', '=', 'm.id')
            ->get();

        self::assertSame([['name' => 'kept', 'bio' => 'a']], $rows);
    }

    public function testTheAsAliasFormIsStillFiltered(): void
    {
        $rows = $this->conn->table('members as m')->select(['m.name'])->get();

        self::assertSame([['name' => 'kept']], $rows);
    }

    public function testWithTrashedAndOnlyTrashedStillWorkOnAJoin(): void
    {
        $all = $this->conn->table('members')
            ->select(['members.name'])
            ->join('member_profiles', 'member_profiles.member_id', '=', 'members.id')
            ->withTrashed()
            ->get();
        $trashed = $this->conn->table('members')
            ->select(['members.name'])
            ->join('member_profiles', 'member_profiles.member_id', '=', 'members.id')
            ->onlyTrashed()
            ->get();

        self::assertCount(2, $all);
        self::assertSame([['name' => 'gone']], $trashed);
    }

    protected function tearDown(): void
    {
        $schema = $this->conn->getSchemaBuilder();
        $schema->dropTableIfExists('member_profiles');
        $schema->dropTableIfExists('members');
    }

    /** @return array<string, mixed> */
    private static function config(): array
    {
        $driver = getenv('GLUEFUL_TEST_DB_DRIVER');
        if ($driver === 'pgsql') {
            return ['engine' => 'pgsql', 'pooling' => ['enabled' => false], 'pgsql' => [
                'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
                'db' => getenv('DB_PGSQL_DATABASE') ?: 'glueful_test',
                'user' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
                'pass' => getenv('DB_PGSQL_PASSWORD') ?: '',
                'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
            ]];
        }
        if ($driver === 'mysql') {
            return ['engine' => 'mysql', 'pooling' => ['enabled' => false], 'mysql' => [
                'host' => getenv('DB_MYSQL_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('DB_MYSQL_PORT') ?: 3306),
                'db' => getenv('DB_MYSQL_DATABASE') ?: 'glueful_test',
                'user' => getenv('DB_MYSQL_USERNAME') ?: 'root',
                'pass' => getenv('DB_MYSQL_PASSWORD') ?: '',
            ]];
        }

        return ['engine' => 'sqlite', 'sqlite' => ['primary' => ':memory:'], 'pooling' => ['enabled' => false]];
    }

    public function testAPlainSingleTableQueryIsUnchanged(): void
    {
        self::assertSame(1, $this->conn->table('members')->count());
        self::assertSame(2, $this->conn->table('members')->withTrashed()->count());
    }
}
