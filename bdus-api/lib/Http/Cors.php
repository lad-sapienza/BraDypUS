<?php

/**
 * @copyright 2007-2026 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Http;

use Bdus\Router;
use Config\AppSettings;
use DB\DB;

/**
 * Cross-origin access, one allow-list per application (`bdus_cfg_app.cors_origins`,
 * M070). Off by default: with an empty list only pages served by this host reach
 * the application from a browser.
 *
 * The few public GET endpoints that exist before an application is chosen (the
 * list of applications, the instance info) answer any origin: a front-end hosted
 * elsewhere needs them to show its login page, and anyone can read them anyway.
 */
class Cors
{
    /** Public, read-only paths that carry no application. */
    private const OPEN_PATHS = ['/api/auth/apps', '/api/info', '/api/new-app/status'];

    /**
     * Sends the headers for this request, if it gets any, and tells whether it is
     * a preflight that the caller must answer (204) and stop.
     */
    public static function handle(string $root): bool
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin === '') {
            return false;
        }
        $preflight = ($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS';
        $method    = $preflight
            ? ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '')
            : ($_SERVER['REQUEST_METHOD'] ?? '');
        [$app, $path] = Router::resolveRequest();

        if (self::allows($root, $app, $path, $method, $origin)) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Credentials: true');
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept');
            header('Vary: Origin');
        }
        return $preflight;
    }

    /** May a page at $origin call $path of $app with $method? */
    public static function allows(string $root, ?string $app, string $path, string $method, string $origin): bool
    {
        if ($app === null) {
            return in_array($method, ['GET', 'HEAD'], true) && in_array($path, self::OPEN_PATHS, true);
        }
        return in_array($origin, self::originsOf($root, $app), true);
    }

    /** The list of an application; empty when it cannot be read. */
    private static function originsOf(string $root, string $app): array
    {
        if ($app === '.' || $app === '..' || !is_dir($root . 'projects/' . $app)) {
            return [];
        }
        try {
            return AppSettings::getCorsOrigins(new DB($app));
        } catch (\Throwable $e) {
            error_log('BraDypUS CORS: cannot read the settings of ' . $app . ': ' . $e->getMessage());
            return [];
        }
    }

    /**
     * The address for a link sent by email, such as a password reset: the link carries a
     * secret, so the caller's Origin header, which anybody can write, is used only when it
     * is the server's own name or one of the application's CORS origins.
     *
     * The port of the server's own name is not compared: a proxy may pass the name without
     * it. Nothing here protects against a forged Host header on a web server that answers
     * to any name.
     *
     * @param string   $origin Origin header of the request, '' when there is none
     * @param string   $host   Host header: `name` or `name:port`
     * @param string[] $listed the application's CORS origins
     */
    public static function linkOrigin(string $origin, string $host, bool $https, array $listed): string
    {
        $own = ($https ? 'https' : 'http') . '://' . $host;
        try {
            $origin = self::normalize([$origin])[0] ?? null;
        } catch (\InvalidArgumentException) {
            return $own;
        }
        if ($origin === null) {
            return $own;
        }
        if (in_array($origin, $listed, true)) {
            return $origin;
        }
        $sameName = parse_url($origin, PHP_URL_HOST) === strtolower((string) parse_url($own, PHP_URL_HOST));
        // never downgrade a link to plain HTTP on a server reached over HTTPS
        return $sameName && (!$https || str_starts_with($origin, 'https://')) ? $origin : $own;
    }

    /**
     * Checks and normalises a list of origins (an array, or one string with
     * spaces, commas or new lines). An origin is `http(s)://host[:port]`, as a
     * browser writes it: no path, no wildcard.
     *
     * @return string[]
     * @throws \InvalidArgumentException with the first value that is not an origin
     */
    public static function normalize(array|string $input): array
    {
        $values = is_array($input) ? $input : preg_split('/[\s,]+/', $input);
        $out    = [];
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('?');
            }
            $value = rtrim(trim($value), '/');
            if ($value === '') {
                continue;
            }
            $origin = strtolower($value);
            if (preg_match('#^(https?)://([a-z0-9._-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?$#', $origin, $m) !== 1) {
                throw new \InvalidArgumentException($value);
            }
            // A browser leaves the default port out of the Origin header.
            $port = $m[3] ?? '';
            if ($port !== '' && (int) $port === ($m[1] === 'https' ? 443 : 80)) {
                $origin = $m[1] . '://' . $m[2];
            }
            $out[$origin] = true;
        }
        return array_keys($out);
    }
}
