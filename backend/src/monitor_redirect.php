<?php
declare(strict_types=1);

// Ziel für .../monitor/ als reiner Pfad. Apache setzt bei R= und Redirect immer
// Schema und Host davor, hinter Cloudflare und Gateway also http://.
// Null, wenn die Anfrage nicht auf /monitor/ endet (etwa der direkte Aufruf).
function monitor_redirect_target(string $requestUri): ?string {
    [$path, $query] = array_pad(explode('?', $requestUri, 2), 2, null);
    if (!preg_match('~/monitor/+$~', $path)) return null;
    // Führende // oder /\ liest der Browser als fremden Host.
    $path = '/' . ltrim(rtrim($path, '/'), '/\\');
    return $query === null ? $path : $path . '?' . $query;
}
