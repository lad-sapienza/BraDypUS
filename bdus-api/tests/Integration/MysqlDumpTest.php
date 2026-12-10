<?php

namespace Tests\Integration;

use DB\MysqlDump;
use PHPUnit\Framework\TestCase;

/**
 * Backup and restore of a MariaDB database that holds a function, a trigger and a view. Runs only
 * when the test container is reachable (`test.sh --unit --db=mysql`). The whole test database is
 * dumped and restored.
 */
class MysqlDumpTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $file;

    protected function setUp(): void
    {
        try {
            $this->pdo = new \PDO('mysql:host=mariadb;dbname=bdus_test', 'bdus', 'bdus_test_pw', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException) {
            $this->markTestSkipped('MariaDB test container not reachable');
        }
        $this->file = tempnam(sys_get_temp_dir(), 'dump') . '.sql.gz';
        $this->drop();
    }

    protected function tearDown(): void
    {
        if ($this->pdo) {
            $this->drop();
            @unlink($this->file);
        }
    }

    private function drop(): void
    {
        $this->pdo->exec('DROP VIEW IF EXISTS dump_view');
        $this->pdo->exec('DROP TABLE IF EXISTS dump_probe');
        $this->pdo->exec('DROP FUNCTION IF EXISTS dump_fn');
    }

    public function test_function_trigger_view_and_rows_come_back(): void
    {
        $this->pdo->exec('CREATE TABLE dump_probe (id INTEGER AUTO_INCREMENT PRIMARY KEY, v TEXT, creator INTEGER)');
        $this->pdo->exec("INSERT INTO dump_probe (v) VALUES ('ends with;'), ('it''s\n;; two lines')");
        $this->pdo->exec("CREATE FUNCTION dump_fn(a int) RETURNS int DETERMINISTIC
            BEGIN
              -- it's a comment
              RETURN a + 1;
            END");
        $this->pdo->exec('CREATE TRIGGER dump_trigger BEFORE INSERT ON dump_probe FOR EACH ROW
            BEGIN SET NEW.creator = 7; END');
        $this->pdo->exec('CREATE VIEW dump_view AS SELECT id, v FROM dump_probe');

        $dump = new MysqlDump('bdus_test', 'bdus', 'bdus_test_pw', 'mariadb', 3306);
        $dump->dump($this->file);
        $this->drop();
        $dump->restore($this->file);

        $this->assertSame(
            ['ends with;', "it's\n;; two lines"],
            $this->pdo->query('SELECT v FROM dump_view ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)
        );
        $this->assertSame(3, (int) $this->pdo->query('SELECT dump_fn(2)')->fetchColumn());
        $this->pdo->exec("INSERT INTO dump_probe (v) VALUES ('new')");
        $this->assertSame(7, (int) $this->pdo->query("SELECT creator FROM dump_probe WHERE v = 'new'")->fetchColumn());
    }

    public function test_a_failing_restore_says_why(): void
    {
        file_put_contents($this->file, gzencode("SELECT * FROM no_such_table;\n"));
        $this->expectExceptionMessageMatches('/no_such_table/');
        (new MysqlDump('bdus_test', 'bdus', 'bdus_test_pw', 'mariadb', 3306))->restore($this->file);
    }
}
