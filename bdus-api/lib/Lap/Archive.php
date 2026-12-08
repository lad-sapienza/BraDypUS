<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use File\Store;

/**
 * An uploaded LAP database: a zip with the Deposit JSON and its numbered resource folders
 * (`0000/`, `0001/`…), or the JSON alone. Sent in chunks, because it is larger than the usual
 * upload limit.
 *
 * The content is untrusted. Nothing is ever extracted by its path: the caller asks for a JSON entry
 * the archive listed, or for a resource by bare file name, and gets the bytes.
 */
final class Archive
{
    private const MAX_UPLOAD   = 2_147_483_648;   // 2 GB
    private const MAX_JSON     = 629_145_600;     // 600 MB
    private const MAX_RESOURCE = 104_857_600;     // 100 MB
    private const IGNORED      = ['_backup', '_deleted', '_thumbnails', '__MACOSX'];

    private ?\ZipArchive $zip = null;
    /** @var array<string, array<string, string>> folder of a JSON => file name => entry */
    private array $index = [];

    private function __construct(private readonly string $path)
    {
    }

    private static function dir(string $projDir): string
    {
        return rtrim($projDir, '/') . '/lap/tmp/';
    }

    /**
     * Appends one chunk. The first one (index 0) starts a new upload and returns its id.
     *
     * @return string the upload id
     * @throws LapException
     */
    public static function addChunk(string $projDir, ?string $id, int $index, string $chunk): string
    {
        $dir = self::dir($projDir);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new LapException('lap_upload_failed');
        }
        if ($index === 0) {
            self::purgeOld($dir);
            $id = Store::newUuid();
            file_put_contents($dir . $id . '.next', '0');
            file_put_contents($dir . $id . '.part', '');
        }
        if (!Store::isUuid($id) || !is_file($dir . $id . '.next')) {
            throw new LapException('lap_upload_not_found');
        }
        // Chunks are appended in order: a repeated or skipped one would corrupt the archive.
        if ((int) file_get_contents($dir . $id . '.next') !== $index) {
            throw new LapException('lap_upload_out_of_order');
        }
        clearstatcache();
        if (filesize($dir . $id . '.part') + filesize($chunk) > self::MAX_UPLOAD) {
            self::delete($projDir, $id);
            throw new LapException('lap_too_large');
        }
        $in  = fopen($chunk, 'rb');
        $out = fopen($dir . $id . '.part', 'ab');
        $ok  = $in && $out && stream_copy_to_stream($in, $out) !== false;
        $in && fclose($in);
        $out && fclose($out);
        if (!$ok) {
            throw new LapException('lap_upload_failed');
        }
        file_put_contents($dir . $id . '.next', (string) ($index + 1));

        return $id;
    }

    /** @throws LapException */
    public static function open(string $projDir, string $id): self
    {
        $path = self::dir($projDir) . $id . '.part';
        if (!Store::isUuid($id) || !is_file($path)) {
            throw new LapException('lap_upload_not_found');
        }
        $archive = new self($path);
        if (file_get_contents($path, false, null, 0, 2) === 'PK') {
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
                throw new LapException('lap_bad_zip');
            }
            $archive->zip = $zip;
        }
        return $archive;
    }

    public static function delete(string $projDir, string $id): void
    {
        if (!Store::isUuid($id)) {
            return;
        }
        foreach (['part', 'next'] as $ext) {
            $file = self::dir($projDir) . $id . '.' . $ext;
            is_file($file) && @unlink($file);
        }
    }

    private static function purgeOld(string $dir): void
    {
        foreach (glob($dir . '*') ?: [] as $file) {
            if (filemtime($file) < time() - 86400) {
                @unlink($file);
            }
        }
    }

    /**
     * The JSON databases of the archive, as entry names; [''] when the upload is the JSON itself.
     *
     * @return list<string>
     */
    public function databases(): array
    {
        if (!$this->zip) {
            return [''];
        }
        $out = [];
        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $name = (string) $this->zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), '.json') && self::usable($name)) {
                $out[] = $name;
            }
        }
        sort($out);
        return $out;
    }

    private static function usable(string $entry): bool
    {
        foreach (explode('/', $entry) as $part) {
            if (in_array($part, self::IGNORED, true) || str_starts_with($part, '.')) {
                return false;
            }
        }
        return true;
    }

    /** @throws LapException */
    public function json(string $entry): string
    {
        if (!in_array($entry, $this->databases(), true)) {
            throw new LapException('lap_database_not_found');
        }
        if (!$this->zip) {
            if (filesize($this->path) > self::MAX_JSON) {
                throw new LapException('lap_too_large');
            }
            return (string) file_get_contents($this->path);
        }
        return $this->read($entry, self::MAX_JSON);
    }

    /**
     * The bytes of a resource of the database `$database`: looked up by bare name in the numbered
     * folders next to it. Null when the archive does not have it.
     */
    public function resource(string $database, string $name): ?string
    {
        $entry = $this->entry($database, $name);

        return $entry === null ? null : $this->read($entry, self::MAX_RESOURCE);
    }

    public function has(string $database, string $name): bool
    {
        return $this->entry($database, $name) !== null;
    }

    private function entry(string $database, string $name): ?string
    {
        if (!$this->zip) {
            return null;
        }
        $base = str_contains($database, '/') ? substr($database, 0, strrpos($database, '/') + 1) : '';
        if (!isset($this->index[$base])) {
            $this->index[$base] = [];
            $pattern = '~^' . preg_quote($base, '~') . '\d{4}/([^/]+)$~';
            for ($i = 0; $i < $this->zip->numFiles; $i++) {
                $entry = (string) $this->zip->getNameIndex($i);
                if (preg_match($pattern, $entry, $m)) {
                    $this->index[$base][$m[1]] ??= $entry;
                }
            }
        }
        return $this->index[$base][$name] ?? null;
    }

    private function read(string $entry, int $max): string
    {
        $stat = $this->zip->statName($entry);
        if (!$stat || $stat['size'] > $max) {
            throw new LapException('lap_too_large', $entry);
        }
        // The declared size bounds the read: an entry that lies about it is truncated, then refused.
        $data = $this->zip->getFromName($entry, $stat['size'] + 1);
        if ($data === false || strlen($data) !== $stat['size']) {
            throw new LapException('lap_bad_zip', $entry);
        }
        return $data;
    }
}
