<?php
declare(strict_types=1);

require_once __DIR__ . '/../discord.php';
require_once __DIR__ . '/admin_login.php';

// Anmeldung des Hubs mit Discord: Der Browser landet nur mit einem Einmal-Code
// beim Hub, das Token holt der Hub selbst. Code und Token liegen nur als SHA-256.

const HUB_LOGIN_REQUEST_SECONDS = 600;
const HUB_LOGIN_CODE_SECONDS = 120;
const HUB_LOGIN_TOKEN_SECONDS = 7776000;

// UTC, damit die Fristen unabhängig von Zeitzone und NOW() des Datenbankservers gelten.
function hub_login_time(int $unix): string {
    return gmdate('Y-m-d H:i:s', $unix);
}

function hub_login_hex_valid(mixed $value, int $length): bool {
    return is_string($value) && (bool)preg_match('/^[0-9a-f]{' . $length . '}$/', $value);
}

function hub_login_start(PDO $pdo, array $cfg, array $query, int $now): array {
    if (!discord_login_ready($cfg)) return ['status' => 503, 'error' => 'Die Discord-Anmeldung ist auf diesem Server nicht eingerichtet.'];
    $port = $query['port'] ?? null;
    if (!is_string($port) || !ctype_digit($port) || (int)$port < 1024 || (int)$port > 65535) {
        return ['status' => 400, 'error' => 'Der Port muss zwischen 1024 und 65535 liegen.'];
    }
    if (!hub_login_hex_valid($query['hub_state'] ?? null, 32)) return ['status' => 400, 'error' => 'hub_state fehlt oder ist ungültig.'];
    $join = ($query['join'] ?? '') === '1';
    $state = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO hub_login_requests (state, port, hub_state, join_guild, expires_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$state, (int)$port, $query['hub_state'], $join ? 1 : 0, hub_login_time($now + HUB_LOGIN_REQUEST_SECONDS)]);
    return ['redirect' => discord_authorize_url($cfg, $state, $join)];
}

function hub_login_loopback(array $request, string $result): array {
    return ['redirect' => 'http://127.0.0.1:' . (int)$request['port'] . '/callback?hub_state=' . $request['hub_state'] . '&' . $result];
}

function hub_login_callback(PDO $pdo, array $cfg, array $query, int $now, callable|string $http = 'discord_request', ?string $admin_state = null): array {
    $state = $query['state'] ?? null;
    $select = $pdo->prepare('SELECT port, hub_state, join_guild FROM hub_login_requests WHERE state = ? AND code_hash IS NULL AND expires_at >= ?');
    $select->execute([is_string($state) ? $state : '', hub_login_time($now)]);
    $request = $select->fetch();
    if (!$request) return ['status' => 400, 'error' => 'Diese Anmeldung ist abgelaufen. Bitte im Hub oder in der Zentrale neu starten.'];
    // Ab hier ist der state verbraucht, auch bei Fehlern.
    $pdo->prepare('DELETE FROM hub_login_requests WHERE state = ?')->execute([$state]);
    if ((int)$request['port'] === ADMIN_LOGIN_PORT) return admin_login_finish($pdo, $cfg, $query, $now, $http, $admin_state);
    $code = $query['code'] ?? null;
    if (isset($query['error']) || !is_string($code) || $code === '') {
        return hub_login_loopback($request, ($query['error'] ?? null) === 'access_denied' ? 'error=denied' : 'error=failed');
    }

    $access = discord_exchange_code($cfg, $code, $http);
    $user = $access !== null ? discord_current_user($access, $http) : null;
    if ($user === null) return hub_login_loopback($request, 'error=failed');

    $problems = [];
    if ((int)$request['join_guild'] === 1) $problems[] = discord_join_guild($cfg, $user['id'], $access, $http);
    // Discord ignoriert die Rolle beim Beitritt, wenn der Nutzer schon Mitglied ist, darum immer auch setzen.
    $problems[] = discord_set_hub_role($cfg, $user['id'], true, $http);
    foreach (array_filter($problems) as $problem) error_log('[aublst] Hub-Rolle beim Anmelden: ' . $problem);

    $roles = discord_member_roles($cfg, $user['id'], $http);
    hub_login_store_user($pdo, $user, $roles ?? [], $roles === null ? null : hub_login_time($now));

    $one_time = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO hub_login_requests (state, port, hub_state, join_guild, code_hash, discord_id, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([bin2hex(random_bytes(32)), $request['port'], $request['hub_state'], $request['join_guild'], hash('sha256', $one_time), $user['id'], hub_login_time($now + HUB_LOGIN_CODE_SECONDS)]);
    return hub_login_loopback($request, 'code=' . $one_time);
}

function hub_login_store_user(PDO $pdo, array $user, array $roles, ?string $checked_at): void {
    $exists = $pdo->prepare('SELECT 1 FROM discord_users WHERE discord_id = ?');
    $exists->execute([$user['id']]);
    $params = [$user['name'], json_encode($roles), $checked_at, $user['id']];
    if ($exists->fetchColumn()) {
        $pdo->prepare('UPDATE discord_users SET name = ?, roles = ?, roles_checked_at = ? WHERE discord_id = ?')->execute($params);
    } else {
        $pdo->prepare('INSERT INTO discord_users (name, roles, roles_checked_at, discord_id) VALUES (?, ?, ?, ?)')->execute($params);
    }
}

function hub_login_redeem(PDO $pdo, string $code, int $now): ?array {
    $hash = hash('sha256', $code);
    $select = $pdo->prepare('SELECT discord_id FROM hub_login_requests WHERE code_hash = ? AND expires_at >= ?');
    $select->execute([$hash, hub_login_time($now)]);
    $discord_id = $select->fetchColumn();
    if ($discord_id === false) return null;
    // Wer das Löschen gewinnt, bekommt das Token; ein gleichzeitiger zweiter Versuch geht leer aus.
    $delete = $pdo->prepare('DELETE FROM hub_login_requests WHERE code_hash = ? AND expires_at >= ?');
    $delete->execute([$hash, hub_login_time($now)]);
    if ($delete->rowCount() !== 1) return null;
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO hub_logins (token_hash, discord_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
        ->execute([hash('sha256', $token), $discord_id, hub_login_time($now), hub_login_time($now + HUB_LOGIN_TOKEN_SECONDS)]);
    $name = $pdo->prepare('SELECT name FROM discord_users WHERE discord_id = ?');
    $name->execute([$discord_id]);
    return ['token' => $token, 'name' => (string)$name->fetchColumn()];
}

function hub_login_user(PDO $pdo, string $token, int $now): ?array {
    if (!hub_login_hex_valid($token, 64)) return null;
    $hash = hash('sha256', $token);
    $select = $pdo->prepare('SELECT u.discord_id, u.name FROM hub_logins l JOIN discord_users u ON u.discord_id = l.discord_id
        WHERE l.token_hash = ? AND l.expires_at >= ?');
    $select->execute([$hash, hub_login_time($now)]);
    $user = $select->fetch();
    if (!$user) return null;
    $pdo->prepare('UPDATE hub_logins SET last_used_at = ? WHERE token_hash = ?')->execute([hub_login_time($now), $hash]);
    return ['discord_id' => (string)$user['discord_id'], 'name' => (string)$user['name']];
}

// Rollen aus dem Zwischenstand; nach 10 Minuten neu abfragen. Antwortet Discord nicht, gilt der alte Stand bis 24 Stunden.
function hub_login_roles(PDO $pdo, array $cfg, string $discord_id, int $now, callable|string $http = 'discord_request', int $stale = 86400): array {
    $select = $pdo->prepare('SELECT roles, roles_checked_at FROM discord_users WHERE discord_id = ?');
    $select->execute([$discord_id]);
    $row = $select->fetch();
    if (!$row) return [];
    $stored = json_decode((string)$row['roles'], true);
    $stored = is_array($stored) ? $stored : [];
    $checked = $row['roles_checked_at'];
    if ($checked !== null && (string)$checked > hub_login_time($now - 600)) return $stored;
    // Kurze Fristen, damit ein hängendes Discord nicht die Katalog-Anfrage des Hubs mitreißt.
    if ($http === 'discord_request') $http = static fn(string $m, string $u, array $h, ?string $b): array => discord_request($m, $u, $h, $b, 3, 5);
    $fresh = discord_member_roles($cfg, $discord_id, $http);
    if ($fresh !== null) {
        $pdo->prepare('UPDATE discord_users SET roles = ?, roles_checked_at = ? WHERE discord_id = ?')
            ->execute([json_encode($fresh), hub_login_time($now), $discord_id]);
        return $fresh;
    }
    return $checked !== null && (string)$checked >= hub_login_time($now - $stale) ? $stored : [];
}

function hub_login_logout(PDO $pdo, array $cfg, string $token, callable|string $http = 'discord_request'): void {
    $hash = hash('sha256', $token);
    $select = $pdo->prepare('SELECT discord_id FROM hub_logins WHERE token_hash = ?');
    $select->execute([$hash]);
    $discord_id = $select->fetchColumn();
    if ($discord_id === false) return;
    $pdo->prepare('DELETE FROM hub_logins WHERE token_hash = ?')->execute([$hash]);
    $others = $pdo->prepare('SELECT COUNT(*) FROM hub_logins WHERE discord_id = ?');
    $others->execute([$discord_id]);
    if ((int)$others->fetchColumn() > 0 || !discord_login_ready($cfg)) return;
    $problem = discord_set_hub_role($cfg, (string)$discord_id, false, $http);
    if ($problem !== null) error_log('[aublst] Hub-Rolle beim Abmelden: ' . $problem);
}

// Ein discord_users-Eintrag bleibt, solange ein Token, eine Sitzung der Zentrale oder ein offener Login auf ihn zeigt.
function delete_expired_hub_logins(PDO $pdo, int $now): array {
    $time = hub_login_time($now);
    $result = [];
    foreach ([
        'requests' => 'DELETE FROM hub_login_requests WHERE expires_at < ?',
        'logins' => 'DELETE FROM hub_logins WHERE expires_at < ?',
        'admin_sessions' => 'DELETE FROM admin_sessions WHERE expires_at < ?',
    ] as $key => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$time]);
        $result[$key] = $stmt->rowCount();
    }
    $stmt = $pdo->prepare('DELETE FROM discord_users
        WHERE discord_id NOT IN (SELECT discord_id FROM hub_logins)
          AND discord_id NOT IN (SELECT discord_id FROM admin_sessions)
          AND discord_id NOT IN (SELECT discord_id FROM hub_login_requests WHERE discord_id IS NOT NULL AND expires_at >= ?)');
    $stmt->execute([$time]);
    $result['users'] = $stmt->rowCount();
    return $result;
}

function action_hub_login(PDO $pdo): void {
    guard_auth_rate_limit($pdo, false, null);
    $code = get_json_input()['code'] ?? null;
    $login = hub_login_hex_valid($code, 64) ? hub_login_redeem($pdo, $code, time()) : null;
    if ($login === null) {
        record_auth_failure($pdo, false, null);
        respond_json(401, ['error' => 'Der Anmeldecode ist unbekannt oder abgelaufen.']);
    }
    respond_json(200, $login);
}

function action_hub_logout(PDO $pdo): void {
    $token = get_json_input()['token'] ?? null;
    if (is_string($token)) hub_login_logout($pdo, discord_config(), $token);
    respond_json(200, ['ok' => true]);
}
