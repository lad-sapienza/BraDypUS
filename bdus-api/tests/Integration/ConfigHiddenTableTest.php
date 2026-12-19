<?php

namespace Tests\Integration;

use Bdus\Controllers\Config as ConfigCtrl;
use Bdus\Controllers\Home;
use Bdus\Controllers\Record;
use Config\Config;
use Adbar\Dot;
use Tests\Support\BdusTestCase;

/**
 * `hidden` on a table: flagged in the table lists (the interface leaves it out of its menus),
 * served as usual by the API.
 */
class ConfigHiddenTableTest extends BdusTestCase
{
    /** Saves `items` through the table form's endpoint, `hidden` as posted (or not at all). */
    private function save(array $extra): void
    {
        $res = $this->callController($this->makeController(ConfigCtrl::class, [], [
            'name' => 'items', 'label' => 'Items', 'order' => 'id', 'id_field' => 'id',
            'preview' => ['id', 'name'], 'is_plugin' => '0',
        ] + $extra), 'save_tb_data');
        $this->assertSame('success', $res['status'], json_encode($res));
    }

    /** `hidden` as GET /api/tables reports it, from a configuration read again from the database. */
    private function listed(): bool
    {
        static::$cfg = new Config(new Dot(), __DIR__ . '/../fixtures/cfg/', static::$db);
        $res = $this->callController($this->makeController(Home::class), 'listTables');
        return array_column($res['tables'], 'hidden', 'name')['items'];
    }

    public function testHideKeepAndShowAgain(): void
    {
        $this->assertFalse($this->listed());

        $this->save(['hidden' => 1]);
        $this->assertTrue($this->listed());

        // A client that does not know the flag does not switch it off.
        $this->save([]);
        $this->assertTrue($this->listed());

        $res = $this->callController($this->makeController(Record::class, ['tb' => 'items']), 'getRecords');
        $this->assertSame('success', $res['status']);
        $tables = $this->callController($this->makeController(ConfigCtrl::class), 'getTableList');
        $this->assertTrue(array_column($tables['tables'], 'hidden', 'name')['items']);

        $this->save(['hidden' => 0]);
        $this->assertFalse($this->listed());
    }
}
