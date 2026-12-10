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
// Client-ID der Discord-Anwendung.
define('DISCORD_CLIENT_ID', '');
// Client-Secret der Discord-Anwendung.
define('DISCORD_CLIENT_SECRET', '');
// Bot-Token der Anwendung, nötig für Beitritt und Rollen.
define('DISCORD_BOT_TOKEN', '');
// ID des Discord-Servers.
define('DISCORD_GUILD_ID', '');
// Rolle, die Hub-Nutzer bekommen. Leer: keine Hub-Rolle.
define('DISCORD_HUB_ROLE_ID', '');
// Rückleitung der Anmeldung, z. B. https://game.aublst.de/backend/discord.php/callback.
define('DISCORD_REDIRECT_URI', '');
// Wer diese Rolle hat, ist Betreiber und kommt in die Zentrale. Leer: nur die IDs darunter.
define('DISCORD_ADMIN_ROLE_ID', '');
// Discord-IDs, die immer Betreiber sind, mit Komma getrennt, z. B. '123456789012345678'.
define('DISCORD_ADMIN_USER_IDS', '');
// Zeitzone für alle Zeitstempel (PHP und Datenbankverbindung).
define('APP_TIMEZONE', 'Europe/Berlin');
