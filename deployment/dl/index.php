<?php
declare(strict_types=1);

// Einstieg für dl.aublst.de. Apache leitet jede Anfrage /<sha256>?e=..&s=..
// hierher (siehe .htaccess), die Datei prüft nur die Signatur und gibt die
// Auslieferung per X-Sendfile an Apache zurück. Pfad zum Backend anpassen.
const AUBLST_BACKEND = '/var/www/aublst/backend';

require AUBLST_BACKEND . '/config.php';
require AUBLST_BACKEND . '/src/mod_link.php';

$sha256 = (string)($_GET['h'] ?? '');
if (!mod_link_valid($sha256, (string)($_GET['e'] ?? ''), (string)($_GET['s'] ?? ''), DL_SIGNING_KEY, time())) {
    http_response_code(403);
    exit;
}
$path = mod_store_path(MOD_STORE_DIR, $sha256);
if (MOD_STORE_DIR === '' || !is_file($path)) {
    http_response_code(404);
    exit;
}
header('Content-Type: application/octet-stream');
header('Cache-Control: private, max-age=3600');
header('X-Sendfile: ' . $path);
