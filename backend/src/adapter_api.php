<?php
declare(strict_types=1);

// Adapter-API v1 unter adapter.php/v1/…: feste Pfade, der Sitzungscode steht im
// Header und damit in keinem Zugriffslog. Jede Route läuft auf dieselbe Action wie
// api.php?action=…, dort bleiben ältere Adapter. Vertrag: backend/adapter-api.yaml.
const ADAPTER_API_VERSION = 1;
const ADAPTER_ROUTES = [
    'POST /v1/sessions' => ['session_create', false],
    'POST /v1/session/sync' => ['sync', true],
    'GET /v1/session/commands' => ['commands_pending', true],
    'POST /v1/session/commands/ack' => ['commands_ack', true],
    'POST /v1/session/log' => ['adapter_log', true],
    // Mod-Download für den Hub, ohne Sitzung.
    'POST /v1/mods/catalog' => ['mod_catalog', false],
    'POST /v1/mods/{mod_id}/versions/{version}/manifest' => ['mod_manifest', false],
    // Anmeldung des Hubs mit Discord, ohne Sitzung.
    'POST /v1/hub/login' => ['hub_login', false],
    'POST /v1/hub/logout' => ['hub_logout', false],
    // Nur mit Betreiberschlüssel im Header X-Operator-Key, für AUBLstHub.exe --publish.
    'POST /v1/uploads' => ['mod_upload_start', false],
    'PUT /v1/uploads/{sha256}/{chunk}' => ['mod_upload_chunk', false],
    'POST /v1/uploads/{sha256}/complete' => ['mod_upload_complete', false],
    'POST /v1/mods/{mod_id}/versions' => ['mod_version_create', false],
    'POST /v1/mods/{mod_id}/versions/{version}/publish' => ['mod_version_publish', false],
];

// Liefert [Action, braucht Sitzungscode, Pfadparameter] oder [HTTP-Status, Fehlertext].
// Ein Platzhalter wie {mod_id} steht für genau einen Pfadabschnitt.
function adapter_route(string $method, string $path): array {
    $path = '/' . trim($path, '/');
    $other_method = false;
    foreach (ADAPTER_ROUTES as $key => [$action, $needsToken]) {
        [$route_method, $pattern] = explode(' ', $key, 2);
        $params = adapter_route_params($pattern, $path);
        if ($params === null) continue;
        if ($route_method === strtoupper($method)) return [$action, $needsToken, $params];
        $other_method = true;
    }
    return $other_method ? [405, 'Methode nicht erlaubt'] : [404, 'Unbekannter Pfad'];
}

function adapter_route_params(string $pattern, string $path): ?array {
    $route_parts = explode('/', $pattern);
    $path_parts = explode('/', $path);
    if (count($route_parts) !== count($path_parts)) return null;
    $params = [];
    foreach ($route_parts as $i => $part) {
        if (preg_match('/^\{(\w+)\}$/', $part, $m)) {
            $value = rawurldecode($path_parts[$i]);
            if ($value === '' || $value === '.' || $value === '..' || preg_match('#[/\\\\\x00-\x1f]#', $value)) return null;
            $params[$m[1]] = $value;
        } elseif ($part !== $path_parts[$i]) {
            return null;
        }
    }
    return $params;
}

function bearer_token(string $header): ?string {
    return preg_match('/^Bearer\s+([0-9a-fA-F]+)$/', trim($header), $m) ? strtolower($m[1]) : null;
}

// Mit mod_php fehlt Authorization je nach Einrichtung in $_SERVER, getallheaders() hat es.
function request_authorization_header(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) return (string)$value;
        }
    }
    return (string)$header;
}
