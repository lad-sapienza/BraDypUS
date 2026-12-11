<?php

namespace Tests\Integration;

use DB\DB;
use DB\System\Manage;
use Tests\Support\BdusTestCase;

/**
 * Find and replace keeps history: a version of every record it changes, saved in the same
 * transaction as the UPDATE.
 *
 * Runs on SQLite here and, in the subclasses, on PostgreSQL and MariaDB when their test container
 * is reachable (`test.sh --unit --db=pgsql|mysql`). Everything it creates there is dropped again.
 */
class SearchReplaceVersionsTest extends BdusTestCase
{
    private const SYSTEM = ['bdus_users', 'bdus_groups', 'bdus_user_groups', 'bdus_versions'];
    private const SYSTEM_FIELDS = ['updated_at' => 'TIMESTAMP', 'updated_by' => 'INTEGER'];

    private static ?DB $live = null;
    /** @var string[] tables this class created, to drop afterwards */
    private static array $created = [];

    protected static function engine(): string
    {
        return 'sqlite';
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$created = [];
        $engine = static::engine();
        self::$live = $engine === 'sqlite' ? static::$db : self::connect($engine);
        if (!self::$live) {
            return;
        }
        $db = self::$live;

        $manage = new Manage($db);
        foreach (self::SYSTEM as $table) {
            if (!$manage->tableExists($table)) {
                $manage->createTable($table);
                self::$created[] = $table;
            }
        }
        $serial = ['sqlite' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'pgsql' => 'SERIAL PRIMARY KEY', 'mysql' => 'INTEGER AUTO_INCREMENT PRIMARY KEY'][$engine];
        $db->exec('DROP TABLE IF EXISTS items');
        $db->exec('DROP TABLE IF EXISTS tags');
        $db->exec("CREATE TABLE items (id {$serial}, creator INTEGER, name TEXT, status TEXT, updated_at TIMESTAMP NULL, updated_by INTEGER)");
        $db->exec("CREATE TABLE tags (id {$serial}, label TEXT, id_link INTEGER)");
        array_push(self::$created, 'items', 'tags');

        foreach (self::SYSTEM_FIELDS as $field => $type) {
            static::$cfg->setFld('items', $field, [
                'name' => $field, 'label' => $field, 'type' => 'text', 'db_type' => $type,
                'readonly' => true, 'auto' => $field,
            ]);
        }
        // The controllers under test use static::$db.
        static::$db = $db;
    }

    private static function connect(string $engine): ?DB
    {
        try {
            $db = new DB('search_replace', [
                'db_engine' => $engine, 'db_host' => $engine === 'pgsql' ? 'postgres' : 'mariadb',
                'db_port' => $engine === 'pgsql' ? 5432 : 3306,
                'db_name' => 'bdus_test', 'db_username' => 'bdus', 'db_password' => 'bdus_test_pw',
            ]);
            $db->setLog(static::$log);
            $db->query('SELECT 1');
            return $db;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$live) {
            foreach (array_reverse(self::$created) as $table) {
                self::$live->exec("DROP TABLE IF EXISTS {$table}");
            }
            foreach (array_keys(self::SYSTEM_FIELDS) as $field) {
                static::$cfg->deleteFld('items', $field);
            }
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        if (!self::$live) {
            $this->markTestSkipped(static::engine() . ' not reachable — run via test.sh --unit --db=' . static::engine());
        }
        foreach (['items', 'tags', 'bdus_versions'] as $t) {
            self::$live->exec("DELETE FROM {$t}");
        }
        self::$live->exec("INSERT INTO items (id, creator, name, status) VALUES (1, 1, 'old wall', 'x'), (2, 1, 'old floor', 'x'), (3, 1, 'pit', 'x'), (4, 1, NULL, 'x')");
        self::$live->exec("INSERT INTO tags (id, label, id_link) VALUES (1, 'red clay', 1), (2, 'red slip', 1), (3, 'black', 2), (4, 'red orphan', NULL)");
    }

    private function replace(string $tb, string $fld, string $search, string $replace): array
    {
        return $this->callController(
            $this->makeController('Bdus\\Controllers\\SearchReplace', [], compact('tb', 'fld', 'search', 'replace')),
            'doReplace'
        );
    }

    private function rows(string $sql): array
    {
        return self::$live->query($sql, [], 'read') ?: [];
    }

    /** @return array<int, array> the versions' content, keyed by record id */
    private function versions(): array
    {
        $out = [];
        foreach ($this->rows('SELECT * FROM bdus_versions ORDER BY rowid') as $v) {
            $this->assertSame('items', $v['tb']);
            $this->assertSame('update', $v['operation']);
            $this->assertArrayNotHasKey((int) $v['rowid'], $out, 'one version per record');
            $out[(int) $v['rowid']] = json_decode($v['content'], true);
        }
        return $out;
    }

    private function column(string $tb, string $fld): array
    {
        return array_column($this->rows("SELECT {$fld} FROM {$tb} ORDER BY id"), $fld);
    }

    public function testOnlyTheChangedRecordsAreVersionedAndStamped(): void
    {
        $res = $this->replace('items', 'name', 'old', 'new');

        $this->assertSame('success', $res['status']);
        $this->assertSame(2, $res['affected']);
        $this->assertSame(['new wall', 'new floor', 'pit', null], $this->column('items', 'name'));

        $versions = $this->versions();
        $this->assertSame([1, 2], array_keys($versions));
        $this->assertSame('old wall', $versions[1]['core']['name']);
        $this->assertCount(2, $versions[1]['plugins']['tags']);

        [$one, $two, $three] = $this->rows('SELECT updated_at, updated_by FROM items ORDER BY id');
        $this->assertNotNull($one['updated_at']);
        $this->assertEquals(1, $two['updated_by']);
        $this->assertNull($three['updated_at']);
    }

    public function testNothingToReplaceChangesNothing(): void
    {
        $this->assertSame(0, $this->replace('items', 'name', 'absent', 'x')['affected']);
        $this->assertSame(0, $this->replace('items', 'name', 'pit', 'pit')['affected']);
        $this->assertSame([], $this->versions());
    }

    public function testAChangeOfCaseOrAccentIsAChange(): void
    {
        $this->assertSame(1, $this->replace('items', 'name', 'pit', 'Pit')['affected']);
        $this->assertSame(1, $this->replace('items', 'name', 'Pit', 'Pìt')['affected']);
        $this->assertSame('Pìt', $this->column('items', 'name')[2]);
        $this->assertCount(2, $this->rows('SELECT id FROM bdus_versions WHERE rowid = 3'));
    }

    public function testPluginRowsAreVersionedOnTheirRecord(): void
    {
        $res = $this->replace('tags', 'label', 'red', 'grey');

        $this->assertSame(3, $res['affected']);
        $this->assertSame(['grey clay', 'grey slip', 'black', 'grey orphan'], $this->column('tags', 'label'));

        $versions = $this->versions();
        $this->assertSame([1], array_keys($versions));
        $this->assertSame(['red clay', 'red slip'], array_column($versions[1]['plugins']['tags'], 'label'));
        // the record is stamped, as when a save changes one of its plugin rows
        $stamps = $this->column('items', 'updated_at');
        $this->assertNotNull($stamps[0]);
        $this->assertNull($stamps[1]);
    }

    public function testTheLinkingColumnsAreRefused(): void
    {
        foreach ([['items', 'id'], ['tags', 'id'], ['tags', 'id_link']] as [$tb, $fld]) {
            $this->assertSame('field_not_replaceable', $this->replace($tb, $fld, '1', '9')['code'], "$tb.$fld");
        }
        $this->assertEquals([1, 1, 2, null], $this->column('tags', 'id_link'));
        $this->assertSame([], $this->versions());
    }

    public function testIfAVersionCannotBeSavedNothingChanges(): void
    {
        self::$live->exec('ALTER TABLE bdus_versions RENAME TO bdus_versions_away');
        try {
            $res = $this->replace('items', 'name', 'old', 'new');
        } finally {
            self::$live->exec('ALTER TABLE bdus_versions_away RENAME TO bdus_versions');
        }

        $this->assertSame('db_error', $res['code']);
        $this->assertSame(['old wall', 'old floor', 'pit', null], $this->column('items', 'name'));
    }

    public function testTheVersionRestoresTheRecord(): void
    {
        $this->replace('items', 'name', 'old', 'new');
        $version = $this->rows('SELECT id FROM bdus_versions WHERE rowid = 1')[0];

        $this->callController(
            $this->makeController('Bdus\\Controllers\\Record', [], ['version_id' => (int) $version['id'], 'fields' => ['name']]),
            'restoreVersion'
        );

        $this->assertSame(['old wall', 'new floor', 'pit', null], $this->column('items', 'name'));
    }

    public function testMoreRowsThanOneBatch(): void
    {
        $values = implode(', ', array_map(fn($i) => "({$i}, 1, 'bulk {$i}')", range(10, 2509)));
        self::$live->exec("INSERT INTO items (id, creator, name) VALUES {$values}");

        $this->assertSame(2500, $this->replace('items', 'name', 'bulk', 'many')['affected']);
        $this->assertCount(2500, $this->rows('SELECT id FROM bdus_versions'));
        $this->assertCount(0, $this->rows("SELECT id FROM items WHERE name LIKE 'bulk%'"));
    }
}
