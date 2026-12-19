<?php

namespace Tests\Integration;

use DB\DB;
use DB\System\Manage;
use DB\System\Migrations\M068_LapSupersededBy;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;

/** M068: bdus_lap_drawings gets `superseded_by`, empty for what is there; idempotent; nothing to do without the table. */
class M068MigrationTest extends TestCase
{
    private DB $db;
    private Manage $manage;

    protected function setUp(): void
    {
        $log = new Logger('t');
        $log->pushHandler(new NullHandler());
        $this->db = new DB('m068_' . uniqid(), ['db_engine' => 'sqlite', 'db_path' => ':memory:']);
        $this->db->setLog($log);
        $this->manage = new Manage($this->db);
    }

    public function testAddsTheColumnToAnOlderTable(): void
    {
        $this->db->exec('CREATE TABLE bdus_lap_drawings (id INTEGER PRIMARY KEY, table_name TEXT, uid TEXT, hash TEXT, data TEXT)');
        $this->db->query("INSERT INTO bdus_lap_drawings (table_name, uid, hash, data) VALUES ('t', 'u', 'h', 'd')", [], 'boolean');
        $this->assertFalse($this->manage->columnExists('bdus_lap_drawings', 'superseded_by'));

        M068_LapSupersededBy::run($this->manage);
        M068_LapSupersededBy::run($this->manage);

        $this->assertTrue($this->manage->columnExists('bdus_lap_drawings', 'superseded_by'));
        $this->assertNull($this->db->query('SELECT superseded_by FROM bdus_lap_drawings', [], 'read')[0]['superseded_by']);
    }

    public function testANewTableAlreadyHasIt(): void
    {
        $this->manage->createTable('bdus_lap_drawings');
        M068_LapSupersededBy::run($this->manage);

        $this->assertTrue($this->manage->columnExists('bdus_lap_drawings', 'superseded_by'));
    }

    public function testNothingToDoWithoutTheTable(): void
    {
        M068_LapSupersededBy::run($this->manage);

        $this->assertFalse($this->manage->tableExists('bdus_lap_drawings'));
    }
}
