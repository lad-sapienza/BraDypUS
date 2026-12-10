<?php

namespace Tests\Integration;

use DB\DB;
use DbAction\FunctionCatalog;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DbAction\FunctionCatalog on a real PostgreSQL and MariaDB: which functions fit an action.
 *
 * Each case runs only when its test container is reachable (`test.sh --unit --db=pgsql|mysql`)
 * and skips itself otherwise.
 */
class DbActionCatalogTest extends TestCase
{
    private ?DB $db = null;

    private const FUNCTIONS = [
        'pgsql' => [
            'bdt_record'  => '(p_id bigint, p jsonb, c jsonb) returns jsonb language sql as $$ select c $$',
            'bdt_group'   => '(p_ids bigint[], p jsonb, c jsonb) returns jsonb language sql as $$ select c $$',
            'bdt_short'   => '(p_id bigint, p jsonb) returns jsonb language sql as $$ select p $$',
            'bdt_returns' => '(p_id bigint, p jsonb, c jsonb) returns text language sql as $$ select c::text $$',
            'bdt_int'     => '(p_id int, p jsonb, c jsonb) returns jsonb language sql as $$ select c $$',
        ],
        'mysql' => [
            'bdt_record'  => '(p_id bigint, p json, c json) returns json deterministic return c',
            'bdt_group'   => '(p_ids json, p json, c json) returns json deterministic return c',
            'bdt_short'   => '(p_id bigint, p json) returns json deterministic return p',
            'bdt_returns' => '(p_id bigint, p json, c json) returns int deterministic return 1',
            'bdt_int'     => '(p_id int, p json, c json) returns json deterministic return c',
        ],
    ];

    public static function engines(): array
    {
        return ['PostgreSQL' => ['pgsql', 'postgres', 5432], 'MariaDB' => ['mysql', 'mariadb', 3306]];
    }

    protected function tearDown(): void
    {
        if ($this->db) {
            $this->drop($this->db->getEngine());
        }
    }

    #[DataProvider('engines')]
    public function testOnlyTheThreeArgumentJsonFunctionsFit(string $engine, string $host, int $port): void
    {
        $log = new Logger('t');
        $log->pushHandler(new NullHandler());
        try {
            $db = new DB('db_action_catalog', [
                'db_engine' => $engine, 'db_host' => $host, 'db_port' => $port,
                'db_name' => 'bdus_test', 'db_username' => 'bdus', 'db_password' => 'bdus_test_pw',
            ]);
            $db->setLog($log);
            $db->query('SELECT 1');
        } catch (\Throwable) {
            $this->markTestSkipped("{$engine} not reachable — run via test.sh --unit --db={$engine}");
        }
        $this->db = $db;
        $this->drop($engine);
        foreach (self::FUNCTIONS[$engine] as $name => $definition) {
            $db->exec("CREATE FUNCTION {$name}{$definition}");
        }

        $catalog = new FunctionCatalog($db);
        $found = array_values(array_filter($catalog->usable(), fn($f) => str_starts_with($f['name'], 'bdt_')));

        $this->assertSame(
            [['name' => 'bdt_group', 'scope' => 'group'], ['name' => 'bdt_record', 'scope' => 'record']],
            $found
        );
        $this->assertSame('ok', $catalog->check('bdt_record', 'record'));
        $this->assertSame('bad_signature', $catalog->check('bdt_record', 'group'));
        $this->assertSame('bad_signature', $catalog->check('bdt_int', 'record'));
        $this->assertSame('function_missing', $catalog->check('bdt_nothing', 'record'));
    }

    private function drop(string $engine): void
    {
        foreach (array_keys(self::FUNCTIONS[$engine]) as $name) {
            $this->db->exec("DROP FUNCTION IF EXISTS {$name}");
        }
    }
}
