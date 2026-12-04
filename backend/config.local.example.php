<?php
// Nach config.local.php kopieren. Diese Datei wird nicht mit veröffentlicht.
define('DB_HOST', 'localhost');
define('DB_NAME', 'game_ops_dashboard');
define('DB_USER', 'aublst_user');
define('DB_PASS', 'hier-das-datenbankpasswort-eintragen');

define('CORS_ALLOW_ORIGIN', 'https://aublst.hypax.wtf');
define('REQUIRE_SESSION_PIN', true);
define('ENABLE_REALTIME_STREAM', true);
define('ENABLE_ANONYMOUS_METRICS', true);
// Zentrale unter /admin/; leer lassen, um sie abzuschalten.
define('OPERATOR_KEY', '');
// Mod-Download: Speicher außerhalb des Document Root, den dl.aublst.de ausliefert,
// und ein langer Zufallswert für die Links (z. B. openssl rand -hex 32). Leer: aus.
define('MOD_STORE_DIR', '');
define('DL_BASE_URL', 'https://dl.aublst.de');
define('DL_SIGNING_KEY', '');
// Discord-Webhook, der neue Versionen im Kanal Stabil mit Changelog meldet. Leer: aus.
define('DISCORD_RELEASE_WEBHOOK', '');
// Zeitzone für alle Zeitstempel (PHP und Datenbankverbindung).
define('APP_TIMEZONE', 'Europe/Berlin');
