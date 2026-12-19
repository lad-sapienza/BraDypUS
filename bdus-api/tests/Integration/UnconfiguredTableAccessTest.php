<?php

namespace Tests\Integration;

use Auth\Authorization;
use Auth\CurrentUser;
use Bdus\Controllers\Record;
use Bdus\Controllers\Search;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BdusTestCase;

/**
 * A table or view that exists in the database but has no configuration is not reachable
 * through the API, whatever the caller's level — `bdus_users` above all.
 */
class UnconfiguredTableAccessTest extends BdusTestCase
{
    protected function tearDown(): void
    {
        Authorization::setAccessProvider(null);
        $this->setPrivilege(1);
    }

    public static function requests(): iterable
    {
        $cases = [
            'record'          => [Record::class, 'getRecord', ['id' => 1]],
            'new record'      => [Record::class, 'getRecord', []],
            'list'            => [Record::class, 'getRecords', []],
            'list by columns' => [Record::class, 'getRecords', ['fields' => ['id']]],
            'export'          => [Record::class, 'exportRecords', ['format' => 'json']],
            'used values'     => [Search::class, 'getUsedValues', ['fld' => 'password']],
            'search fields'   => [Search::class, 'getAdvancedConfig', []],
        ];
        // super admin, admin, writer, reader
        foreach ([1, 10, 20, 30] as $tier) {
            foreach ($cases as $name => [$class, $method, $get]) {
                yield "{$name}, level {$tier}" => [$tier, $class, $method, $get];
            }
        }
    }

    #[DataProvider('requests')]
    public function testUnconfiguredTableIsRefused(int $tier, string $class, string $method, array $get): void
    {
        CurrentUser::set(['id' => 1, 'name' => 'u', 'privilege' => $tier, 'app' => 'test']);
        $ctrl = $this->makeController($class, ['tb' => 'bdus_users'] + $get);

        $out = $this->captureOutput(fn() => $ctrl->$method());
        $res = json_decode($out, true);

        $this->assertSame('not_enough_privilege', $res['code'] ?? null, $out);
    }

    public function testGateOnTables(): void
    {
        $this->makeController(Record::class);

        $this->assertTrue(Authorization::can('read', table: 'items'));
        $this->assertFalse(Authorization::can('read', table: 'bdus_users'));
        $this->assertFalse(Authorization::can('edit', table: 'bdus_users'));
        $this->assertFalse(Authorization::can('read', table: 'no_such_table'));
        $this->assertFalse(\Auth\Access::forCurrentUser(static::$db, static::$cfg)->can('read', 'bdus_users'));
    }
}
