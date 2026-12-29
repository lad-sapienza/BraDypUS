<?php

namespace Bdus\Controllers;

/**
 * OAuth2 / SSO controller.
 *
 * Supported providers: google, orcid
 *
 * Flow  (v5.9.0: the application is the first URL path segment)
 * ────
 * 1. Frontend calls GET /{app}/api/auth/oauth/{provider}/redirect?origin=ORIGIN
 *    → returns JSON { url: "..." }  (the provider authorization URL)
 *
 * 2. Frontend navigates (window.location.href) to that URL.
 *
 * 3. Provider redirects back to the registered redirect_uri:
 *    GET /{app}/api/auth/oauth/{provider}/callback?code=...&state=...
 *    (the signed `state` carries the app; there is no `?app=` query)
 *
 * 4. PHP verifies state, exchanges code for tokens, resolves the user,
 *    issues a BraDypUS JWT, and redirects the browser to:
 *    {origin}/oauth-callback?token={jwt}&app={app}
 *    On error:
 *    {origin}/oauth-callback?error={code}&app={app}
 *
 * Provider credentials are read from projects/{app}/config.json under the
 * key "oauth":
 *   {
 *     "oauth": {
 *       "google": { "client_id": "...", "client_secret": "..." },
 *       "orcid":  { "client_id": "...", "client_secret": "..." }
 *     }
 *   }
 *
 * User lookup
 * ──────────
 * On callback the controller tries:
 *   1. Match by (oauth_provider, oauth_sub) — returning user
 *   2. For Google only: match by email — auto-links the account on first use
 *   3. No match → error 'no_account', with a signed one-time `pending`
 *      token attached (see buildPendingIdentity()) so the frontend can
 *      offer either of:
 *        - POST /{app}/api/auth/oauth/link     — link this identity to an
 *          existing account after verifying its password
 *        - POST /{app}/api/auth/oauth/register — self-signup with just an email
 *          (same allow_self_registration + Mailer gate as email
 *          self-registration, see Controllers\Login::register())
 *
 * ORCID note: ORCID's public API does not expose the user's email, so the
 * email-match auto-link (step 2) never applies to it — every first-time
 * ORCID user goes through step 3 above.
 *
 * @copyright 2007-2025 Julian Bogdani
 * @license AGPL-3.0; see LICENSE
 */

use DB\System\Manage;

class OAuth extends \Bdus\Controller
{
    private const SUPPORTED = ['google', 'orcid'];

    // State token TTL in seconds (10 minutes)
    private const STATE_TTL = 600;

    // Pending-identity token TTL in seconds (10 minutes) — the window a user
    // has to complete either the link or the register step after no_account.
    private const PENDING_TTL = 600;

    // ── Public endpoints ─────────────────────────────────────────────────────

    /**
     * GET /{app}/api/auth/oauth/{provider}/redirect?origin=ORIGIN
     *
     * Returns JSON { url: "..." } — the authorization URL to redirect to.
     * The caller (frontend) is responsible for navigating to it.
     */
    public function redirect(): void
    {
        $provider = $this->get['provider'] ?? '';
        $origin   = $this->get['origin']   ?? '';

        if (!in_array($provider, self::SUPPORTED, true)) {
            http_response_code(400);
            $this->returnJson(['status' => 'error', 'text' => 'unsupported_provider']);
            return;
        }

        if (!$origin) {
            http_response_code(400);
            $this->returnJson(['status' => 'error', 'text' => 'origin_required']);
            return;
        }

        $origin = $this->trustedOrigin($origin, $provider);
        if ($origin === null) {
            http_response_code(400);
            $this->returnJson(['status' => 'error', 'text' => 'origin_not_allowed']);
            return;
        }

        $creds = $this->getCredentials($provider);
        if (!$creds) {
            http_response_code(503);
            $this->returnJson(['status' => 'error', 'text' => 'provider_not_configured']);
            return;
        }

        $state    = $this->buildState(APP, $origin);
        $oauthObj = $this->makeProvider($provider, $creds, APP);
        $url      = $oauthObj->getAuthorizationUrl([
            'state' => $state,
            'scope' => $this->scopes($provider),
        ]);

        $this->returnJson(['status' => 'success', 'url' => $url]);
    }

    /**
     * GET /{app}/api/auth/oauth/{provider}/callback?code=...&state=...
     *
     * This is the redirect_uri: it must be reachable by the browser.
     * On success  → 302 to {origin}/oauth-callback?token=JWT&app=APP
     * On failure  → 302 to {origin}/oauth-callback?error=CODE&app=APP
     */
    public function callback(): void
    {
        $provider = $this->get['provider'] ?? '';
        $code     = $this->get['code']     ?? '';
        $state    = $this->get['state']    ?? '';

        if (!in_array($provider, self::SUPPORTED, true) || !$code || !$state) {
            $this->redirectError('invalid_request', '');
            return;
        }

        // Verify state and extract origin
        $stateData = $this->verifyState($state, APP);
        if (!$stateData) {
            $this->redirectError('invalid_state', '');
            return;
        }

        // Checked here, not only in redirect(): the state is signed, but anybody can ask for one,
        // and on that request the caller chooses the headers. This request is the user's browser.
        $origin = $this->trustedOrigin((string) $stateData['origin'], $provider);
        if ($origin === null) {
            $this->redirectError('invalid_state', '');
            return;
        }

        $creds = $this->getCredentials($provider);
        if (!$creds) {
            $this->redirectError('provider_not_configured', $origin);
            return;
        }

        try {
            $oauthObj  = $this->makeProvider($provider, $creds, APP);
            $tokenObj  = $oauthObj->getAccessToken('authorization_code', ['code' => $code]);

            // ORCID includes the iD and name directly in the token response;
            // calling getResourceOwner() is unnecessary and would require a
            // per-user URL template substitution.
            $ownerData = ($provider === 'orcid')
                ? []
                : $oauthObj->getResourceOwner($tokenObj)->toArray();

            [$sub, $email, $name] = $this->extractIdentity($provider, $tokenObj, $ownerData);

            $user = $this->resolveUser($provider, $sub, $email);
            if (!$user) {
                $pending = $this->buildPendingIdentity($provider, $sub, $name, APP);
                $this->redirectError('no_account', $origin, ['pending' => $pending]);
                return;
            }

            // Auto-link: store oauth_sub on first login via this provider
            if (empty($user['oauth_sub'])) {
                $mgr = new Manage($this->db);
                $mgr->editRow('bdus_users', (int) $user['id'], [
                    'oauth_provider' => $provider,
                    'oauth_sub'      => $sub,
                ]);
            }

            $token = \JWT\JwtManager::generate($user, APP);
            \Auth\SessionCookie::issue(APP, $token, $this->db);
            $this->log->info("OAuth2 login via {$provider} for user {$user['id']}");

            $this->redirectSuccess($token, APP, $origin);

        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->redirectError('oauth_error', $origin);
        }
    }

    /**
     * POST /{app}/api/auth/oauth/link
     *
     * Attaches the OAuth identity carried by a pending token (issued on a
     * prior no_account redirect) to an existing account, after verifying
     * that account's password — proves ownership rather than trusting a
     * self-reported email, which anyone completing any OAuth flow could type.
     */
    public function link(): void
    {
        if (!$this->db) {
            $this->returnJson(['status' => 'error', 'code' => 'app_not_found']);
            return;
        }

        $pending  = (string) ($this->post['pending']  ?? '');
        $email    = trim((string) ($this->post['email'] ?? ''));
        $password = (string) ($this->post['password'] ?? '');

        $identity = $this->verifyPendingIdentity($pending, APP);
        if (!$identity) {
            $this->returnJson(['status' => 'error', 'code' => 'invalid_or_expired_pending']);
            return;
        }

        $loginCtrl = new Login($this->get, $this->post, $this->request);
        $loginCtrl->setDB($this->db);
        $loginCtrl->setCfg($this->cfg);
        $loginCtrl->setLog($this->log);

        try {
            $user = $loginCtrl->authenticate($email, $password);
        } catch (\Exception $e) {
            $expected = ['app_not_found', 'email_password_needed', 'login_data_not_valid', 'account_locked'];
            $code = in_array($e->getMessage(), $expected, true) ? $e->getMessage() : 'generic_error';
            $this->returnJson(['status' => 'error', 'code' => $code]);
            return;
        }

        try {
            $mgr = new Manage($this->db);
            $mgr->editRow('bdus_users', (int) $user['id'], [
                'oauth_provider' => $identity['provider'],
                'oauth_sub'      => $identity['sub'],
            ]);
        } catch (\Throwable $e) {
            // Most likely the unique (oauth_provider, oauth_sub) index (M022):
            // this identity got linked to some other account in the meantime.
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'oauth_identity_already_linked']);
            return;
        }

        $token = \JWT\JwtManager::generate($user, APP);
        \Auth\SessionCookie::issue(APP, $token, $this->db);
        $this->log->info("OAuth2 identity ({$identity['provider']}) linked to user {$user['id']}");
        $this->returnJson(['status' => 'success', 'code' => 'ok', 'token' => $token]);
    }

    /**
     * POST /{app}/api/auth/oauth/register
     *
     * Self-signup for a first-time OAuth identity with no matching account:
     * only an email is asked for (the provider already proved the identity —
     * ORCID just doesn't hand back an email to auto-match on). Same
     * allow_self_registration + Mailer gate, same pending-approval outcome
     * (privilege 40) as Controllers\Login::register().
     */
    public function register(): void
    {
        if (!$this->db) {
            $this->returnJson(['status' => 'error', 'code' => 'app_not_found']);
            return;
        }

        $pending = (string) ($this->post['pending'] ?? '');
        $email   = trim((string) ($this->post['email'] ?? ''));

        $identity = $this->verifyPendingIdentity($pending, APP);
        if (!$identity) {
            $this->returnJson(['status' => 'error', 'code' => 'invalid_or_expired_pending']);
            return;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->returnJson(['status' => 'error', 'code' => 'email_not_valid']);
            return;
        }
        if (empty(\Config\AppSettings::get($this->db)['allow_self_registration'])) {
            $this->returnJson(['status' => 'error', 'code' => 'registration_not_available']);
            return;
        }
        if (!\Mail\Mailer::isConfigured()) {
            $this->returnJson(['status' => 'error', 'code' => 'email_not_configured']);
            return;
        }
        if (\Bdus\Utils::isDuplicateEmail($this->db, $email)) {
            $this->returnJson(['status' => 'error', 'code' => 'email_present']);
            return;
        }

        $name = $identity['name'] ?: $email;

        try {
            $mgr = new Manage($this->db);
            $mgr->addRow('bdus_users', [
                'name'      => $name,
                'email'     => $email,
                // Inert hash: not derivable from any real password input, so
                // password login stays impossible for an OAuth-only account
                // until (if ever) Controllers\Login::confirmPasswordReset()
                // replaces it with a real one.
                'password'       => \Auth\Password::hash(bin2hex(random_bytes(32))),
                'privilege'      => 40,
                'oauth_provider' => $identity['provider'],
                'oauth_sub'      => $identity['sub'],
            ]);

            $loginCtrl = new Login($this->get, $this->post, $this->request);
            $loginCtrl->setDB($this->db);
            $loginCtrl->setCfg($this->cfg);
            $loginCtrl->setLog($this->log);
            $loginCtrl->sendRegistrationEmails($mgr, APP, $name, $email);

            $this->returnJson(['status' => 'success', 'code' => 'ok_user_add']);
        } catch (\Throwable $e) {
            $this->log->error($e);
            $this->returnJson(['status' => 'error', 'code' => 'error_user_add']);
        }
    }

    // ── State token helpers ──────────────────────────────────────────────────

    /**
     * Build a signed state token: base64url(payload).signature
     *
     * Payload JSON: { app, origin, nonce, ts }
     */
    private function buildState(string $app, string $origin): string
    {
        $payload = base64_encode(json_encode([
            'app'    => $app,
            'origin' => $origin,
            'nonce'  => bin2hex(random_bytes(16)),
            'ts'     => time(),
        ]));

        $sig = hash_hmac('sha256', $payload, $this->jwtSecret($app));
        return $payload . '.' . $sig;
    }

    /**
     * Verify a state token; return the decoded payload array or null on failure.
     */
    private function verifyState(string $state, string $app): ?array
    {
        $parts = explode('.', $state, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$payload, $sig] = $parts;

        $expected = hash_hmac('sha256', $payload, $this->jwtSecret($app));
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $data = json_decode(base64_decode($payload), true);
        if (!is_array($data) || ($data['ts'] + self::STATE_TTL) < time()) {
            return null;
        }

        return $data;
    }

    /**
     * Build a signed token carrying the OAuth identity that just failed to
     * resolve to an account — {provider, sub, name, app, ts} — so a follow-up
     * request (link or register) can trust `sub` without redoing the whole
     * provider round-trip. Same base64+HMAC shape as buildState().
     */
    private function buildPendingIdentity(string $provider, string $sub, ?string $name, string $app): string
    {
        $payload = base64_encode(json_encode([
            'provider' => $provider,
            'sub'      => $sub,
            'name'     => $name,
            'app'      => $app,
            'ts'       => time(),
        ]));

        $sig = hash_hmac('sha256', $payload, $this->jwtSecret($app));
        return $payload . '.' . $sig;
    }

    /**
     * Verify a pending-identity token; return the decoded payload or null.
     */
    private function verifyPendingIdentity(string $token, string $app): ?array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$payload, $sig] = $parts;

        $expected = hash_hmac('sha256', $payload, $this->jwtSecret($app));
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        $data = json_decode(base64_decode($payload), true);
        if (!is_array($data) || ($data['ts'] + self::PENDING_TTL) < time() || ($data['app'] ?? null) !== $app) {
            return null;
        }
        if (!in_array($data['provider'] ?? '', self::SUPPORTED, true) || empty($data['sub'])) {
            return null;
        }

        return $data;
    }

    private function jwtSecret(string $app): string
    {
        $base = MAIN_DIR . "projects/{$app}";
        foreach (["{$base}/.jwt_secret", "{$base}/cfg/.jwt_secret"] as $c) {
            if (file_exists($c)) {
                return trim(file_get_contents($c));
            }
        }
        // Fallback: generate (mirrors JwtManager behaviour)
        $secret = bin2hex(random_bytes(32));
        file_put_contents("{$base}/.jwt_secret", $secret);
        chmod("{$base}/.jwt_secret", 0600);
        return $secret;
    }

    // ── Provider factory ─────────────────────────────────────────────────────

    /**
     * @return \League\OAuth2\Client\Provider\AbstractProvider
     */
    private function makeProvider(string $provider, array $creds, string $app): object
    {
        $callbackUrl = $this->callbackUrl($provider, $app);

        switch ($provider) {
            case 'google':
                return new \League\OAuth2\Client\Provider\Google([
                    'clientId'     => $creds['client_id'],
                    'clientSecret' => $creds['client_secret'],
                    'redirectUri'  => $callbackUrl,
                ]);

            case 'orcid':
                // ORCID iD and display name are returned in the token response
                // itself (no separate userinfo call needed for /authenticate scope).
                // urlResourceOwnerDetails is required by GenericProvider but never
                // called — we pass a placeholder and skip getResourceOwner().
                return new \League\OAuth2\Client\Provider\GenericProvider([
                    'clientId'                => $creds['client_id'],
                    'clientSecret'            => $creds['client_secret'],
                    'redirectUri'             => $callbackUrl,
                    'urlAuthorize'            => 'https://orcid.org/oauth/authorize',
                    'urlAccessToken'          => 'https://orcid.org/oauth/token',
                    'urlResourceOwnerDetails' => 'https://orcid.org/oauth/userinfo',
                    'scopeSeparator'          => ' ',
                ]);
        }

        throw new \InvalidArgumentException("Unknown provider: {$provider}");
    }

    private function scopes(string $provider): array
    {
        return match ($provider) {
            'google' => ['openid', 'email', 'profile'],
            'orcid'  => ['/authenticate'],
            default  => [],
        };
    }

    // ── Identity extraction ──────────────────────────────────────────────────

    /**
     * Extract (sub, email, name) from provider token / resource owner.
     *
     * @return array{string, string|null, string|null}
     */
    private function extractIdentity(string $provider, $tokenObj, array $owner): array
    {
        switch ($provider) {
            case 'google':
                // Google resource owner exposes getId(), getEmail(), getName()
                $sub   = $owner['sub']   ?? $owner['id']    ?? '';
                $email = $owner['email'] ?? null;
                $name  = $owner['name']  ?? null;
                return [$sub, $email, $name];

            case 'orcid':
                // ORCID token response contains an 'orcid' field with the iD.
                // The resource-owner URL is per-user and doesn't provide email
                // via the public API. We extract the iD from the token values.
                $values = $tokenObj->getValues();
                $sub    = $values['orcid'] ?? ($owner['orcid-identifier']['path'] ?? '');
                // ORCID public API does not return email
                $name = null;
                if (isset($owner['name'])) {
                    $given  = $owner['name']['given-names']['value']  ?? '';
                    $family = $owner['name']['family-name']['value']  ?? '';
                    $name   = trim("$given $family") ?: null;
                }
                return [$sub, null, $name];
        }

        return ['', null, null];
    }

    // ── User resolution ──────────────────────────────────────────────────────

    /**
     * Resolve the BraDypUS user from OAuth identity.
     *
     * Strategy:
     *  1. Match by (oauth_provider, oauth_sub)
     *  2. Match by email (Google only, auto-links on first use)
     *  3. null → no account
     */
    private function resolveUser(string $provider, string $sub, ?string $email): ?array
    {
        $mgr = new Manage($this->db);

        // getBySQLSafe: tolerates M039/M040 columns not existing yet on this
        // app (migrations apply only after a successful login, and OAuth
        // callback resolves the user before that gate runs) — see
        // Manage::getBySQLSafe() and Login::authenticate().
        $mayBeMissing = Manage::USERS_LATE_COLUMNS;

        // 1. Sub match
        if ($sub) {
            $rows = $mgr->getBySQLSafe('bdus_users', 'oauth_provider = ? AND oauth_sub = ?', [$provider, $sub], $mayBeMissing);
            if (!empty($rows[0])) {
                $u = $rows[0];
                unset($u['password'], $u['settings']);
                return $u;
            }
        }

        // 2. Email match (Google only)
        if ($email && $provider === 'google') {
            $rows = $mgr->getBySQLSafe('bdus_users', 'email = ?', [$email], $mayBeMissing);
            if (!empty($rows[0])) {
                $u = $rows[0];
                unset($u['password'], $u['settings']);
                return $u;
            }
        }

        return null;
    }

    // ── Redirect helpers ─────────────────────────────────────────────────────

    private function redirectSuccess(string $token, string $app, string $origin): void
    {
        $url = rtrim($origin, '/') . '/oauth-callback?'
             . http_build_query(['token' => $token, 'app' => $app]);
        header("Location: {$url}", true, 302);
        exit;
    }

    private function redirectError(string $code, string $origin, array $extra = []): void
    {
        if (!$origin) {
            // Last-resort: no origin available (state was invalid or missing).
            // Output JSON and return — the caller always follows with `return`
            // so no further output will be generated.
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'text' => $code]);
            return;
        }
        $url = rtrim($origin, '/') . '/oauth-callback?'
             . http_build_query(['error' => $code, 'app' => APP] + $extra);
        header("Location: {$url}", true, 302);
        exit;
    }

    /**
     * The token travels to this address, so only two kinds are accepted: the host that serves
     * this API (the one the provider calls back) and the application's CORS origins.
     *
     * @return ?string the origin in its normal form, null when it is not to be trusted
     */
    private function trustedOrigin(string $origin, string $provider): ?string
    {
        preg_match('#^https?://[^/]+#', $this->callbackUrl($provider, APP), $m);
        try {
            $origin = \Http\Cors::normalize([$origin])[0] ?? null;
            $own    = \Http\Cors::normalize([$m[0] ?? ''])[0] ?? null;
        } catch (\InvalidArgumentException) {
            return null;
        }
        if ($origin === null) {
            return null;
        }
        return $origin === $own || in_array($origin, \Config\AppSettings::getCorsOrigins($this->db), true)
            ? $origin
            : null;
    }

    private function callbackUrl(string $provider, string $app): string
    {
        $scheme = $this->externalScheme();
        $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $base   = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
        // v5.9.0: the application is the first path segment. The signed `state`
        // still carries the app; no `?app=` query is needed.
        return "{$scheme}://{$host}{$base}/{$app}/api/auth/oauth/{$provider}/callback";
    }

    /**
     * Scheme of the request as the browser sees it.
     *
     * BraDypUS is normally deployed behind a TLS-terminating reverse proxy, so
     * the PHP<->proxy hop is plain HTTP and $_SERVER['HTTPS'] is unset even
     * though the user is on https://. Trust X-Forwarded-Proto when present
     * (the proxy must set it and strip any client-supplied copy); fall back to
     * the direct connection otherwise.
     */
    private function externalScheme(): string
    {
        $fwd = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
        if ($fwd !== '') {
            // "https, http" when several proxies chain — the first hop is the browser's
            $fwd = strtolower(trim(explode(',', $fwd)[0]));
            if ($fwd === 'https' || $fwd === 'http') {
                return $fwd;
            }
        }
        return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    }

    // ── Config helpers ───────────────────────────────────────────────────────

    private function getCredentials(string $provider): ?array
    {
        $configFile = MAIN_DIR . "projects/" . APP . "/config.json";
        if (!file_exists($configFile)) {
            return null;
        }
        $cfg = json_decode(file_get_contents($configFile), true);
        $creds = $cfg['oauth'][$provider] ?? null;
        if (!is_array($creds) || empty($creds['client_id']) || empty($creds['client_secret'])) {
            return null;
        }
        return $creds;
    }
}
