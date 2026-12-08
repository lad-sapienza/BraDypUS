<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

/**
 * An uploaded LAP database: a zip with the Deposit JSON and its numbered resource folders
 * (`0000/`, `0001/`…), or the JSON alone. It is larger than the usual upload limit, so it arrives
 * through the chunked upload of the imports (`Upload\Temp`).
 *
 * The content is untrusted. Nothing is ever extracted by its path: the caller asks for a JSON entry
 * the archive listed, or for a resource by bare file name, and gets the bytes.
 */
final class Archive
{
    private const MAX_JSON     = 629_145_600;     // 600 MB
    private const MAX_RESOURCE = 104_857_600;     // 100 MB
    private const IGNORED      = ['_backup', '_deleted', '_thumbnails', '__MACOSX'];

    private ?\ZipArchive $zip = null;
    /** @var array<string, array<string, string>> folder of a JSON => file name => entry */
    private array $index = [];

    private function __construct(private readonly string $path)
    {
    }

    /**
     * @param string $path the uploaded file
     * @throws LapException
     */
    public static function open(string $path): self
    {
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
