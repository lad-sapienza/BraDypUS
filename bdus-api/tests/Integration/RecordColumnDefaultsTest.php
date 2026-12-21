<?php

namespace Tests\Integration;

use Adbar\Dot;
use Config\Config;
use Record\ColumnInfo;
use Record\Persist;
use Record\Validator;
use Tests\Support\BdusTestCase;

/**
 * Writing follows the real column, not the declared type: a NOT NULL column that has a default
 * takes it when the form leaves the field empty, one without a default is reported as required,
 * an empty value in a numeric column declared TEXT is NULL. Runs on every engine of test.sh.
 */
class RecordColumnDefaultsTest extends BdusTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        static::$db->query('ALTER TABLE items ADD COLUMN df_flag INTEGER NOT NULL DEFAULT 0', [], 'boolean');
        static::$db->query('ALTER TABLE items ADD COLUMN df_qty INTEGER', [], 'boolean');
        ColumnInfo::flush();
    }

    public static function tearDownAfterClass(): void
    {
        try {
            static::$db->query('ALTER TABLE items DROP COLUMN df_flag', [], 'boolean');
            static::$db->query('ALTER TABLE items DROP COLUMN df_qty', [], 'boolean');
        } catch (\Throwable) {
        }
        ColumnInfo::flush();
        parent::tearDownAfterClass();
    }

    private function cfg(): Config
    {
        return new Config(new Dot(), __DIR__ . '/../fixtures/cfg/', static::$db);
    }

    private function insert(array $values): int
    {
        $core = [];
        foreach ($values as $f => $v) {
            $core[$f] = ['name' => $f, '_val' => $v];
        }
        $res = Persist::all([
            'metadata' => ['tb_id' => 'items', 'rec_id' => null],
            'core' => $core, 'plugins' => [], 'manualLinks' => [], 'files' => [], 'geodata' => [], 'rs' => [],
        ], static::$db, $this->cfg());
        return (int) $res['core']['id'];
    }

    public function testColumnInfoReadsNotNullAndDefault(): void
    {
        $info = ColumnInfo::of(static::$db, 'items');
        $this->assertTrue($info['df_flag']['notnull']);
        $this->assertTrue($info['df_flag']['has_default']);
        $this->assertFalse($info['df_qty']['notnull']);
        $this->assertFalse($info['df_qty']['has_default']);
    }

    public function testInsertWithNullInNotNullDefaultedColumnTakesTheDefault(): void
    {
        $id  = $this->insert(['name' => 'dflt', 'df_flag' => null]);
        $row = static::$db->query('SELECT df_flag FROM items WHERE id = ?', [$id], 'read')[0];
        $this->assertSame(0, (int) $row['df_flag']);
    }

    public function testInsertWithEmptyStringInNotNullDefaultedColumnTakesTheDefault(): void
    {
        $id  = $this->insert(['name' => 'dflt2', 'df_flag' => '']);
        $row = static::$db->query('SELECT df_flag FROM items WHERE id = ?', [$id], 'read')[0];
        $this->assertSame(0, (int) $row['df_flag']);
    }

    public function testValidatorAcceptsEmptyOnCreateButNotOnUpdateForDefaultedNotNull(): void
    {
        $v   = new Validator(static::$db, $this->cfg());
        $fld = ['label' => 'Flag', 'db_type' => 'INTEGER', 'type' => 'boolean'];

        $this->assertSame([], $v->validateFieldValue('df_flag', null, $fld, 'items', null), 'create: the default applies');
        $upd = $v->validateFieldValue('df_flag', null, $fld, 'items', 1);
        $this->assertSame('required', $upd[0]['rule'] ?? null, 'update: NULL would be written');
        $this->assertSame([], $v->validateFieldValue('df_flag', false, $fld, 'items', 1), 'false is a value');
    }

    public function testEmptyInNumericColumnDeclaredTextIsNull(): void
    {
        $id  = $this->insert(['name' => 'txt-decl', 'df_qty' => '']);
        $row = static::$db->query('SELECT df_qty FROM items WHERE id = ?', [$id], 'read')[0];
        $this->assertNull($row['df_qty']);
        $this->assertNull(\Record\ColumnValue::forColumn($this->cfg(), 'items', 'df_qty', '', static::$db));
    }

    private function classifyOf(callable $fn): ?array
    {
        try {
            $fn();
        } catch (\DB\DBException $e) {
            return $e->classify();
        }
        return null;
    }

    public function testRealEngineErrorsAreClassified(): void
    {
        // NOT NULL, explicit NULL (the default does not apply): the column is named
        $got = $this->classifyOf(fn() => static::$db->query(
            'INSERT INTO items (name, df_flag) VALUES (?, NULL)', ['nn'], 'boolean'
        ));
        $this->assertSame('db_not_null', $got['code'] ?? null);
        $this->assertSame('df_flag', $got['column'] ?? null);

        // UNIQUE
        static::$db->query('CREATE UNIQUE INDEX df_uq ON items (df_qty)', [], 'boolean');
        try {
            static::$db->query('INSERT INTO items (name, df_qty) VALUES (?, 777001)', ['u1'], 'boolean');
            $got = $this->classifyOf(fn() => static::$db->query(
                'INSERT INTO items (name, df_qty) VALUES (?, 777001)', ['u2'], 'boolean'
            ));
            $this->assertSame('db_unique', $got['code'] ?? null);
        } finally {
            static::$db->query('DROP INDEX df_uq' . (static::$db->getEngine() === 'mysql' ? ' ON items' : ''), [], 'boolean');
        }

        // a value the column cannot hold (SQLite stores anything)
        if (static::$db->getEngine() !== 'sqlite') {
            $got = $this->classifyOf(fn() => static::$db->query(
                'INSERT INTO items (name, df_qty) VALUES (?, ?)', ['bad', 'abc'], 'boolean'
            ));
            $this->assertSame('db_invalid_value', $got['code'] ?? null);
        }
    }

    public function testSchemaSaysWhatTheColumnsDemand(): void
    {
        foreach (['df_flag' => 'boolean', 'df_qty' => 'text'] as $name => $type) {
            static::$db->query(
                "INSERT INTO bdus_cfg_fields (table_name, name, label, type, db_type, sort) VALUES ('items', ?, ?, ?, 'INTEGER', 99)",
                [$name, $name, $type],
                'boolean'
            );
        }
        try {
            $fields = [];
            foreach ((new \Config\TableSchema($this->cfg(), static::$db))->fields('items') as $f) {
                $fields[$f['name']] = $f;
            }
            $this->assertTrue($fields['df_flag']['not_null']);
            $this->assertFalse($fields['df_flag']['db_required'], 'a default exists');
            $this->assertFalse($fields['df_qty']['not_null']);
            $this->assertFalse($fields['df_qty']['db_required']);
            $this->assertArrayNotHasKey('not_null', (new \Config\TableSchema($this->cfg()))->fields('items')[0], 'no database, no column facts');
        } finally {
            static::$db->query("DELETE FROM bdus_cfg_fields WHERE table_name = 'items' AND name IN ('df_flag','df_qty')", [], 'boolean');
        }
    }
}
