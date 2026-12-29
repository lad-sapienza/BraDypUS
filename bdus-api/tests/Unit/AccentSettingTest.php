<?php

namespace Tests\Unit;

use DB\DB;
use DB\System\Manage;
use DB\System\Migrations\M071_AddAccentInsensitiveToCfgApp;
use PHPUnit\Framework\TestCase;
use SQL\Fold;

/**
 * Accent-insensitive search is a setting of each application (M071), which
 * replaces BRADYPUS_ACCENT_INSENSITIVE and takes over its value.
 */
class AccentSettingTest extends TestCase
{
    private string $file;
    private string|false $env;

    protected function setUp(): void
    {
        $this->env  = getenv('BRADYPUS_ACCENT_INSENSITIVE');
        $this->file = tempnam(sys_get_temp_dir(), 'accent');
        putenv('BRADYPUS_ACCENT_INSENSITIVE');
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? 'BRADYPUS_ACCENT_INSENSITIVE' : "BRADYPUS_ACCENT_INSENSITIVE={$this->env}");
        @unlink($this->file);
    }

    /** A new connection: the setting is read when the database is opened. */
    private function connect(): DB
    {
        return new DB('accent', ['db_engine' => 'sqlite', 'db_path' => $this->file]);
    }

    private function appBeforeTheUpgrade(): DB
    {
        $db = $this->connect();
        $db->exec('CREATE TABLE bdus_cfg_app (id INTEGER PRIMARY KEY)');
        $db->exec('INSERT INTO bdus_cfg_app (id) VALUES (1)');
        return $db;
    }

    public function testTheSettingOfTheApplicationDecides(): void
    {
        $db = $this->appBeforeTheUpgrade();
        M071_AddAccentInsensitiveToCfgApp::run(new Manage($db));

        $this->connect();
        $this->assertFalse(Fold::active('sqlite'), 'off by default');

        $db->exec('UPDATE bdus_cfg_app SET accent_insensitive = 1');
        $this->connect();
        $this->assertTrue(Fold::active('sqlite'));

        putenv('BRADYPUS_ACCENT_INSENSITIVE=1');
        $db->exec('UPDATE bdus_cfg_app SET accent_insensitive = 0');
        $this->connect();
        $this->assertFalse(Fold::active('sqlite'), 'the old variable no longer overrides the application');
    }

    public function testTheOldVariableHoldsUntilTheUpgradeAndIsCopiedByIt(): void
    {
        putenv('BRADYPUS_ACCENT_INSENSITIVE=1');
        $db = $this->appBeforeTheUpgrade();
        $this->connect();
        $this->assertTrue(Fold::active('sqlite'), 'searches do not change before the upgrade');

        M071_AddAccentInsensitiveToCfgApp::run(new Manage($db));
        putenv('BRADYPUS_ACCENT_INSENSITIVE');
        $this->connect();
        $this->assertTrue(Fold::active('sqlite'));
    }
}
