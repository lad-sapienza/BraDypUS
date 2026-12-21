<?php
/**
 * @copyright 2007-2022 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace DB;

class DBException extends \Exception
{
    /**
     * SQLSTATEs reserved for rules written by the database designer:
     * 45000 = MySQL/MariaDB `SIGNAL SQLSTATE '45000'`,
     * P0001 = PostgreSQL `RAISE EXCEPTION`.
     */
    private const USER_DEFINED_SQLSTATES = ['45000', 'P0001'];

    /**
     * Wraps a PDOException. The message stays the generic "Database error"
     * (SQL text, table and column names must not reach the client), unless the
     * error was raised on purpose by a trigger / stored routine: then
     * getRuleMessage() returns the message chosen by its author.
     */
    public static function fromPdo(\PDOException $e): self
    {
        return new self('Database error', 0, $e);
    }

    /**
     * True for "string data right truncation" (SQLSTATE 22001, MySQL strict mode and
     * PostgreSQL; MySQL also reports it as driver error 1406).
     */
    public function isValueTooLong(): bool
    {
        $prev = $this->getPrevious();
        if (!$prev instanceof \PDOException) {
            return false;
        }
        $state = $prev->errorInfo[0] ?? (string) $prev->getCode();
        return $state === '22001' || (int) ($prev->errorInfo[1] ?? 0) === 1406;
    }

    /**
     * What kind of constraint the database refused, so the user can be told in words instead of
     * "Database error": `db_not_null`, `db_unique`, `db_foreign_key`, `db_check`, `db_invalid_value`;
     * null for any other error (and for a rule written by the database designer, see getRuleMessage()).
     * The refused column is named when the engine says which: never the value, never the SQL.
     *
     * @return array{code: string, column: ?string}|null
     */
    public function classify(): ?array
    {
        $prev = $this->getPrevious();
        if (!$prev instanceof \PDOException) {
            return null;
        }
        $state = (string) ($prev->errorInfo[0] ?? $prev->getCode());
        $drv   = (int) ($prev->errorInfo[1] ?? 0);
        $msg   = (string) ($prev->errorInfo[2] ?? $prev->getMessage());

        $code = match (true) {
            $state === '23502', in_array($drv, [1048, 1364], true),
                stripos($msg, 'NOT NULL constraint failed') !== false => 'db_not_null',
            $state === '23505', $drv === 1062,
                stripos($msg, 'UNIQUE constraint failed') !== false,
                stripos($msg, 'PRIMARY KEY constraint failed') !== false => 'db_unique',
            $state === '23503', in_array($drv, [1451, 1452], true),
                stripos($msg, 'FOREIGN KEY constraint failed') !== false => 'db_foreign_key',
            $state === '23514', in_array($drv, [3819, 4025], true),
                stripos($msg, 'CHECK constraint failed') !== false => 'db_check',
            in_array($state, ['22P02', '22003', '22007', '22008', '22P05'], true),
                in_array($drv, [1264, 1265, 1292, 1366], true) => 'db_invalid_value',
            default => null,
        };
        if ($code === null) {
            return null;
        }

        $column = null;
        foreach ([
            '/\bcolumn "([^"]+)"/i',                   // PostgreSQL not-null / type errors
            '/\bKey \(([^,)=]+)\)=/',                  // PostgreSQL unique / foreign key: a single column
            "/\bColumn '([^']+)'/i",                   // MySQL 1048
            "/\bField '([^']+)' doesn't have/i",       // MySQL 1364
            "/\bfor column (?:[`']?\w+[`']?\.)*[`']?(\w+)/i", // MySQL 1366 and friends: `db`.`tb`.`col` -> col
            '/constraint failed: (?:\w+\.)?(\w+)\s*$/i', // SQLite: a single column
        ] as $re) {
            if (preg_match($re, $msg, $m)) {
                $column = $m[1];
                break;
            }
        }
        return ['code' => $code, 'column' => $column];
    }

    /**
     * Message of a user-defined database rule (trigger SIGNAL / RAISE
     * EXCEPTION), or null for any other database error.
     */
    public function getRuleMessage(): ?string
    {
        $prev = $this->getPrevious();
        if (!$prev instanceof \PDOException) {
            return null;
        }

        $state = $prev->errorInfo[0] ?? (string) $prev->getCode();
        if (!in_array($state, self::USER_DEFINED_SQLSTATES, true)) {
            return null;
        }

        $msg = (string) ($prev->errorInfo[2] ?? '');
        // PostgreSQL: "ERROR:  message\nCONTEXT: PL/pgSQL function …" — keep
        // only the first line, without the severity prefix.
        $msg = trim(strtok($msg, "\n") ?: '');
        $msg = trim(preg_replace('/^(ERROR|FATAL):\s*/', '', $msg));

        return $msg !== '' ? $msg : null;
    }
}
