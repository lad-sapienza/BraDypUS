<?php

namespace Tests\Integration;

use DB\DB;
use DB\System\Manage;
use DB\System\Migrations\M067_CreatorFieldsAsUser;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/** M067: `creator` fields become `user` fields; only the type changes; system tables and non-integer fields stay; idempotent. */
class M067MigrationTest extends TestCase
{
    private DB $db;
    private Manage $manage;

    protected function setUp(): void
    {
        $log = new Logger('t');
        $log->pushHandler(new NullHandler());
        $this->db = new DB('m067_' . uniqid(), ['db_engine' => 'sqlite', 'db_path' => ':memory:']);
        $this->db->setLog($log);
        $this->manage = new Manage($this->db);
        $this->manage->createTable('bdus_cfg_fields');
        foreach ([
            ['finds', 'creator', 'Author', 'text', 'INTEGER', 1],
            ['finds', 'name', 'Name', 'text', 'TEXT', 0],
            ['sites', 'creator', 'Creator', 'text', 'INTEGER', 1],
            ['bdus_files', 'creator', 'Creator', 'text', 'TEXT', 1],
            ['odd', 'creator', 'Creator', 'text', 'TEXT', 1],
            ['nodb', 'creator', 'Creator', 'text', null, 1],
        ] as [$tb, $name, $label, $type, $dbType, $ro]) {
            $this->db->query(
                'INSERT INTO bdus_cfg_fields (table_name, name, label, type, db_type, extra) VALUES (?, ?, ?, ?, ?, ?)',
                [$tb, $name, $label, $type, $dbType, $ro ? '{"readonly":true}' : null],
                'boolean'
            );
        }
    }

    private function typeOf(string $tb, string $name = 'creator'): ?string
    {
        return $this->db->query('SELECT type FROM bdus_cfg_fields WHERE table_name = ? AND name = ?', [$tb, $name], 'read')[0]['type'] ?? null;
    }

    public function testCreatorBecomesAUserFieldAndNothingElseChanges(): void
    {
        $before = $this->db->query('SELECT * FROM bdus_cfg_fields ORDER BY id', [], 'read');
        M067_CreatorFieldsAsUser::run($this->manage);
        $after = $this->db->query('SELECT * FROM bdus_cfg_fields ORDER BY id', [], 'read');

        $this->assertSame('user', $this->typeOf('finds'));
        $this->assertSame('user', $this->typeOf('sites'));
        $this->assertSame('text', $this->typeOf('finds', 'name'));
        $this->assertSame('text', $this->typeOf('bdus_files'), 'system tables are left alone');
        $this->assertSame('text', $this->typeOf('odd'), 'a non-integer column is left alone');
        $this->assertSame('text', $this->typeOf('nodb'), 'an unknown database type is left alone');

        foreach ($before as $i => $row) {
            $a = $after[$i];
            unset($row['type'], $a['type']);
            $this->assertSame($row, $a, 'only `type` changes');
        }
    }

    public function testItIsIdempotent(): void
    {
        M067_CreatorFieldsAsUser::run($this->manage);
        $once = $this->db->query('SELECT * FROM bdus_cfg_fields ORDER BY id', [], 'read');
        M067_CreatorFieldsAsUser::run($this->manage);
        $this->assertSame($once, $this->db->query('SELECT * FROM bdus_cfg_fields ORDER BY id', [], 'read'));
    }

    public function testItDoesNothingWithoutTheConfigTable(): void
    {
        $db = new DB('m067b_' . uniqid(), ['db_engine' => 'sqlite', 'db_path' => ':memory:']);
        M067_CreatorFieldsAsUser::run(new Manage($db));
        $this->assertTrue(true);
    }
}
