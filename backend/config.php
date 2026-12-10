<?php
// backend/config.php
// Lokale Zugangsdaten bleiben beim manuellen Deployment unangetastet.
$localConfig = __DIR__ . '/config.local.php';
if (is_file($localConfig)) require_once $localConfig;

if (!function_exists('env_flag')) {
    function env_flag(string $name, bool $default = false): bool {
        $value = getenv($name);
        if ($value === false || trim($value) === '') return $default;
        return filter_var($value, FILTER_VALIDATE_BOOL);
    }
}

if (!defined('DB_HOST')) define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', getenv('DB_NAME') ?: 'game_ops_dashboard');
if (!defined('DB_USER')) define('DB_USER', getenv('DB_USER') ?: 'root');
if (!defined('DB_PASS')) define('DB_PASS', getenv('DB_PASS') ?: '');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// Leer bedeutet: Browserzugriffe nur vom selben Host. Mehrere Origins werden
// kommasepariert angegeben, z. B. https://lst.example.de,https://test.example.de.
if (!defined('CORS_ALLOW_ORIGIN')) define('CORS_ALLOW_ORIGIN', getenv('CORS_ALLOW_ORIGIN') ?: '');
if (!defined('REQUIRE_SESSION_PIN')) define('REQUIRE_SESSION_PIN', env_flag('REQUIRE_SESSION_PIN'));
// Bremst nur gehäufte Fehlversuche bei PIN oder Betreiberschlüssel: 30 in fünf Minuten, dann fünf Minuten Pause.
if (!defined('AUTH_MAX_FAILURES')) define('AUTH_MAX_FAILURES', max(3, (int)(getenv('AUTH_MAX_FAILURES') ?: 30)));
if (!defined('AUTH_WINDOW_SECONDS')) define('AUTH_WINDOW_SECONDS', max(60, (int)(getenv('AUTH_WINDOW_SECONDS') ?: 300)));
if (!defined('AUTH_BLOCK_SECONDS')) define('AUTH_BLOCK_SECONDS', max(60, (int)(getenv('AUTH_BLOCK_SECONDS') ?: 300)));
if (!defined('ENABLE_ANONYMOUS_METRICS')) define('ENABLE_ANONYMOUS_METRICS', env_flag('ENABLE_ANONYMOUS_METRICS', true));
// Schlüssel für die Zentrale unter /admin/. Leer: Zentrale aus.
if (!defined('OPERATOR_KEY')) define('OPERATOR_KEY', trim((string)(getenv('OPERATOR_KEY') ?: '')));
// Mod-Download: Dateispeicher außerhalb des Document Root, den dl.aublst.de
// ausliefert, und der Schlüssel für die signierten Links. Leer: Download aus.
if (!defined('MOD_STORE_DIR')) define('MOD_STORE_DIR', rtrim((string)(getenv('MOD_STORE_DIR') ?: ''), '/\\'));
if (!defined('DL_BASE_URL')) define('DL_BASE_URL', rtrim((string)(getenv('DL_BASE_URL') ?: 'https://dl.aublst.de'), '/'));
if (!defined('DL_SIGNING_KEY')) define('DL_SIGNING_KEY', (string)(getenv('DL_SIGNING_KEY') ?: ''));
// Discord-Webhook des News-Kanals für neue stabile Mod-Versionen. Leer: keine Meldung.
if (!defined('DISCORD_RELEASE_WEBHOOK')) define('DISCORD_RELEASE_WEBHOOK', trim((string)(getenv('DISCORD_RELEASE_WEBHOOK') ?: '')));
// Discord-Anmeldung im Hub. Leer: Anmeldung aus.
if (!defined('DISCORD_CLIENT_ID')) define('DISCORD_CLIENT_ID', trim((string)(getenv('DISCORD_CLIENT_ID') ?: '')));
if (!defined('DISCORD_CLIENT_SECRET')) define('DISCORD_CLIENT_SECRET', trim((string)(getenv('DISCORD_CLIENT_SECRET') ?: '')));
if (!defined('DISCORD_BOT_TOKEN')) define('DISCORD_BOT_TOKEN', trim((string)(getenv('DISCORD_BOT_TOKEN') ?: '')));
if (!defined('DISCORD_GUILD_ID')) define('DISCORD_GUILD_ID', trim((string)(getenv('DISCORD_GUILD_ID') ?: '')));
if (!defined('DISCORD_HUB_ROLE_ID')) define('DISCORD_HUB_ROLE_ID', trim((string)(getenv('DISCORD_HUB_ROLE_ID') ?: '')));
if (!defined('DISCORD_REDIRECT_URI')) define('DISCORD_REDIRECT_URI', trim((string)(getenv('DISCORD_REDIRECT_URI') ?: '')));
// Betreiber der Zentrale: wer diese Rolle hat oder mit seiner Discord-ID in der Liste steht (Komma getrennt).
if (!defined('DISCORD_ADMIN_ROLE_ID')) define('DISCORD_ADMIN_ROLE_ID', trim((string)(getenv('DISCORD_ADMIN_ROLE_ID') ?: '')));
if (!defined('DISCORD_ADMIN_USER_IDS')) define('DISCORD_ADMIN_USER_IDS', trim((string)(getenv('DISCORD_ADMIN_USER_IDS') ?: '')));
if (!defined('ENABLE_REALTIME_STREAM')) define('ENABLE_REALTIME_STREAM', env_flag('ENABLE_REALTIME_STREAM', true));
if (!defined('STATE_CACHE_SECONDS')) define('STATE_CACHE_SECONDS', max(0, (int)(getenv('STATE_CACHE_SECONDS') ?: 5)));
if (!defined('SESSION_TTL_SECONDS')) define('SESSION_TTL_SECONDS', max(900, (int)(getenv('SESSION_TTL_SECONDS') ?: 3600)));

// Zeitzone für PHP und für jede Datenbankverbindung. Ohne diese Einstellung
// laufen Docker-Container in UTC, und die Leitstelle zeigt Zeiten zwei
// Stunden zu früh an.
if (!defined('APP_TIMEZONE')) define('APP_TIMEZONE', getenv('APP_TIMEZONE') ?: 'Europe/Berlin');
if (!@date_default_timezone_set(APP_TIMEZONE)) {
    error_log('APP_TIMEZONE "' . APP_TIMEZONE . '" ist ungültig, verwende Europe/Berlin');
    date_default_timezone_set('Europe/Berlin');
}
