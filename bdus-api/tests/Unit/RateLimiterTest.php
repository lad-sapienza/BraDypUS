<?php

declare(strict_types=1);

namespace Tests\Unit;

use Auth\ApiKeyAuth;
use Auth\ClientIp;
use Auth\RateLimiter;
use PHPUnit\Framework\TestCase;

class RateLimiterTest extends TestCase
{
    private string $dir;

    /** @var array<string,string|false> env values to put back (the test container sets them to 0) */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (['KEY_WRITE', 'KEY_READ', 'KEY_IP', 'BAD_KEY_IP', 'LOGIN_IP', 'MCP_WRITE_ROWS'] as $n) {
            $this->savedEnv['BRADYPUS_RATE_' . $n] = getenv('BRADYPUS_RATE_' . $n);
        }
        $this->dir = sys_get_temp_dir() . '/bdus_rl_' . bin2hex(random_bytes(4)) . '/';
        RateLimiter::setDir($this->dir);
        putenv('BRADYPUS_RATE_KEY_WRITE=3');
    }

    protected function tearDown(): void
    {
        // Restore, never unset: unsetting would switch the limits back on for the
        // tests that run after this one (LoginCtrlTest counts real failed logins).
        foreach ($this->savedEnv as $k => $v) {
            putenv($v === false ? $k : "$k=$v");
        }
        foreach (glob($this->dir . '*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir);
        RateLimiter::setDir(null);
        unset($_SERVER['HTTP_AUTHORIZATION']);
        unset($_GET['api_key']);
    }

    public function testLimitThenRefuses(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1'));
        }
        $this->assertGreaterThan(0, RateLimiter::hit('KEY_WRITE', 'k1'));
        $this->assertGreaterThan(0, RateLimiter::blocked('KEY_WRITE', 'k1'));
    }

    public function testWeightCountsRowsAndARefusedCallIsNotCounted(): void
    {
        $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1', 2));
        $this->assertGreaterThan(0, RateLimiter::hit('KEY_WRITE', 'k1', 2), '2 + 2 > 3');
        // the refused call left the budget alone: one more row still fits
        $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1', 1));
        $this->assertGreaterThan(0, RateLimiter::hit('KEY_WRITE', 'k1', 1));
    }

    public function testBucketsAreIndependent(): void
    {
        for ($i = 0; $i < 4; $i++) {
            RateLimiter::hit('KEY_WRITE', 'k1');
        }
        $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k2'));
    }

    public function testSameKeyIdInTwoApplicationsHasTwoBudgets(): void
    {
        for ($i = 0; $i < 3; $i++) {
            RateLimiter::hit('KEY_WRITE', RateLimiter::keyBucket(1, 'first'));
        }
        $this->assertGreaterThan(0, RateLimiter::blocked('KEY_WRITE', RateLimiter::keyBucket(1, 'first')));
        $this->assertSame(0, RateLimiter::hit('KEY_WRITE', RateLimiter::keyBucket(1, 'second')));
    }

    public function testBlockedDoesNotCount(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(0, RateLimiter::blocked('KEY_WRITE', 'k1'));
        }
        $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1'));
    }

    public function testZeroSwitchesOff(): void
    {
        putenv('BRADYPUS_RATE_KEY_WRITE=0');
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1'));
        }
    }

    public function testUnusableDirFailsOpen(): void
    {
        RateLimiter::setDir('/proc/nope/');
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(0, RateLimiter::hit('KEY_WRITE', 'k1'));
        }
    }

    public function testClientIpIgnoresForwardedHeaderWithoutTrustedProxy(): void
    {
        $s = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];
        $this->assertSame('10.0.0.5', ClientIp::get($s, ''));
        $this->assertSame('10.0.0.5', ClientIp::get($s, '192.168.0.1'));
    }

    public function testClientIpBehindTrustedProxy(): void
    {
        $s = ['REMOTE_ADDR' => '192.168.3.186', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 9.9.9.9'];
        // the client forged 6.6.6.6; the proxy appended the address it really saw
        $this->assertSame('9.9.9.9', ClientIp::get($s, '192.168.3.186'));
        $this->assertSame('9.9.9.9', ClientIp::get($s, '192.168.3.0/24'));
        $s['HTTP_X_FORWARDED_FOR'] = '9.9.9.9, 192.168.3.1';
        $this->assertSame('9.9.9.9', ClientIp::get($s, '192.168.3.0/24'));
    }

    public function testHasCredentialOnlyWithBearerHeader(): void
    {
        $this->assertFalse(ApiKeyAuth::hasCredential());
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc';
        $this->assertTrue(ApiKeyAuth::hasCredential());
    }
}
