<?php

namespace Tests\Unit;

use Config\AppSettings;
use DB\DB;
use Http\Cors;
use PHPUnit\Framework\TestCase;

/**
 * CORS allow-list per application (Http\Cors, M070).
 */
class CorsTest extends TestCase
{
    private string $root;
    private array $apps = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2) . '/';
    }

    protected function tearDown(): void
    {
        foreach ($this->apps as $app) {
            $dir = $this->root . 'projects/' . $app . '/';
            @unlink($dir . 'db/bdus.sqlite');
            @unlink($dir . 'config.json');
            @rmdir($dir . 'db');
            @rmdir($dir);
        }
    }

    /** A minimal application on disk with the given allow-list. */
    private function app(array $origins): string
    {
        $app = 'cors_' . bin2hex(random_bytes(4));
        $dir = $this->root . 'projects/' . $app . '/';
        mkdir($dir . 'db', 0775, true);
        $this->apps[] = $app;
        file_put_contents($dir . 'config.json', json_encode(['name' => $app, 'db_engine' => 'sqlite']));
        touch($dir . 'db/bdus.sqlite');
        $db = new DB($app);
        $db->exec('CREATE TABLE bdus_cfg_app (id INTEGER PRIMARY KEY, cors_origins TEXT)');
        $db->exec('INSERT INTO bdus_cfg_app (id) VALUES (1)');
        $this->assertTrue(AppSettings::saveCorsOrigins($db, $origins));
        return $app;
    }

    private function allows(?string $app, string $path, string $origin, string $method = 'GET'): bool
    {
        return Cors::allows($this->root, $app, $path, $method, $origin);
    }

    public function testAnOriginAllowedForOneApplicationIsNotAllowedForAnother(): void
    {
        $first  = $this->app(['https://first.example']);
        $second = $this->app(['https://second.example']);

        $this->assertTrue($this->allows($first, '/api/records/t', 'https://first.example', 'POST'));
        $this->assertFalse($this->allows($second, '/api/records/t', 'https://first.example', 'POST'));
    }

    public function testOffByDefaultAndForUnknownApplications(): void
    {
        $this->assertFalse($this->allows($this->app([]), '/api/tables', 'https://a.example'));
        $this->assertFalse($this->allows('no_such_app', '/api/tables', 'https://a.example'));
        $this->assertFalse($this->allows('..', '/api/tables', 'https://a.example'));
    }

    public function testOnlyThePublicReadsWithoutApplicationAreOpen(): void
    {
        foreach (['/api/auth/apps', '/api/info', '/api/new-app/status'] as $path) {
            $this->assertTrue($this->allows(null, $path, 'https://any.example'), $path);
        }
        $this->assertFalse($this->allows(null, '/api/new-app', 'https://any.example', 'POST'));
        $this->assertFalse($this->allows(null, '/api/new-app', 'https://any.example'));
    }

    public function testNormalize(): void
    {
        $this->assertSame(
            ['https://a.example', 'http://localhost:5173', 'https://b.example'],
            Cors::normalize("https://A.example/ , http://localhost:5173\nhttps://b.example:443 https://a.example")
        );
        $this->assertSame([], Cors::normalize(''));
    }

    public static function notOrigins(): array
    {
        return [['*'], ['null'], ['a.example'], ['https://a.example/path'], ['ftp://a.example'], ['https://*.example']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notOrigins')]
    public function testNormalizeRefuses(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Cors::normalize([$value]);
    }
}
