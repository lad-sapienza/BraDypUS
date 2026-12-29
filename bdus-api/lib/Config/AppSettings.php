<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 *
 * Storage for the application-level settings that previously lived in
 * config.json (status, max_image_size) and in welcome.md (welcome text).
 *
 * Post-M019 the canonical store is bdus_cfg_app (single row, id = 1).
 * Pre-M019 the values are read from the config.json array passed as $legacy.
 */

namespace Config;

use DB\DBInterface;

class AppSettings
{
    private const TABLE  = 'bdus_cfg_app';
    private const ROW_ID = 1;

    // ── Availability ─────────────────────────────────────────────────────────

    /**
     * Returns true when bdus_cfg_app exists and has a seeded row.
     */
    public static function isAvailable(DBInterface $db): bool
    {
        try {
            $row = $db->query(
                'SELECT id FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            return !empty($row);
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Read ─────────────────────────────────────────────────────────────────

    /**
     * Returns the app settings row as an associative array.
     * Keys: status (string), max_image_size (int), welcome (string), lang (string),
     * image_convert (int 0/1), image_format ('webp'|'jpg'), image_quality (int),
     * image_dpi (int).
     *
     * Falls back to sensible defaults when the row is missing.
     */
    public static function get(DBInterface $db): array
    {
        try {
            $rows = $db->query(
                'SELECT status, max_image_size, welcome, color, bdus_version, allow_self_registration, lang,
                        image_convert, image_format, image_quality, image_dpi
                   FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            if (!empty($rows)) {
                return $rows[0];
            }
        } catch (\Throwable) {
            // Table not yet created, or a column not yet added by a pending
            // migration (M041/M042/M045) — either way, fall back to the safe
            // defaults below rather than break every caller until the admin
            // applies the upgrade.
        }
        return [
            'status'                  => 'on',
            'max_image_size'          => 0,
            'welcome'                 => '',
            'color'                   => 'indigo',
            'bdus_version'            => null,
            'allow_self_registration' => 0,
            'lang'                    => 'en',
            'image_convert'           => 0,
            'image_format'            => 'webp',
            'image_quality'           => 85,
            'image_dpi'               => 72,
        ];
    }

    /**
     * The stored derived-image presets (raw, normalised list; [] when none).
     *
     * Read with its own query on purpose: before M048 is applied the column
     * does not exist, and bundling it into get() would make every other setting
     * fall back to its default until the upgrade is applied.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getImagePresets(DBInterface $db): array
    {
        try {
            $rows = $db->query(
                'SELECT image_presets FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            $decoded = json_decode((string) ($rows[0]['image_presets'] ?? ''), true);
            return is_array($decoded) ? array_values($decoded) : [];
        } catch (\Throwable) {
            return []; // column not yet added by M048
        }
    }

    /**
     * Persists the derived-image presets. The list must already be validated
     * (Image\Presets::normalize()). No-op until M048 has been applied.
     */
    public static function saveImagePresets(DBInterface $db, array $presets): void
    {
        try {
            $db->query(
                'UPDATE ' . self::TABLE . ' SET image_presets = ? WHERE id = ?',
                [json_encode(array_values($presets), JSON_UNESCAPED_UNICODE), self::ROW_ID],
                'boolean'
            );
        } catch (\Throwable) {
            // column not yet added by M048
        }
    }

    // ── MCP ───────────────────────────────────────────────────────────────────

    /**
     * The MCP settings of the application: `enabled` (the endpoint answers),
     * `write` and `delete` (the tools that change data may be used), `guide`
     * (text added to the `guide` tool). Everything is off until M052 has been
     * applied and an administrator switches it on.
     *
     * Read with its own query, like the image presets: bundling the columns
     * into get() would break every other setting until the upgrade is applied.
     *
     * @return array{enabled: bool, write: bool, delete: bool, guide: string}
     */
    public static function getMcp(DBInterface $db): array
    {
        try {
            $rows = $db->query(
                'SELECT mcp_enabled, mcp_write, mcp_delete, mcp_guide FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            $row = $rows[0] ?? [];
        } catch (\Throwable) {
            $row = []; // columns not yet added by M052
        }
        return [
            'enabled' => !empty($row['mcp_enabled']),
            'write'   => !empty($row['mcp_write']),
            'delete'  => !empty($row['mcp_delete']),
            'guide'   => (string) ($row['mcp_guide'] ?? ''),
        ];
    }

    /**
     * Persists the MCP settings; only the keys present in $mcp are changed.
     * Returns false when M052 has not been applied yet.
     */
    public static function saveMcp(DBInterface $db, array $mcp): bool
    {
        $data = [];
        foreach (['enabled' => 'mcp_enabled', 'write' => 'mcp_write', 'delete' => 'mcp_delete'] as $key => $col) {
            if (array_key_exists($key, $mcp)) {
                $data[$col] = $mcp[$key] ? 1 : 0;
            }
        }
        if (array_key_exists('guide', $mcp)) {
            $data['mcp_guide'] = trim((string) $mcp['guide']);
        }
        if (!$data) {
            return true;
        }
        try {
            $db->query(
                'UPDATE ' . self::TABLE . ' SET ' . implode(', ', array_map(fn($k) => "{$k} = ?", array_keys($data))) . ' WHERE id = ?',
                [...array_values($data), self::ROW_ID],
                'boolean'
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ── CORS ──────────────────────────────────────────────────────────────────

    /**
     * Origins whose pages may call this application from a browser (see
     * Http\Cors). Empty until M070 has been applied and a list is saved.
     *
     * @return string[]
     */
    public static function getCorsOrigins(DBInterface $db): array
    {
        try {
            $rows = $db->query('SELECT cors_origins FROM ' . self::TABLE . ' WHERE id = ?', [self::ROW_ID], 'read');
            return array_values(array_filter(explode(' ', (string) ($rows[0]['cors_origins'] ?? ''))));
        } catch (\Throwable) {
            return []; // column not yet added by M070
        }
    }

    /**
     * Persists the origins; they must already be normalised (Http\Cors::normalize()).
     * Returns false until M070 has been applied.
     */
    public static function saveCorsOrigins(DBInterface $db, array $origins): bool
    {
        try {
            $db->query(
                'UPDATE ' . self::TABLE . ' SET cors_origins = ? WHERE id = ?',
                [$origins ? implode(' ', $origins) : null, self::ROW_ID],
                'boolean'
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Text search ───────────────────────────────────────────────────────────

    /** Do the text searches of this application ignore accents? False until M071. */
    public static function getAccentInsensitive(DBInterface $db): bool
    {
        try {
            $rows = $db->query('SELECT accent_insensitive FROM ' . self::TABLE . ' WHERE id = ?', [self::ROW_ID], 'read');
            return !empty($rows[0]['accent_insensitive']);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Applies from the next request. Returns false until M071 has been applied. */
    public static function saveAccentInsensitive(DBInterface $db, bool $on): bool
    {
        try {
            $db->query('UPDATE ' . self::TABLE . ' SET accent_insensitive = ? WHERE id = ?', [$on ? 1 : 0, self::ROW_ID], 'boolean');
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Char maps ─────────────────────────────────────────────────────────────

    /**
     * The application's own char map presets, `name => list | map | string`
     * (see Config\CharPalette). Empty until M056 has been applied.
     *
     * @return array<string, mixed>
     */
    public static function getCharMaps(DBInterface $db): array
    {
        try {
            $rows = $db->query(
                'SELECT char_maps FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            $decoded = json_decode((string) ($rows[0]['char_maps'] ?? ''), true);
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable) {
            return []; // column not yet added by M056
        }
    }

    /**
     * Persists the char map presets; they must already be validated
     * (CharPalette::validateCustom()). Returns false until M056 has been applied.
     */
    public static function saveCharMaps(DBInterface $db, array $maps): bool
    {
        try {
            $db->query(
                'UPDATE ' . self::TABLE . ' SET char_maps = ? WHERE id = ?',
                [$maps ? json_encode($maps, JSON_UNESCAPED_UNICODE) : null, self::ROW_ID],
                'boolean'
            );
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    // ── Write ─────────────────────────────────────────────────────────────────

    /**
     * Persists status, max_image_size, color, allow_self_registration, lang and
     * the image-conversion settings to bdus_cfg_app.
     *
     * Accepted keys: status, max_image_size, color, allow_self_registration, lang,
     * image_convert, image_format, image_quality, image_dpi.
     * Unknown keys are silently ignored.
     */
    public static function save(DBInterface $db, array $settings): void
    {
        $allowed = [
            'status', 'max_image_size', 'color', 'allow_self_registration', 'lang',
            'image_convert', 'image_format', 'image_quality', 'image_dpi',
        ];
        $data    = array_intersect_key($settings, array_flip($allowed));

        if (isset($data['allow_self_registration'])) {
            $data['allow_self_registration'] = $data['allow_self_registration'] ? 1 : 0;
        }
        if (isset($data['image_convert'])) {
            $data['image_convert'] = $data['image_convert'] ? 1 : 0;
        }
        if (isset($data['image_format']) && $data['image_format'] !== 'jpg') {
            $data['image_format'] = 'webp';
        }
        if (isset($data['image_quality'])) {
            $data['image_quality'] = max(1, min(100, (int) $data['image_quality']));
        }
        if (isset($data['image_dpi'])) {
            $data['image_dpi'] = max(1, (int) $data['image_dpi']);
        }

        if (empty($data)) {
            return;
        }

        $setParts = array_map(fn($k) => "{$k} = ?", array_keys($data));
        try {
            $db->query(
                'UPDATE ' . self::TABLE . ' SET ' . implode(', ', $setParts) . ' WHERE id = ?',
                [...array_values($data), self::ROW_ID],
                'boolean'
            );
        } catch (\Throwable) {
            // A column not yet added by a pending migration (M041/M042/M045) —
            // no-op until the admin applies the pending upgrade, rather than error.
        }
    }

    // ── Welcome text ──────────────────────────────────────────────────────────

    /**
     * Returns the welcome Markdown text (empty string if not set).
     */
    public static function getWelcome(DBInterface $db): string
    {
        try {
            $rows = $db->query(
                'SELECT welcome FROM ' . self::TABLE . ' WHERE id = ?',
                [self::ROW_ID],
                'read'
            );
            return $rows[0]['welcome'] ?? '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Saves the welcome Markdown text.
     */
    public static function saveWelcome(DBInterface $db, string $content): void
    {
        $db->query(
            'UPDATE ' . self::TABLE . ' SET welcome = ? WHERE id = ?',
            [$content, self::ROW_ID],
            'boolean'
        );
    }
}
