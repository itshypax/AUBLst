<?php
declare(strict_types=1);

// Einstieg für den Browser der Discord-Anmeldung: /start (Hub), /admin (Zentrale) und /callback für beide.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/http.php';
require_once __DIR__ . '/src/database.php';
require_once __DIR__ . '/src/actions/hub_login.php';

header('Cache-Control: no-store');
$path = (string)($_SERVER['PATH_INFO'] ?? '/');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !in_array($path, ['/start', '/admin', '/callback'], true)) {
    http_response_code(404);
    exit;
}

$cfg = discord_config();
try {
    $pdo = pdo_conn();
    $result = match ($path) {
        '/start' => hub_login_start($pdo, $cfg, $_GET, time()),
        '/admin' => admin_login_start($pdo, $cfg, time()),
        default => hub_login_callback($pdo, $cfg, $_GET, time(), 'discord_request', $_COOKIE[ADMIN_STATE_COOKIE] ?? null),
    };
} catch (Throwable $e) {
    error_log('[aublst] discord.php ' . $path . ': ' . get_class($e));
    $result = ['status' => 500, 'error' => 'Die Anmeldung ist gerade nicht möglich. Bitte später erneut versuchen.'];
}

if ($path === '/admin' && isset($result['state'])) {
    admin_session_cookie($cfg, $result['state'], time() + HUB_LOGIN_REQUEST_SECONDS, ADMIN_STATE_COOKIE, 'Lax');
}
if (isset($result['admin'])) {
    admin_session_cookie($cfg, '', 1, ADMIN_STATE_COOKIE, 'Lax');
    if (isset($result['session'])) admin_session_cookie($cfg, $result['session'], time() + ADMIN_SESSION_SECONDS);
    $result = ['redirect' => admin_page_url($cfg) . ($result['admin'] !== '' ? '?login=' . $result['admin'] : '') . '#downloads'];
}
if (isset($result['redirect'])) {
    header('Location: ' . $result['redirect'], true, 302);
    exit;
}
http_response_code((int)$result['status']);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><title>AUBLst Anmeldung</title><p>' . htmlspecialchars((string)$result['error'], ENT_QUOTES, 'UTF-8') . '</p>';
