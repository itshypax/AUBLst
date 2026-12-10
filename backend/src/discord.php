<?php
declare(strict_types=1);

const DISCORD_API = 'https://discord.com/api/v10';

function discord_config(): array {
    return [
        'client_id' => DISCORD_CLIENT_ID,
        'client_secret' => DISCORD_CLIENT_SECRET,
        'bot_token' => DISCORD_BOT_TOKEN,
        'guild_id' => DISCORD_GUILD_ID,
        'hub_role_id' => DISCORD_HUB_ROLE_ID,
        'redirect_uri' => DISCORD_REDIRECT_URI,
        'admin_role_id' => DISCORD_ADMIN_ROLE_ID,
        'admin_user_ids' => array_values(array_filter(array_map('trim', explode(',', DISCORD_ADMIN_USER_IDS)), 'ctype_digit')),
    ];
}

// Die Hub-Rolle ist optional, alles andere nötig.
function discord_login_ready(array $cfg): bool {
    foreach (['client_id', 'client_secret', 'bot_token', 'guild_id', 'redirect_uri'] as $key) {
        if (($cfg[$key] ?? '') === '') return false;
    }
    return true;
}

function discord_request(string $method, string $url, array $headers, ?string $body, int $connect_seconds = 5, int $timeout_seconds = 15): array {
    if (!function_exists('curl_init')) return ['status' => 0, 'body' => null, 'error' => 'PHP hat kein curl.'];
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => $connect_seconds,
        CURLOPT_TIMEOUT => $timeout_seconds,
    ]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($curl);
    if ($raw === false) return ['status' => 0, 'body' => null, 'error' => 'Discord nicht erreicht: ' . curl_error($curl)];
    $decoded = json_decode((string)$raw, true);
    return ['status' => (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => is_array($decoded) ? $decoded : null, 'error' => null];
}

function discord_bot_call(array $cfg, string $method, string $path, ?array $json, callable $http): array {
    $headers = ['Authorization: Bot ' . $cfg['bot_token']];
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    // Ein PUT ohne Body bekäme von Discord 411, also leer mit Content-Length 0.
    $body = $json !== null ? json_encode($json) : (in_array($method, ['PUT', 'POST'], true) ? '' : null);
    return $http($method, DISCORD_API . $path, $headers, $body);
}

// Nur Status und Discord-Meldung, nie Token oder Geheimnis.
function discord_error_text(array $reply): string {
    if ($reply['error'] !== null) return mb_substr((string)$reply['error'], 0, 300);
    $message = is_array($reply['body']) && is_string($reply['body']['message'] ?? null) ? ': ' . $reply['body']['message'] : '';
    return mb_substr('Discord antwortet ' . $reply['status'] . $message, 0, 300);
}

function discord_authorize_url(array $cfg, string $state, bool $join): string {
    return 'https://discord.com/oauth2/authorize?' . http_build_query([
        'client_id' => $cfg['client_id'],
        'response_type' => 'code',
        'scope' => $join ? 'identify guilds.join' : 'identify',
        'redirect_uri' => $cfg['redirect_uri'],
        'state' => $state,
    ]);
}

function discord_exchange_code(array $cfg, string $code, callable|string $http = 'discord_request'): ?string {
    $reply = $http('POST', DISCORD_API . '/oauth2/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'client_id' => $cfg['client_id'],
        'client_secret' => $cfg['client_secret'],
        'grant_type' => 'authorization_code',
        'code' => $code,
        'redirect_uri' => $cfg['redirect_uri'],
    ]));
    $token = $reply['status'] === 200 && is_array($reply['body']) ? ($reply['body']['access_token'] ?? null) : null;
    return is_string($token) && $token !== '' ? $token : null;
}

function discord_current_user(string $access, callable|string $http = 'discord_request'): ?array {
    $reply = $http('GET', DISCORD_API . '/users/@me', ['Authorization: Bearer ' . $access], null);
    $user = $reply['status'] === 200 ? $reply['body'] : null;
    if (!is_array($user) || !is_string($user['id'] ?? null) || $user['id'] === '') return null;
    $name = $user['global_name'] ?? null;
    if (!is_string($name) || $name === '') $name = (string)($user['username'] ?? '');
    return ['id' => $user['id'], 'name' => $name];
}

function discord_join_guild(array $cfg, string $user_id, string $access, callable|string $http = 'discord_request'): ?string {
    $json = ['access_token' => $access];
    if ($cfg['hub_role_id'] !== '') $json['roles'] = [$cfg['hub_role_id']];
    $reply = discord_bot_call($cfg, 'PUT', '/guilds/' . rawurlencode($cfg['guild_id']) . '/members/' . rawurlencode($user_id), $json, $http);
    return $reply['status'] === 201 || $reply['status'] === 204 ? null : discord_error_text($reply);
}

// 404 heißt: nicht auf dem Server, dann gibt es nichts zu setzen.
function discord_set_hub_role(array $cfg, string $user_id, bool $on, callable|string $http = 'discord_request'): ?string {
    if ($cfg['hub_role_id'] === '') return null;
    $reply = discord_bot_call($cfg, $on ? 'PUT' : 'DELETE',
        '/guilds/' . rawurlencode($cfg['guild_id']) . '/members/' . rawurlencode($user_id) . '/roles/' . rawurlencode($cfg['hub_role_id']), null, $http);
    return $reply['status'] === 204 || $reply['status'] === 404 ? null : discord_error_text($reply);
}

function discord_member_roles(array $cfg, string $user_id, callable|string $http = 'discord_request'): ?array {
    $reply = discord_bot_call($cfg, 'GET', '/guilds/' . rawurlencode($cfg['guild_id']) . '/members/' . rawurlencode($user_id), null, $http);
    if ($reply['status'] === 404) return [];
    if ($reply['status'] !== 200 || !is_array($reply['body'])) return null;
    return array_values(array_map('strval', (array)($reply['body']['roles'] ?? [])));
}
