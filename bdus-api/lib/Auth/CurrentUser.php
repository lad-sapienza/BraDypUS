<?php

namespace Auth;

/**
 * Holds the authenticated user's data for the current request.
 *
 * Populated from validated JWT claims at bootstrap (constants.php).
 * Replaces direct $_SESSION['user'] access throughout the codebase.
 *
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */
class CurrentUser
{
    private static array $data = [];

    /**
     * Populate from JWT claims, a user array, or an API key record.
     * Expected keys: id, name, email, privilege, app
     * API key sets: id=0, name, privilege, is_api_key=true, key_id, read_only; a key
     * that belongs to a user has the user's id, name, email and privilege instead.
     */
    public static function set(array $data): void
    {
        self::$data = $data;
    }

    /**
     * Return a specific field, or the whole array when no key is given.
     */
    public static function get(string $key = null)
    {
        if ($key === null) {
            return self::$data;
        }
        return self::$data[$key] ?? null;
    }

    public static function id(): ?int
    {
        return isset(self::$data['id']) ? (int) self::$data['id'] : null;
    }

    public static function privilege(): ?int
    {
        return isset(self::$data['privilege']) ? (int) self::$data['privilege'] : null;
    }

    /**
     * Returns true when the request carries a valid identity — either a
     * JWT-authenticated user (id > 0) or a valid API key (is_api_key = true).
     */
    public static function isAuthenticated(): bool
    {
        return !empty(self::$data['id']) || !empty(self::$data['is_api_key']);
    }

    /**
     * Returns true when the request came with an API key, with or without a user.
     */
    public static function isApiKey(): bool
    {
        return !empty(self::$data['is_api_key']);
    }

    /** Returns true for an API key that may not write anything (M069). */
    public static function isReadOnly(): bool
    {
        return !empty(self::$data['read_only']);
    }
}
