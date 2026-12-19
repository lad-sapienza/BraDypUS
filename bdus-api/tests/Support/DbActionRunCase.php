<?php

namespace Tests\Support;

use DB\DB;
use DB\System\Manage;
use DbAction\ActionError;
use DbAction\Registry;
use DbAction\Runner;

/**
 * Running database actions with real functions. One subclass per engine; each runs only when its
 * test container is reachable (`test.sh --unit --db=pgsql|mysql`) and skips itself otherwise.
 * Everything it creates in the shared test database is dropped again.
 */
abstract class DbActionRunCase extends BdusTestCase
{
    private const SYSTEM = [
        'bdus_users', 'bdus_groups', 'bdus_user_groups', 'bdus_versions', 'bdus_vocabularies',
        'bdus_db_actions', 'bdus_db_action_log',
    ];
    private const SYSTEM_FIELDS = ['updated_at' => 'TIMESTAMP', 'updated_by' => 'INTEGER'];

    private static ?DB $live = null;
    /** @var string[] tables this class created, to drop afterwards */
    private static array $created = [];

    /** 'pgsql' or 'mysql' */
    abstract protected static function engine(): string;

    /** @return array<string,string> function name => everything after `CREATE FUNCTION name` */
    abstract protected static function functions(): array;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$live = null;
        self::$created = [];

        $engine = static::engine();
        try {
            $db = new DB('db_action_run', [
                'db_engine' => $engine, 'db_host' => $engine === 'pgsql' ? 'postgres' : 'mariadb',
                'db_port' => $engine === 'pgsql' ? 5432 : 3306,
                'db_name' => 'bdus_test', 'db_username' => 'bdus', 'db_password' => 'bdus_test_pw',
            ]);
            $db->setLog(static::$log);
            $db->query('SELECT 1');
        } catch (\Throwable) {
            return;
        }
        self::$live = $db;

        $manage = new Manage($db);
        foreach (self::SYSTEM as $table) {
            if (!$manage->tableExists($table)) {
                $manage->createTable($table);
                self::$created[] = $table;
            }
        }
        $serial = $engine === 'pgsql' ? 'SERIAL PRIMARY KEY' : 'INTEGER AUTO_INCREMENT PRIMARY KEY';
        $db->exec('DROP TABLE IF EXISTS items');
        $db->exec('DROP TABLE IF EXISTS tags');
        $db->exec("CREATE TABLE items (id {$serial}, creator INTEGER, name TEXT, status TEXT, description TEXT, score TEXT, email_addr TEXT, geo_data TEXT, ref_code TEXT, birth_date TEXT, lang_code TEXT, category TEXT, cat_ref INTEGER, updated_at TIMESTAMP NULL, updated_by INTEGER)");
        $db->exec("CREATE TABLE tags (id {$serial}, label TEXT, id_link INTEGER)");
        array_push(self::$created, 'items', 'tags');

        foreach (static::functions() as $name => $definition) {
            $db->exec("DROP FUNCTION IF EXISTS {$name}");
            $db->exec("CREATE FUNCTION {$name}{$definition}");
        }
        foreach (self::SYSTEM_FIELDS as $field => $type) {
            static::$cfg->setFld('items', $field, [
                'name' => $field, 'label' => $field, 'type' => 'text', 'db_type' => $type,
                'readonly' => true, 'auto' => $field,
            ]);
        }
        // The restore test goes through the Record controller, which uses static::$db.
        static::$db = $db;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$live) {
            foreach (array_keys(static::functions()) as $name) {
                self::$live->exec("DROP FUNCTION IF EXISTS {$name}");
            }
            foreach (array_reverse(self::$created) as $table) {
                self::$live->exec("DROP TABLE IF EXISTS {$table}");
            }
            foreach (array_keys(self::SYSTEM_FIELDS) as $field) {
                static::$cfg->deleteFld('items', $field);
            }
        }
        \Auth\Authorization::setAppStatus(null);
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        if (!self::$live) {
            $this->markTestSkipped(static::engine() . ' not reachable — run via test.sh --unit --db=' . static::engine());
        }
        foreach (['items', 'tags', 'bdus_versions', 'bdus_db_actions', 'bdus_db_action_log', 'bdus_vocabularies', 'bdus_user_groups', 'bdus_users', 'bdus_groups'] as $t) {
            self::$live->exec("DELETE FROM {$t}");
        }
        self::$live->exec("INSERT INTO items (id, creator, name, status) VALUES (1, 1, 'one', 'new'), (2, 1, 'two', 'new')");
        self::$live->exec("INSERT INTO tags (id, label, id_link) VALUES (1, 'a', 1)");
        self::$live->exec("INSERT INTO bdus_users (id, name, email, password, privilege) VALUES (1, 'Ada', 'ada@example.test', 'x', 1)");
        self::$live->exec("INSERT INTO bdus_groups (id, name) VALUES (7, 'Diggers')");
        self::$live->exec("INSERT INTO bdus_user_groups (user_id, group_id) VALUES (1, 7)");
        $this->actAs(1);
        \Auth\Authorization::setAppStatus(null);
    }

    private function actAs(int $level, array $extra = []): void
    {
        \Auth\CurrentUser::set($extra + ['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.test', 'privilege' => $level, 'app' => 'test']);
    }

    private function registry(): Registry
    {
        return new Registry(self::$live, static::$cfg);
    }

    private function runner(): Runner
    {
        return new Runner(self::$live, static::$cfg, $this->registry(), static::$log);
    }

    private function register(string $fn, array $over = []): int
    {
        return $this->registry()->create($over + ['fn' => $fn, 'label' => $fn, 'tb' => 'items', 'scope' => 'record'])['id'];
    }

    private function rows(string $sql): array
    {
        return self::$live->query($sql, [], 'read') ?: [];
    }

    private function statusOf(int $id): ?string
    {
        return $this->rows("SELECT status FROM items WHERE id = {$id}")[0]['status'] ?? null;
    }

    private function assertRefused(string $code, callable $run): ActionError
    {
        try {
            $run();
        } catch (ActionError $e) {
            $this->assertSame($code, $e->errorCode, (string) $e->detail);
            return $e;
        }
        $this->fail("expected {$code}");
    }

    public function testRunChangesTheRecordAndKeepsItsEarlierState(): void
    {
        $id = $this->register('bda_mark', ['params' => [['name' => 'value', 'label' => 'V', 'type' => 'text', 'required' => true]]]);
        $result = $this->runner()->runOnRecord($id, 1, ['value' => "it's done"]);

        $this->assertSame(['changed' => 1, 'message' => 'marked by Ada'], $result);
        $this->assertSame("it's done", $this->statusOf(1));
        $this->assertSame('new', $this->statusOf(2), 'only the record asked for');

        $row = $this->rows('SELECT updated_at, updated_by FROM items WHERE id = 1')[0];
        $this->assertSame(1, (int) $row['updated_by']);
        $this->assertNotNull($row['updated_at']);

        $versions = $this->rows('SELECT * FROM bdus_versions');
        $this->assertCount(1, $versions);
        $this->assertSame('update', $versions[0]['operation']);
        $content = json_decode($versions[0]['content'], true);
        $this->assertSame('new', $content['core']['status']);
        $this->assertSame('a', $content['plugins']['tags'][0]['label']);

        $log = $this->runner()->history(1, 10);
        $this->assertSame(1, $log['total']);
        $this->assertSame('success', $log['rows'][0]['status']);
        $this->assertSame([1], $log['rows'][0]['ids']);
        $this->assertSame("it's done", $log['rows'][0]['params']['value']);
        $this->assertSame('Ada', $log['rows'][0]['user_name']);

        // …and the version restores
        $this->callController(
            $this->makeController('Bdus\\Controllers\\Record', [], ['version_id' => (int) $versions[0]['id'], 'fields' => ['status']]),
            'restoreVersion'
        );
        $this->assertSame('new', $this->statusOf(1));
    }

    public function testTheEndpointsListAndRunAnAction(): void
    {
        $action = $this->register('bda_mark', ['params' => [['name' => 'value', 'label' => 'V', 'type' => 'text']]]);
        $call = fn(string $method, array $get, array $post = []) => $this->callController(
            $this->makeController('Bdus\\Controllers\\DbActions', $get, $post),
            $method
        );

        $this->assertSame([$action], array_column($call('listAvailable', ['tb' => 'items'])['actions'], 'id'));
        $this->assertSame('parameter_missing', $call('runAction', ['action' => $action])['code']);

        $res = $call('runAction', ['action' => $action], ['id' => 1, 'params' => ['value' => 'done']]);
        $this->assertSame(['status' => 'success', 'code' => 'ok_db_action_run', 'changed' => 1, 'message' => 'marked by Ada'], $res);
        $this->assertSame('done', $this->statusOf(1));
        $this->assertSame(1, $call('listLog', [])['total']);
    }

    private function registerGroup(array $over = []): int
    {
        return $this->register('bda_all', $over + [
            'scope'  => 'group',
            'params' => [['name' => 'value', 'label' => 'V', 'type' => 'text', 'required' => true]],
        ]);
    }

    public function testAGroupActionRunsOnEveryMatchOfTheSearch(): void
    {
        self::$live->exec("INSERT INTO items (id, creator, name, status) VALUES (3, 1, 'three', 'done')");
        $id     = $this->registerGroup();
        $search = ['filter' => ['status' => ['_eq' => 'new']]];

        $this->assertSame(['count' => 2, 'max_records' => 500], $this->runner()->preview($id, $search));
        $result = $this->runner()->runOnSelection($id, $search, 2, ['value' => 'moved']);

        $this->assertSame(['changed' => 2, 'message' => 'all'], $result);
        $this->assertSame(['moved', 'moved', 'done'], array_column($this->rows('SELECT status FROM items ORDER BY id'), 'status'));
        $this->assertSame([1, 2], array_map(fn($v) => (int) $v['rowid'], $this->rows('SELECT rowid FROM bdus_versions ORDER BY rowid')));
        $this->assertSame([1, 1, null], array_map(
            fn($r) => $r['updated_by'] === null ? null : (int) $r['updated_by'],
            $this->rows('SELECT updated_by FROM items ORDER BY id')
        ));
        $log = $this->runner()->history(1, 1)['rows'][0];
        $this->assertSame([1, 2], $log['ids']);
        $this->assertSame(2, (int) $log['n_records']);
    }

    public function testOnlyTheRecordsThatChangeAreVersioned(): void
    {
        $this->runner()->runOnSelection($this->registerGroup(), ['search_type' => 'all'], 2, ['value' => 'new']);
        $this->assertSame([], $this->rows('SELECT id FROM bdus_versions'));
    }

    public function testAGroupRunIsRefusedWhenTheNumberIsNotTheConfirmedOne(): void
    {
        $id  = $this->registerGroup();
        $run = fn(mixed $expected) => fn() => $this->runner()->runOnSelection($id, ['search_type' => 'all'], $expected, ['value' => 'x']);

        $this->assertSame('2', $this->assertRefused('count_changed', $run(3))->detail);
        $this->assertRefused('parameter_missing', $run(null));
        $this->assertRefused('count_changed', fn() => $this->runner()->runOnSelection($id, ['filter' => ['status' => ['_eq' => 'none']]], 1, ['value' => 'x']));

        self::$live->exec('UPDATE bdus_db_actions SET max_records = 1');
        $this->assertRefused('too_many_records', $run(2));
        $this->assertSame(['count' => 2, 'max_records' => 1], $this->runner()->preview($id, ['search_type' => 'all']));
        $this->assertSame('new', $this->statusOf(1));
    }

    public function testTheScopeOfAnActionIsKept(): void
    {
        $group  = $this->registerGroup();
        $record = $this->register('bda_nothing');
        $this->assertRefused('invalid_parameters', fn() => $this->runner()->runOnRecord($group, 1, ['value' => 'x']));
        $this->assertRefused('invalid_parameters', fn() => $this->runner()->runOnSelection($record, ['search_type' => 'all'], 2, null));
        $this->assertRefused('invalid_parameters', fn() => $this->runner()->preview($record, ['search_type' => 'all']));
    }

    public function testTheGroupEndpoints(): void
    {
        $id     = $this->registerGroup();
        $call   = fn(string $method, array $post) => $this->callController(
            $this->makeController('Bdus\\Controllers\\DbActions', ['action' => $id], $post),
            $method
        );
        $search = ['search_type' => 'fast', 'search' => 'two'];

        $this->assertSame(['status' => 'success', 'count' => 1, 'max_records' => 500], $call('previewAction', ['search' => $search]));
        $res = $call('runAction', ['search' => $search, 'expected_count' => 1, 'params' => ['value' => 'x']]);
        $this->assertSame('ok_db_action_run', $res['code'], json_encode($res));
        $this->assertSame(['new', 'x'], array_column($this->rows('SELECT status FROM items ORDER BY id'), 'status'));
    }

    public function testNothingChangedMeansNoVersion(): void
    {
        $this->assertSame(0, $this->runner()->runOnRecord($this->register('bda_nothing'), 1, null)['changed']);
        $this->assertSame([], $this->rows('SELECT id FROM bdus_versions'));
        $this->assertNull($this->rows('SELECT updated_by FROM items WHERE id = 1')[0]['updated_by']);
    }

    public function testAChangeOfAPluginRowIsAChangeOfTheRecord(): void
    {
        $this->assertSame(1, $this->runner()->runOnRecord($this->register('bda_retag'), 1, null)['changed']);
        $content = json_decode($this->rows('SELECT content FROM bdus_versions')[0]['content'], true);
        $this->assertSame('a', $content['plugins']['tags'][0]['label']);
    }

    public function testADeletedRecordIsRecoverable(): void
    {
        $this->assertSame(1, $this->runner()->runOnRecord($this->register('bda_remove'), 1, null)['changed']);
        $version = $this->rows('SELECT id, operation FROM bdus_versions')[0];
        $this->assertSame('delete', $version['operation']);

        $this->callController(
            $this->makeController('Bdus\\Controllers\\Record', [], ['version_id' => (int) $version['id']]),
            'restoreVersion'
        );
        $this->assertSame('new', $this->statusOf(1));
    }

    public function testAnErrorRollsEverythingBackAndIsLogged(): void
    {
        $id = $this->register('bda_fail');
        $error = $this->assertRefused('db_action_function_error', fn() => $this->runner()->runOnRecord($id, 1, null));

        $this->assertSame('Not this one', $error->detail);
        $this->assertSame('new', $this->statusOf(1));
        $this->assertSame([], $this->rows('SELECT id FROM bdus_versions'));
        $this->assertSame('db_action_function_error', $this->runner()->history(1, 10)['rows'][0]['status']);
    }

    public function testAVersionThatCannotBeSavedAbortsTheAction(): void
    {
        $id = $this->register('bda_nothing');
        $change = $this->register('bda_retag');
        self::$live->exec('ALTER TABLE bdus_versions RENAME TO bdus_versions_away');
        try {
            $this->assertSame(0, $this->runner()->runOnRecord($id, 1, null)['changed']);
            $this->assertRefused('db_action_failed', fn() => $this->runner()->runOnRecord($change, 1, null));
        } finally {
            self::$live->exec('ALTER TABLE bdus_versions_away RENAME TO bdus_versions');
        }
        $this->assertSame('a', $this->rows('SELECT label FROM tags WHERE id = 1')[0]['label']);
    }

    public function testTheTimeLimitStopsTheFunction(): void
    {
        $id = $this->register('bda_slow', ['timeout_s' => 1]);
        $this->assertRefused('db_action_timeout', fn() => $this->runner()->runOnRecord($id, 1, null));
        $this->assertSame('new', $this->statusOf(1));
        // the limit does not stay on the connection
        self::$live->query($this->sleepSql(), [], 'read');
        $this->assertSame('new', $this->statusOf(1));
    }

    abstract protected function sleepSql(): string;

    public function testWhoMayRun(): void
    {
        $admin = $this->register('bda_nothing');
        $super = $this->register('bda_retag', ['min_level' => 1]);
        $run = fn(int $action) => fn() => $this->runner()->runOnRecord($action, 1, null);

        $this->actAs(10);
        $this->assertSame(['bda_nothing'], array_column($this->runner()->available('items'), 'fn'));
        $this->assertRefused('not_enough_privilege', $run($super));

        $this->actAs(20);
        $this->assertSame([], $this->runner()->available('items'));
        $this->assertRefused('not_enough_privilege', $run($admin));

        $this->actAs(1, ['id' => 0, 'is_api_key' => true]);
        $this->assertRefused('not_enough_privilege', $run($admin));

        $this->actAs(1);
        \Auth\Authorization::setAppStatus('frozen');
        $this->assertRefused('not_enough_privilege', $run($admin));
        \Auth\Authorization::setAppStatus('off');
        $this->assertSame(0, $this->runner()->runOnRecord($admin, 1, null)['changed']);
        $this->actAs(10);
        $this->assertRefused('not_enough_privilege', $run($admin));
    }

    public function testWhatCannotRun(): void
    {
        $id = $this->register('bda_nothing');
        $this->assertRefused('db_action_not_found', fn() => $this->runner()->runOnRecord(999, 1, null));
        $this->assertRefused('record_not_found', fn() => $this->runner()->runOnRecord($id, 999, null));
        $this->assertRefused('invalid_parameters', fn() => $this->runner()->runOnRecord($id, 1, ['x' => 1]));

        self::$live->exec('UPDATE bdus_db_actions SET enabled = 0');
        $this->assertRefused('db_action_disabled', fn() => $this->runner()->runOnRecord($id, 1, null));

        self::$live->exec("UPDATE bdus_db_actions SET enabled = 1, fn = 'bda_gone'");
        $this->assertRefused('function_missing', fn() => $this->runner()->runOnRecord($id, 1, null));
        $this->assertSame([], $this->runner()->available('items'));
    }

    public function testParameterValues(): void
    {
        self::$live->exec("INSERT INTO bdus_vocabularies (voc, def) VALUES ('colours', 'red')");
        $id = $this->register('bda_nothing', ['params' => [
            ['name' => 'n', 'label' => 'n', 'type' => 'number'],
            ['name' => 'b', 'label' => 'b', 'type' => 'boolean'],
            ['name' => 'd', 'label' => 'd', 'type' => 'date'],
            ['name' => 's', 'label' => 's', 'type' => 'select', 'options' => [['value' => 3, 'label' => 'Three']]],
            ['name' => 'u', 'label' => 'u', 'type' => 'user'],
            ['name' => 'v', 'label' => 'v', 'type' => 'vocabulary', 'vocabulary' => 'colours'],
            ['name' => 'r', 'label' => 'r', 'type' => 'text', 'required' => true],
        ]]);
        $this->runner()->runOnRecord($id, 1, ['n' => '2.5', 'b' => false, 'd' => '2026-12-10', 's' => '3', 'u' => '1', 'v' => 'red', 'r' => 'x']);
        $this->assertSame(
            ['n' => 2.5, 'b' => false, 'd' => '2026-12-10', 's' => 3, 'u' => 1, 'v' => 'red', 'r' => 'x'],
            $this->runner()->history(1, 1)['rows'][0]['params']
        );

        $this->assertRefused('parameter_missing', fn() => $this->runner()->runOnRecord($id, 1, []));
        foreach (['n' => 'two', 'b' => 'maybe', 'd' => '2026-02-30', 's' => 4, 'u' => 99, 'v' => 'blue', 'r' => ['x']] as $name => $bad) {
            $error = $this->assertRefused('invalid_parameters', fn() => $this->runner()->runOnRecord($id, 1, [$name => $bad] + ['r' => 'x']));
            $this->assertSame("params.{$name}", $error->detail);
        }
    }
}
