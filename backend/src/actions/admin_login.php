<?php
declare(strict_types=1);

require_once __DIR__ . '/hub_login.php';

// Anmeldung an der Zentrale mit Discord. Derselbe OAuth-Ablauf und dieselbe
// Rückleitung wie beim Hub; Port 0 in hub_login_requests kennzeichnet die
// Zentrale. Statt eines Einmal-Codes für den Hub bekommt der Browser ein
// HttpOnly-Cookie, die Sitzung liegt nur als SHA-256 in admin_sessions.

const ADMIN_LOGIN_PORT = 0;
const ADMIN_SESSION_SECONDS = 43200;
const ADMIN_COOKIE = 'aublst_admin';
// Bindet die Anmeldung an den Browser, der sie begonnen hat. Lax, weil Discord per Link zurückleitet.
const ADMIN_STATE_COOKIE = 'aublst_admin_state';

function admin_login_available(array $cfg): bool {
    return discord_login_ready($cfg) && ($cfg['admin_role_id'] !== '' || $cfg['admin_user_ids'] !== []);
}

// Eine feste ID braucht keinen Bot; die Rolle kommt aus dem Zwischenstand (10 Minuten).
function discord_is_operator(PDO $pdo, array $cfg, string $discord_id, int $now, callable|string $http = 'discord_request'): bool {
    if (in_array($discord_id, $cfg['admin_user_ids'], true)) return true;
    if ($cfg['admin_role_id'] === '') return false;
    // Fällt Discord aus, gilt eine entzogene Betreiber-Rolle höchstens eine Stunde weiter.
    return in_array($cfg['admin_role_id'], hub_login_roles($pdo, $cfg, $discord_id, $now, $http, 3600), true);
}

function admin_login_start(PDO $pdo, array $cfg, int $now): array {
    if (!admin_login_available($cfg)) return ['status' => 503, 'error' => 'Die Discord-Anmeldung für die Zentrale ist auf diesem Server nicht eingerichtet.'];
    $state = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO hub_login_requests (state, port, hub_state, join_guild, expires_at) VALUES (?, ?, ?, 0, ?)')
        ->execute([$state, ADMIN_LOGIN_PORT, str_repeat('0', 32), hub_login_time($now + HUB_LOGIN_REQUEST_SECONDS)]);
    return ['redirect' => discord_authorize_url($cfg, $state, false), 'state' => $state];
}

// Ergebnis für discord.php: `admin` ist die Rückmeldung an die Zentrale (leer, denied
// oder failed), `session` das neue Token, wenn die Anmeldung geklappt hat.
function admin_login_finish(PDO $pdo, array $cfg, array $query, int $now, callable|string $http, ?string $browser_state): array {
    if (!is_string($query['state'] ?? null) || !hash_equals($query['state'], (string)$browser_state)) return ['admin' => 'failed'];
    $code = $query['code'] ?? null;
    if (isset($query['error']) || !is_string($code) || $code === '') {
        return ['admin' => ($query['error'] ?? null) === 'access_denied' ? '' : 'failed'];
    }
    $access = discord_exchange_code($cfg, $code, $http);
    $user = $access !== null ? discord_current_user($access, $http) : null;
    if ($user === null) return ['admin' => 'failed'];
    $roles = discord_member_roles($cfg, $user['id'], $http);
    hub_login_store_user($pdo, $user, $roles ?? [], $roles === null ? null : hub_login_time($now));
    if (!discord_is_operator($pdo, $cfg, $user['id'], $now, $http)) return ['admin' => 'denied'];
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO admin_sessions (token_hash, discord_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $user['id'], hub_login_time($now), hub_login_time($now + ADMIN_SESSION_SECONDS)]);
    return ['admin' => '', 'session' => $token];
}

function admin_session_user(PDO $pdo, string $token, int $now): ?array {
    if (!hub_login_hex_valid($token, 64)) return null;
    $select = $pdo->prepare('SELECT u.discord_id, u.name FROM admin_sessions s JOIN discord_users u ON u.discord_id = s.discord_id
        WHERE s.token_hash = ? AND s.expires_at >= ?');
    $select->execute([hash('sha256', $token), hub_login_time($now)]);
    $user = $select->fetch();
    return $user ? ['discord_id' => (string)$user['discord_id'], 'name' => (string)$user['name']] : null;
}

// Betreiber per Discord: das Cookie der Zentrale oder das Hub-Token im Header X-Hub-Login.
// `sent` sagt, ob überhaupt eine Discord-Anmeldung mitkam.
function operator_discord_user(PDO $pdo, array $cfg, array $server, array $cookies, int $now, callable|string $http = 'discord_request'): array {
    $hub = $server['HTTP_X_HUB_LOGIN'] ?? null;
    $cookie = $cookies[ADMIN_COOKIE] ?? null;
    $result = ['user' => null, 'sent' => is_string($hub) && $hub !== '' || is_string($cookie) && $cookie !== ''];
    if (!$result['sent'] || !admin_login_available($cfg)) return $result;
    $user = is_string($hub) && $hub !== '' ? hub_login_user($pdo, trim($hub), $now) : null;
    $user ??= is_string($cookie) ? admin_session_user($pdo, $cookie, $now) : null;
    if ($user !== null && discord_is_operator($pdo, $cfg, $user['discord_id'], $now, $http)) $result['user'] = $user;
    return $result;
}

function admin_session_cookie(array $cfg, string $value, int $expires, string $name = ADMIN_COOKIE, string $samesite = 'Strict'): void {
    setcookie($name, $value, [
        'expires' => $expires,
        'path' => '/',
        // Die Rückleitung nennt den öffentlichen Ursprung, auch hinter Cloudflare.
        'secure' => str_starts_with($cfg['redirect_uri'], 'https://'),
        'httponly' => true,
        'samesite' => $samesite,
    ]);
}

function admin_page_url(array $cfg): string {
    $url = preg_replace('#/backend/discord\.php/callback$#', '/admin/', $cfg['redirect_uri']);
    return $url !== null && $url !== $cfg['redirect_uri'] ? $url : '/admin/';
}

function action_admin_whoami(PDO $pdo): void {
    $cfg = discord_config();
    $user = operator_discord_user($pdo, $cfg, $_SERVER, $_COOKIE, time())['user'];
    respond_json(200, ['user' => $user !== null ? ['name' => $user['name']] : null, 'discord' => admin_login_available($cfg)]);
}

function action_admin_logout(PDO $pdo): void {
    $cookie = $_COOKIE[ADMIN_COOKIE] ?? null;
    if (is_string($cookie)) $pdo->prepare('DELETE FROM admin_sessions WHERE token_hash = ?')->execute([hash('sha256', $cookie)]);
    admin_session_cookie(discord_config(), '', 1);
    respond_json(200, ['ok' => true]);
}
