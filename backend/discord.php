<?php
declare(strict_types=1);

// Einstieg für den Browser der Discord-Anmeldung: /start und /callback.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/http.php';
require_once __DIR__ . '/src/database.php';
require_once __DIR__ . '/src/actions/hub_login.php';

header('Cache-Control: no-store');
$path = (string)($_SERVER['PATH_INFO'] ?? '/');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || !in_array($path, ['/start', '/callback'], true)) {
    http_response_code(404);
    exit;
}

try {
    $pdo = pdo_conn();
    $result = $path === '/start'
        ? hub_login_start($pdo, discord_config(), $_GET, time())
        : hub_login_callback($pdo, discord_config(), $_GET, time());
} catch (Throwable $e) {
    error_log('[aublst] discord.php ' . $path . ': ' . get_class($e));
    $result = ['status' => 500, 'error' => 'Die Anmeldung ist gerade nicht möglich. Bitte später erneut versuchen.'];
}

if (isset($result['redirect'])) {
    header('Location: ' . $result['redirect'], true, 302);
    exit;
}
http_response_code((int)$result['status']);
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><meta charset="utf-8"><title>AUBLst Anmeldung</title><p>' . htmlspecialchars((string)$result['error'], ENT_QUOTES, 'UTF-8') . '</p>';
