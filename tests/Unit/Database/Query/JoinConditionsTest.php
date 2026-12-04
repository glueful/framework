<?php

declare(strict_types=1);

namespace Glueful\Tests\Unit\Database\Query;

use Glueful\Database\Connection;
use Glueful\Database\Query\JoinConditions;
use PHPUnit\Framework\TestCase;

/**
 * The closure form of join() builds a multi-condition ON clause, so a LEFT JOIN can filter the
 * joined table (e.g. its soft-deleted rows) without dropping primary rows.
 *
 * Runs on SQLite by default; set GLUEFUL_TEST_DB_DRIVER=pgsql or mysql to run it on a server.
 */
final class JoinConditionsTest extends TestCase
{
    private Connection $conn;

    protected function setUp(): void
    {
        $this->conn = new Connection(self::config());
        $schema = $this->conn->getSchemaBuilder();
        $schema->dropTableIfExists('jc_profiles');
        $schema->dropTableIfExists('jc_members');
        $schema->createTable('jc_members', function ($table) {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->string('name', 50);
            $table->timestamp('deleted_at')->nullable();
        });
        $schema->createTable('jc_profiles', function ($table) {
            $table->bigInteger('id')->primary()->autoIncrement();
            $table->bigInteger('member_id');
            $table->string('bio', 50);
            $table->string('kind', 20);
            $table->timestamp('deleted_at')->nullable();
        });

        $this->conn->table('jc_members')->insert(['id' => 1, 'name' => 'ann']);
        $this->conn->table('jc_members')->insert(['id' => 2, 'name' => 'bob']);
        $this->conn->table('jc_profiles')->insert(['member_id' => 1, 'bio' => 'live', 'kind' => 'public']);
        $this->conn->table('jc_profiles')->insert([
            'member_id' => 2, 'bio' => 'gone', 'kind' => 'public', 'deleted_at' => '2026-01-01 00:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        $schema = $this->conn->getSchemaBuilder();
        $schema->dropTableIfExists('jc_profiles');
        $schema->dropTableIfExists('jc_members');
    }

    public function testALeftJoinFiltersTheJoinedTableInsideOnAndKeepsThePrimaryRow(): void
    {
        $rows = $this->conn->table('jc_members m')
            ->select(['m.name', 'p.bio'])
            ->leftJoin('jc_profiles p', function (JoinConditions $join) {
                $join->on('p.member_id', '=', 'm.id')->whereNull('p.deleted_at');
            })
            ->orderBy('m.id')
            ->get();

        self::assertSame([['name' => 'ann', 'bio' => 'live'], ['name' => 'bob', 'bio' => null]], $rows);
    }

    public function testAnInnerJoinWithAClosureDropsRowsThatFailTheOnClause(): void
    {
        $rows = $this->conn->table('jc_members')
            ->select(['jc_members.name'])
            ->join('jc_profiles', function (JoinConditions $join) {
                $join->on('jc_profiles.member_id', '=', 'jc_members.id')->whereNull('jc_profiles.deleted_at');
            })
            ->get();

        self::assertSame([['name' => 'ann']], $rows);
    }

    public function testValueConditionsAreBoundAheadOfWhereBindings(): void
    {
        $query = fn () => $this->conn->table('jc_members m')
            ->select(['m.name', 'p.bio'])
            ->leftJoin('jc_profiles p', function (JoinConditions $join) {
                $join->on('p.member_id', '=', 'm.id')->where('p.kind', '=', 'public')->whereNull('p.deleted_at');
            })
            ->where('m.name', '=', 'ann');

        self::assertSame([['name' => 'ann', 'bio' => 'live']], $query()->get());
        self::assertSame(1, $query()->count());
        self::assertSame(1, $query()->paginate(1, 10)['total']);
        self::assertSame(['public', 'ann'], $query()->getBindings());
    }

    public function testOrOnAndNotNullConditionsRender(): void
    {
        $sql = $this->conn->table('jc_members m')
            ->leftJoin('jc_profiles p', function (JoinConditions $join) {
                $join->on('p.member_id', '=', 'm.id')->orOn('p.id', '=', 'm.id')->whereNotNull('p.bio');
            })
            ->toSql();

        self::assertMatchesRegularExpression(
            '/LEFT JOIN .+ ON .p.\..member_id. = .m.\..id. OR .p.\..id. = .m.\..id. AND .p.\..bio. IS NOT NULL/',
            $sql
        );
    }

    public function testTheColumnFormStillWorksAndReportsJoins(): void
    {
        $query = $this->conn->table('jc_members')->join('jc_profiles', 'jc_profiles.member_id', '=', 'jc_members.id');

        self::assertTrue($query->hasJoins());
        self::assertFalse($this->conn->table('jc_members')->hasJoins());
        self::assertSame(2, $query->count());
    }

    public function testAClosureJoinRejectsAnOperatorOrSecondColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->conn->table('jc_members')->join('jc_profiles', fn (JoinConditions $j) => $j, '=');
    }

    public function testAColumnJoinRequiresAnOperatorAndSecondColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->conn->table('jc_members')->join('jc_profiles', 'jc_profiles.member_id');
    }

    public function testAClosureJoinNeedsAtLeastOneCondition(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->conn->table('jc_members')->leftJoin('jc_profiles', fn (JoinConditions $j) => $j);
    }

    public function testOperatorsAreAllowListed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->conn->table('jc_members')->leftJoin('jc_profiles', function (JoinConditions $join) {
            $join->on('jc_profiles.member_id', '= 1 OR 1 =', 'jc_members.id');
        });
    }

    public function testANullValueMustUseTheNullHelpers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->conn->table('jc_members')->leftJoin('jc_profiles', function (JoinConditions $join) {
            $join->on('jc_profiles.member_id', '=', 'jc_members.id')->where('jc_profiles.deleted_at', '=', null);
        });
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
}
