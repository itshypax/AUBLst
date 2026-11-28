<?php
declare(strict_types=1);

// Signierte Download-Links für dl.aublst.de. Das Backend stellt sie aus,
// deployment/dl/index.php prüft sie mit derselben Funktion.

function mod_link_signature(string $sha256, int $expires, string $key): string {
    return hash_hmac('sha256', $sha256 . ':' . $expires, $key);
}

function mod_link_url(string $base, string $sha256, int $expires, string $key): string {
    return $base . '/' . $sha256 . '?e=' . $expires . '&s=' . mod_link_signature($sha256, $expires, $key);
}

function mod_link_valid(string $sha256, string $expires, string $signature, string $key, int $now): bool {
    if ($key === '' || !preg_match('/^[0-9a-f]{64}$/', $sha256) || !preg_match('/^\d{1,12}$/', $expires)) return false;
    if ((int)$expires < $now) return false;
    return hash_equals(mod_link_signature($sha256, (int)$expires, $key), $signature);
}

// Dateien liegen unter <Speicher>/<erste zwei Zeichen>/<sha256>, damit kein
// Ordner zehntausende Einträge bekommt.
function mod_store_path(string $store, string $sha256): string {
    return $store . '/' . substr($sha256, 0, 2) . '/' . $sha256;
}
