<?php

namespace Tests\Unit;

use DB\DBException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DBExceptionClassifyTest extends TestCase
{
    #[DataProvider('cases')]
    public function testClassify(string $state, int $driverCode, string $msg, ?string $code, ?string $column): void
    {
        $e = new \PDOException('x');
        $e->errorInfo = [$state, $driverCode, $msg];

        $got = DBException::fromPdo($e)->classify();
        if ($code === null) {
            $this->assertNull($got);
            return;
        }
        $this->assertSame($code, $got['code']);
        $this->assertSame($column, $got['column']);
    }

    public static function cases(): array
    {
        return [
            'pg not null'   => ['23502', 7, "ERROR:  null value in column \"published\" of relation \"finds\" violates not-null constraint\nDETAIL:  Failing row contains (1, null)", 'db_not_null', 'published'],
            'mysql null'    => ['23000', 1048, "Column 'published' cannot be null", 'db_not_null', 'published'],
            'mysql nodef'   => ['HY000', 1364, "Field 'qty' doesn't have a default value", 'db_not_null', 'qty'],
            'sqlite null'   => ['23000', 19, 'NOT NULL constraint failed: finds.published', 'db_not_null', 'published'],
            'pg unique'     => ['23505', 7, "ERROR:  duplicate key value violates unique constraint \"k\"\nDETAIL:  Key (name)=(x) already exists.", 'db_unique', 'name'],
            'pg unique 2'   => ['23505', 7, "DETAIL:  Key (a, b)=(1, 2) already exists.", 'db_unique', null],
            'mysql unique'  => ['23000', 1062, "Duplicate entry 'x' for key 'items.name'", 'db_unique', null],
            'sqlite unique' => ['23000', 19, 'UNIQUE constraint failed: items.name', 'db_unique', 'name'],
            'sqlite unique 2' => ['23000', 19, 'UNIQUE constraint failed: items.a, items.b', 'db_unique', null],
            'pg fk'         => ['23503', 7, 'ERROR:  insert or update violates foreign key constraint "fk"', 'db_foreign_key', null],
            'mysql fk'      => ['23000', 1452, 'Cannot add or update a child row', 'db_foreign_key', null],
            'sqlite fk'     => ['23000', 19, 'FOREIGN KEY constraint failed', 'db_foreign_key', null],
            'pg check'      => ['23514', 7, 'ERROR:  new row violates check constraint "c"', 'db_check', null],
            'mysql check'   => ['HY000', 3819, "Check constraint 'c' is violated.", 'db_check', null],
            'pg integer'    => ['22P02', 7, 'ERROR:  invalid input syntax for type integer: "abc"', 'db_invalid_value', null],
            'mysql integer' => ['HY000', 1366, "Incorrect integer value: 'abc' for column `d`.`items`.`qty` at row 1", 'db_invalid_value', 'qty'],
            'trigger'       => ['45000', 1644, 'Date must be in the past', null, null],
            'other'         => ['42P01', 7, 'relation "x" does not exist', null, null],
        ];
    }

    public function testPlainExceptionIsNotClassified(): void
    {
        $this->assertNull((new DBException('Missing database name'))->classify());
    }
}
