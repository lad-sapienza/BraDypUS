<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * File\Send: the bytes go out whole and unchanged, in pieces, and the output buffer of index.php
 * never has to hold the file (it did with readfile(), which capped downloads at memory_limit).
 */
class FileSendTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'send');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** Sends $this->path under a buffer like the one of index.php. */
    private function send(callable $onChunk): void
    {
        // stands for the web server: takes what it is given at once (chunk size 1), keeps nothing
        ob_start(function (string $chunk) use ($onChunk): string {
            $onChunk($chunk);
            return '';
        }, 1);
        ob_start(); // the application buffer: unlimited, as in index.php
        try {
            \File\Send::file($this->path);
        } finally {
            ob_end_flush();
            ob_end_clean();
        }
    }

    public function testTheContentArrivesUnchanged(): void
    {
        $content = random_bytes(1_000_003); // not a multiple of the chunk size
        file_put_contents($this->path, $content);

        $got = '';
        $this->send(function (string $chunk) use (&$got): void {
            $got .= $chunk;
        });

        $this->assertSame(strlen($content), strlen($got));
        $this->assertTrue($content === $got, 'bytes differ');
    }

    public function testMemoryDoesNotGrowWithTheFile(): void
    {
        $size = 32 * 1024 * 1024;
        $h = fopen($this->path, 'wb');
        ftruncate($h, $size);
        fclose($h);

        $sent = 0;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->send(function (string $chunk) use (&$sent): void {
            $sent += strlen($chunk);
        });

        $this->assertSame($size, $sent);
        $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $before, 'the file was held in memory');
    }

    public function testAnUnreadablePathThrowsBeforeWritingAnything(): void
    {
        $got = '';
        $this->path .= '-missing';
        try {
            $this->send(function (string $chunk) use (&$got): void {
                $got .= $chunk;
            });
            $this->fail('expected an exception');
        } catch (\RuntimeException $e) {
            $this->assertSame('', $got);
        }
    }
}
