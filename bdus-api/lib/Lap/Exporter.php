<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

declare(strict_types=1);

namespace Lap;

use DB\DBInterface;

/**
 * Writes the stored drawings back as a database the Laser Aided Profiler can open: a zip with the
 * Deposit JSON and the numbered folders of its resources (`0000/`, `0001/`…).
 *
 * The drawings carry their data as imported, so only what belongs to the database is made anew:
 * object ids, class and relation declarations, resource URLs.
 *
 * What Deposit requires, and silently drops otherwise: every descriptor name declared as a class
 * too; object-valued descriptors with their `dtype`; resources found by bare file name in the
 * numbered folders next to the JSON (used when `local_folder` is null).
 */
final class Exporter
{
    private const DATABASE = 'lap_data.json';
    private const DEPOSIT_VERSION = '1.6.54';
    private const PER_FOLDER = 5000;
    /** ASCII only, so that the result does not depend on how the reader decodes text. */
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var array<string, array<string, true>> class => its descriptor names */
    private array $classes = [];
    /** @var array<string, true> */
    private array $names = [];
    /** @var array<string, array{0: string, 1: string, 2: string}> class, relation, class */
    private array $classRelations = [];
    /** @var list<string> */
    private array $relations = [];
    /** @var list<array{src: string, tgt: int}> */
    private array $members = [];
    /** @var array<string, int> class + descriptors of a tag => its object */
    private array $tags = [];
    private int $objects = 0;

    /** @var array<string, string> lower-case file name => sha1, to keep names unique */
    private array $taken = [];
    /** @var array<string, string> sha1 + wanted name => name in the zip */
    private array $stored = [];

    /** @var resource */
    private $out;
    private \ZipArchive $zip;
    private int $missing = 0;

    public function __construct(
        private readonly DBInterface $db,
        private readonly string $projDir,
        private readonly string $tb,
    ) {
    }

    /**
     * @param string         $path      the zip to write
     * @param list<int>|null $recordIds only the drawings of these records; null = all, waiting ones too
     * @return array{drawings: int, files: int, missing: int} missing = resources lost from disk
     * @throws LapException
     */
    public function write(string $path, ?array $recordIds = null): array
    {
        $ids = $this->drawings($recordIds);
        if (!$ids) {
            throw new LapException('lap_nothing_to_export');
        }
        $this->classes = $this->names = $this->classRelations = $this->tags = $this->taken = $this->stored = [];
        $this->relations = $this->members = [];
        $this->objects = $this->missing = 0;

        $this->zip = new \ZipArchive();
        $json = tempnam(sys_get_temp_dir(), 'lap');
        if ($json === false || $this->zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new LapException('lap_write_failed');
        }
        try {
            $this->out = fopen($json, 'wb');
            $this->database($ids);
            fclose($this->out);

            if (!$this->zip->addFile($json, self::DATABASE) || !$this->zip->close()) {
                throw new LapException('lap_write_failed');
            }
        } finally {
            @unlink($json);
        }

        return ['drawings' => count($ids), 'files' => count($this->stored), 'missing' => $this->missing];
    }

    /** @return list<int> */
    private function drawings(?array $recordIds): array
    {
        $wanted = $recordIds === null ? null : array_flip($recordIds);
        $ids = [];
        foreach ($this->db->query('SELECT id, record_id FROM bdus_lap_drawings WHERE table_name = ? ORDER BY id', [$this->tb], 'read') ?: [] as $row) {
            if ($wanted === null || isset($wanted[(int) $row['record_id']])) {
                $ids[] = (int) $row['id'];
            }
        }
        return $ids;
    }

    /** Objects are written as they are read, one drawing at a time; the rest follows. */
    private function database(array $ids): void
    {
        $this->put('{"object_relation_graph":{"directed":true,"multigraph":true,"graph":{},"nodes":[');
        foreach ($ids as $id) {
            $row = $this->db->query('SELECT data FROM bdus_lap_drawings WHERE id = ?', [$id], 'read')[0];
            $this->drawing(Drawing::unpack((string) $row['data']));
        }
        $this->put('],"relations":[' . implode(',', $this->relations) . ']},');
        $this->relations = [];

        $graph = static fn(bool $multi, array $nodes, array $relations): array => [
            'directed' => true, 'multigraph' => $multi, 'graph' => new \stdClass(),
            'nodes' => $nodes, 'relations' => $relations,
        ];

        // Classes, then descriptor names, which Deposit keeps as classes too.
        $order = 0;
        $nodes = [];
        foreach ($this->classes as $class => $descriptors) {
            $nodes[] = ['id' => (string) $class, 'data' => ['order' => $order++, 'descriptors' => array_map('strval', array_keys($descriptors))]];
        }
        foreach (array_keys(array_diff_key($this->names, $this->classes)) as $name) {
            $nodes[] = ['id' => (string) $name, 'data' => ['order' => $order++]];
        }
        $classRelations = [];
        foreach ($this->classRelations as [$from, $label, $to]) {
            $classRelations[] = ['src' => $from, 'tgt' => $to, 'lbl' => $label];
            $classRelations[] = ['src' => $to, 'tgt' => $from, 'lbl' => "~{$label}"];
        }
        $memberNodes = array_map(static fn(array $n): array => ['id' => $n['id']], $nodes);
        for ($oid = 1; $oid <= $this->objects; $oid++) {
            $memberNodes[] = ['id' => $oid];
        }

        $rest = json_encode([
            'class_relation_graph'   => $graph(true, $nodes, $classRelations),
            'class_membership_graph' => $graph(false, $memberNodes, $this->members),
            'local_folder'           => null,
            'max_order'              => $order,
            'deposit_version'        => self::DEPOSIT_VERSION,
            'user_tools'             => [],
            'queries'                => new \stdClass(),
        ], self::JSON);
        $this->put(substr($rest, 1));
    }

    private function drawing(array $drawing): void
    {
        $sampleClass = $this->declareMap($drawing['map']);
        $sample = $this->object($sampleClass, $this->resources($drawing, 'S', $drawing['sample']));

        foreach ($drawing['children'] as $child) {
            $class = (string) $child['class'];
            $label = (string) $child['rel'];
            $oid = $this->object($class, $this->resources($drawing, $child['key'], $child['d']));
            $this->relate($sampleClass, $sample, $label, $class, $oid);

            foreach ($child['tags'] as $tag) {
                $key = md5(json_encode([$tag['class'], $tag['d']], self::JSON));
                $this->tags[$key] ??= $this->object((string) $tag['class'], $tag['d']);
                $this->relate($class, $oid, 'Tagged', (string) $tag['class'], $this->tags[$key]);
            }
        }
    }

    /**
     * Declares what the drawing's own settings name (`Sample.Id`, `Sample.Drawn.Photo.Image`), so
     * that classes with no object yet are there too.
     *
     * @return string the class of the sample, which the user may have renamed
     */
    private function declareMap(array $map): string
    {
        $sample = explode('.', (string) ($map['Sample.Id'] ?? ''))[0] ?: 'Sample';
        $this->classes[$sample] ??= [];

        foreach ($map as $path) {
            $parts = explode('.', (string) $path);
            if (count($parts) === 2) {
                $this->classes[$parts[0]][$parts[1]] = true;
                $this->names[$parts[1]] = true;
            } elseif (count($parts) === 4) {
                [$from, $label, $to, $name] = $parts;
                $this->classes[$to][$name] = true;
                $this->names[$name] = true;
                $this->classRelations["{$from}.{$label}.{$to}"] = [$from, $label, $to];
            }
        }
        return $sample;
    }

    private function object(string $class, array $descriptors): int
    {
        $oid = ++$this->objects;
        $this->classes[$class] ??= [];
        foreach (array_keys($descriptors) as $name) {
            $this->classes[$class][$name] = true;
            $this->names[$name] = true;
        }
        $this->members[] = ['src' => $class, 'tgt' => $oid];
        $this->put(($oid > 1 ? ',' : '') . json_encode(
            ['id' => $oid, 'data' => ['descriptors' => (object) $descriptors]],
            self::JSON
        ));

        return $oid;
    }

    private function relate(string $fromClass, int $from, string $label, string $toClass, int $to): void
    {
        $this->classRelations["{$fromClass}.{$label}.{$toClass}"] = [$fromClass, $label, $toClass];
        $this->relations[] = json_encode(['src' => $from, 'tgt' => $to, 'lbl' => $label], self::JSON);
        $this->relations[] = json_encode(['src' => $to, 'tgt' => $from, 'lbl' => "~{$label}"], self::JSON);
    }

    /**
     * The descriptors of one object with its resources pointing into the zip: those that are not
     * stored are left out, and a stored one the object had lost (an image another database kept) is
     * put back.
     */
    private function resources(array $drawing, string $owner, array $descriptors): array
    {
        $names = [];
        foreach ($descriptors as $name => $value) {
            if (Deposit::isResource($value)) {
                $names[(string) $name] = $value;
                unset($descriptors[$name]);
            }
        }
        foreach (array_keys($drawing['files']) as $key) {
            [$of, $name] = explode('|', $key, 2);
            if ($of === $owner) {
                $names[$name] ??= null;
            }
        }

        foreach ($names as $name => $original) {
            $file = $drawing['files']["{$owner}|{$name}"] ?? null;
            if ($file === null) {
                continue;
            }
            $source = $this->projDir . '/' . $file['path'];
            if (!is_file($source)) {
                $this->missing++;
                continue;
            }
            $entry = $this->add($source, $file);
            $descriptors[$name] = [
                'dtype' => 'DResource',
                'value' => [
                    'file:///' . $entry,
                    basename($entry),
                    true,
                    (bool) ($original['value'][3] ?? $file['image']),
                ],
            ];
        }
        return $descriptors;
    }

    /** Puts a file in the zip, once; returns its entry. Names are unique across all folders. */
    private function add(string $source, array $file): string
    {
        $wanted = preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['name']);
        $wanted = ltrim((string) $wanted, '.') ?: $file['sha1'];
        $id = $file['sha1'] . '/' . $wanted;
        if (isset($this->stored[$id])) {
            return $this->stored[$id];
        }

        $ext  = pathinfo($wanted, PATHINFO_EXTENSION);
        $stem = $ext === '' ? $wanted : substr($wanted, 0, -strlen($ext) - 1);
        $name = $wanted;
        // Compared without case: the LAP runs on Windows.
        for ($n = 1; isset($this->taken[strtolower($name)]) && $this->taken[strtolower($name)] !== $file['sha1']; $n++) {
            $name = $stem . $n . ($ext === '' ? '' : ".{$ext}");
        }
        if (isset($this->taken[strtolower($name)])) {
            // The same content under a name that differs only in case.
            foreach ($this->stored as $entry) {
                if (strcasecmp(basename($entry), $name) === 0) {
                    return $this->stored[$id] = $entry;
                }
            }
        }

        $entry = sprintf('%04d/%s', intdiv(count($this->taken), self::PER_FOLDER), $name);
        if (!$this->zip->addFile($source, $entry)) {
            throw new LapException('lap_write_failed');
        }
        // Photos are compressed already.
        if (!empty($file['image'])) {
            $this->zip->setCompressionName($entry, \ZipArchive::CM_STORE);
        }
        $this->taken[strtolower($name)] = $file['sha1'];

        return $this->stored[$id] = $entry;
    }

    private function put(string $text): void
    {
        if (fwrite($this->out, $text) !== strlen($text)) {
            throw new LapException('lap_write_failed');
        }
    }
}
