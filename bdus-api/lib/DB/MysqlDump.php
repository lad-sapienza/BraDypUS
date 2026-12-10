<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB;

use Spatie\DbDumper\Compressors\GzipCompressor;
use Spatie\DbDumper\Databases\MySql;

/**
 * Backup and restore of a MySQL / MariaDB database with the engine's own tools (`mysqldump`,
 * `mysql`). A dump holds functions and procedures, and with them (as with triggers) `DELIMITER`
 * blocks, which only the client reads.
 */
class MysqlDump
{
    public function __construct(
        private readonly string $database,
        private readonly string $user,
        private readonly string $password,
        private readonly ?string $host = null,
        private readonly ?int $port = null,
    ) {}

    /** Writes a gzipped dump of the whole database, stored routines included. */
    public function dump(string $file): void
    {
        $dumper = MySql::create()
            ->setDbName($this->database)
            ->setUserName($this->user)
            ->setPassword($this->password)
            ->includeRoutines();
        if ($this->host) {
            $dumper->setHost($this->host);
        }
        if ($this->port) {
            $dumper->setPort($this->port);
        }
        $dumper->useCompressor(new GzipCompressor())->dumpToFile($file);
    }

    /**
     * Runs a dump (.sql or .sql.gz) through the client, which stops at the first error: what
     * comes before it is already restored.
     */
    public function restore(string $file): void
    {
        @set_time_limit(0);

        $in = gzopen($file, 'rb');
        if (!$in) {
            throw new \RuntimeException("Cannot read {$file}");
        }

        $credentials = tempnam(sys_get_temp_dir(), 'bdus');
        $errors      = tmpfile();
        try {
            chmod($credentials, 0600);
            file_put_contents($credentials, sprintf(
                "[client]\nuser=\"%s\"\npassword=\"%s\"\n",
                addcslashes($this->user, '\\"'),
                addcslashes($this->password, '\\"')
            ));

            // --binary-mode: no client commands but DELIMITER are read from the file.
            $command = ['mysql', "--defaults-extra-file={$credentials}", '--binary-mode', '--max-allowed-packet=1G'];
            if ($this->host || $this->port) {
                $command[] = '--host=' . ($this->host ?: '127.0.0.1');
            }
            if ($this->port) {
                $command[] = "--port={$this->port}";
            }
            $command[] = $this->database;

            $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => $errors], $pipes);
            if (!is_resource($process)) {
                throw new \RuntimeException('Cannot run the mysql client');
            }
            while (($line = gzgets($in)) !== false) {
                $line = self::withoutDefiner($line);
                // A client that stopped on an error no longer reads.
                for ($done = 0; $done < strlen($line); $done += $written) {
                    $written = @fwrite($pipes[0], substr($line, $done));
                    if (!$written) {
                        break 2;
                    }
                }
            }
            fclose($pipes[0]);
            $exit = proc_close($process);

            if ($exit !== 0) {
                rewind($errors);
                throw new \RuntimeException(trim((string) stream_get_contents($errors)) ?: "mysql exited with {$exit}");
            }
        } finally {
            gzclose($in);
            fclose($errors);
            @unlink($credentials);
        }
    }

    /**
     * A line of a dump without its DEFINER: routines, triggers and views are then created as the
     * application's own user. Naming another one takes a privilege that user usually lacks, and
     * the restore would stop after the object has already been dropped. Rows of data never start
     * like a definition and are left alone.
     */
    public static function withoutDefiner(string $line): string
    {
        if (!str_starts_with($line, 'CREATE ') && !str_starts_with($line, '/*!')) {
            return $line;
        }
        $definer = 'DEFINER=`(?:[^`]|``)*`@`(?:[^`]|``)*`';

        return preg_replace(["#/\\*!\\d+\\s+{$definer}\\s*\\*/ ?#", "#{$definer} ?#"], '', $line) ?? $line;
    }
}
