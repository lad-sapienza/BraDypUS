<?php

/**
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

namespace Bdus;

use Monolog\Logger;
use DB\DB;
use Config\Config;
use Adbar\Dot;

/**
 * Resolves the controller and method from the current request, enforces the
 * auth gate, injects dependencies (DB, Config, Log), and calls the method.
 *
 * Receives DB and Logger from App after they have been initialised and
 * migrations have run. The request arrays come in via dispatch() so the
 * class is independent of superglobals and easy to unit-test.
 */
class Dispatcher
{
    public function __construct(
        private readonly ?DB     $db,
        private readonly Logger  $log,
    ) {}

    private function tooManyRequests(int $retryAfter): void
    {
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'code' => 'too_many_requests'], JSON_UNESCAPED_UNICODE);
    }

    public function dispatch(array $get, array $post, array $request): void
    {
        $obj    = $get['obj']    ?? 'home_ctrl';
        $method = $get['method'] ?? 'showAll';

        try {
            // ── Major upgrade gate ────────────────────────────────────────────
            // During a major upgrade, only 'none'-privilege routes (public,
            // app-independent) and the Upgrade controller itself are accessible.
            // All authenticated routes are blocked until the upgrade completes.
            // Using the privilege level (not a hardcoded list) means any future
            // public route is automatically allowed through.
            $required = Router::requiredPrivilege($obj, $method);

            if (defined('BDUS_MAJOR_UPGRADE') && BDUS_MAJOR_UPGRADE) {
                if ($required !== 'none' && $obj !== 'Bdus\\Controllers\\Upgrade') {
                    // 409 Conflict: the app needs a major upgrade before this
                    // operation can proceed. Not 503 (which signals "server down"
                    // to monitoring/load-balancers). The client reads the body,
                    // recognises the code, and redirects to the login/upgrade flow.
                    http_response_code(409);
                    header('Content-Type: application/json');
                    echo json_encode(
                        ['status' => 'error', 'code' => 'major_upgrade_required'],
                        JSON_UNESCAPED_UNICODE
                    );
                    return;
                }
            }

            // ── Auth gate ─────────────────────────────────────────────────────

            // A public route may still want to know who is asking (never requiring it): it identifies
            // the caller when credentials are sent and lets anonymous requests through.
            $optionalAuth = $required === 'none' && Router::authIsOptional($obj, $method);

            if ($required !== 'none' || $optionalAuth) {
                // A browser tag cannot send the header: for the read-only file routes the
                // session cookie identifies the user (checked below like a header token).
                if (!\Auth\CurrentUser::isAuthenticated() && defined('APP') && Router::acceptsCookie($obj, $method)) {
                    \Auth\SessionCookie::authenticate(APP);
                }

                // (A public route that merely wants to know who is asking skips this for an anonymous
                // request: no credential, nothing to check or count.)
                if (!\Auth\CurrentUser::isAuthenticated() && $this->db
                    && (!$optionalAuth || \Auth\ApiKeyAuth::hasCredential())) {
                    $ip = \Auth\ClientIp::get();
                    // An address that keeps presenting bad credentials is refused
                    // before any key lookup.
                    if ($wait = \Auth\RateLimiter::blocked('BAD_KEY_IP', $ip)) {
                        $this->tooManyRequests($wait);
                        return;
                    }
                    if (!\Auth\ApiKeyAuth::attempt($this->db) && \Auth\ApiKeyAuth::hasCredential()) {
                        \Auth\RateLimiter::hit('BAD_KEY_IP', $ip);
                    }
                }

                // API-key traffic only: people signed in with a JWT are never limited.
                if (\Auth\CurrentUser::isApiKey()) {
                    $isWrite = !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true);
                    // Every MCP call is a POST: what counts is the tool it calls.
                    if ($obj === 'Bdus\\Controllers\\Mcp') {
                        $isWrite = \Mcp\Server::isWriteCall((string) file_get_contents('php://input'));
                    }
                    $keyId   = (int) \Auth\CurrentUser::get('key_id');
                    $wait    = \Auth\RateLimiter::hit($isWrite ? 'KEY_WRITE' : 'KEY_READ', \Auth\RateLimiter::keyBucket($keyId))
                            ?: \Auth\RateLimiter::hit('KEY_IP', \Auth\ClientIp::get());
                    if ($wait) {
                        $this->tooManyRequests($wait);
                        return;
                    }
                }

                if (!\Auth\CurrentUser::isAuthenticated() && !$optionalAuth) {
                    http_response_code(401);
                    header('Content-Type: application/json');
                    echo json_encode(['status' => 'error', 'code' => 'unauthenticated'], JSON_UNESCAPED_UNICODE);
                    return;
                }

                // For human users: verify token_version and refresh privilege from DB.
                // This ensures privilege changes and explicit revocations take effect
                // immediately, without waiting for the token to expire.
                if (\Auth\CurrentUser::isAuthenticated() && !\Auth\CurrentUser::isApiKey() && $this->db) {
                    $row = $this->db->query(
                        'SELECT privilege, token_version FROM bdus_users WHERE id = ?',
                        [\Auth\CurrentUser::id()],
                        'read'
                    )[0] ?? null;

                    if (!$row || (int) $row['token_version'] !== \Auth\CurrentUser::get('tkv')) {
                        if (!$optionalAuth) {
                            http_response_code(401);
                            header('Content-Type: application/json');
                            echo json_encode(['status' => 'error', 'code' => 'token_invalidated'], JSON_UNESCAPED_UNICODE);
                            return;
                        }
                        // A revoked or stale session on a public route: the caller is just anonymous
                        \Auth\CurrentUser::set([]);
                    } else {
                        // Privilege is always read from the DB — the JWT value is ignored.
                        \Auth\CurrentUser::set(array_merge(
                            \Auth\CurrentUser::get(),
                            ['privilege' => (int) $row['privilege']]
                        ));
                    }
                }

                if (\Auth\CurrentUser::isApiKey() && !$optionalAuth && !Router::apiKeyMayReach(
                    $obj, $method, $required,
                    \Auth\CurrentUser::privilege(),
                    // for the routes, a user's groups open what a key's own group opens
                    \Auth\CurrentUser::get('has_groups') || \Auth\CurrentUser::get('group_id') ? 1 : null
                )) {
                    http_response_code(403);
                    header('Content-Type: application/json');
                    echo json_encode(['status' => 'error', 'code' => 'not_enough_privilege'], JSON_UNESCAPED_UNICODE);
                    return;
                }

                if (\Auth\CurrentUser::isApiKey() && !$optionalAuth && \Auth\CurrentUser::isReadOnly()
                    && !Router::readOnlyKeyMayReach($obj, $method, $required)) {
                    http_response_code(403);
                    header('Content-Type: application/json');
                    echo json_encode(['status' => 'error', 'code' => 'key_read_only'], JSON_UNESCAPED_UNICODE);
                    return;
                }
            }

            // ── Controller validation ─────────────────────────────────────────
            // No route matched (Router left obj/method unset): a plain 404, for a
            // client that looks only at the HTTP status. Reached after the auth
            // gate, so an anonymous caller still gets 401 and learns nothing.
            if (!isset($get['obj']) && !isset($get['method'])
                && str_contains((string) ($_SERVER['REQUEST_URI'] ?? ''), '/api')) {
                http_response_code(404);
                header('Content-Type: application/json');
                echo json_encode(
                    ['status' => 'error', 'code' => 'route_not_found', 'message' => 'No such endpoint.'],
                    JSON_UNESCAPED_UNICODE
                );
                return;
            }

            if (!method_exists($obj, $method)) {
                throw new \Exception("Object {$obj} does not have method {$method}");
            }

            if (!is_a($obj, \Bdus\Controller::class, true)) {
                throw new \Exception("{$obj} must extend \\Bdus\\Controller");
            }

            // ── DI: build and inject dependencies ─────────────────────────────
            $ctrl = new $obj($get, $post, $request);

            if ($this->db) {
                $ctrl->setDB($this->db);
            }

            $ctrl->setLog($this->log);

            // Skip Config when:
            //  a) a major upgrade is pending (system tables don't exist yet), or
            //  b) this is an Upgrade endpoint (never needs Config).
            $skipConfig = (defined('BDUS_MAJOR_UPGRADE') && BDUS_MAJOR_UPGRADE)
                       || $obj === 'Bdus\\Controllers\\Upgrade';

            if (defined('APP') && !$skipConfig) {
                $config = new Config(new Dot(), MAIN_DIR . 'projects/' . APP . '/', $this->db);
                $ctrl->setCfg($config);
                \Auth\Authorization::setAppStatus($config->get('main.status'));
                \Auth\Authorization::setReadOnlyTables(array_values(array_filter(
                    $config->get('tables.*.name') ?: [],
                    fn($t) => $config->get("tables.$t.is_view")
                        && ($config->get("tables.$t.view_writable") ?: 'none') === 'none'
                )));
                \Template\Loader::setDb($this->db);

                if ($this->db) {
                    $db     = $this->db;
                    $access = null;
                    \Auth\Authorization::setAccessProvider(
                        function () use ($db, $config, &$access): \Auth\Access {
                            return $access ??= \Auth\Access::forCurrentUser($db, $config);
                        }
                    );
                }
            }

            $ctrl->$method();

        } catch (\Throwable $e) {
            $this->log->error($e);
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode([
                'status'  => 'error',
                'code'    => 'dispatch_error',
                'message' => 'The server was unable to complete the request.',
                'debug'   => (defined('DEBUG_ON') && DEBUG_ON) ? $e->getMessage() : null,
            ], JSON_UNESCAPED_UNICODE);
        }
    }

}
