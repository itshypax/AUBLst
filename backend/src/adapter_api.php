<?php
declare(strict_types=1);

// Adapter-API unter adapter.php/v1/… und /v2/…: feste Pfade, der Sitzungscode steht
// im Header und damit in keinem Zugriffslog. Jede Route läuft auf eine Action wie
// api.php?action=…, dort bleiben ältere Adapter. Vertrag: backend/adapter-api.yaml.
// Hubs vor v2 prüfen nur adapter_api >= 1 und bleiben deshalb bei v1.
const ADAPTER_API_VERSION = 2;
const ADAPTER_ROUTES = [
    'POST /v1/sessions' => ['session_create', false],
    'POST /v1/session/sync' => ['sync', true],
    'GET /v1/session/commands' => ['commands_pending', true],
    'POST /v1/session/commands/ack' => ['commands_ack', true],
    'POST /v1/session/log' => ['adapter_log', true],
    'POST /v1/session/crash' => ['crash_log', true],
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
    // v2: ein Takt pro Sekunde statt sync, Befehle, Ack und Log einzeln.
    'POST /v2/sessions' => ['session_create', false],
    'POST /v2/session/tick' => ['session_tick', true],
    'POST /v2/session/crash' => ['crash_log', true],
];

// Nur diese Mods sprechen v2, alle anderen bleiben bei v1.
const ADAPTER_V2_MODS = ['AUBPlus'];
const ADAPTER_TICK_MAX_ACK = 500;

// Prüft den Aufbau eines Takts, bevor etwas gespeichert wird. Liefert [Feld, Grund]
// oder null. Was hier durchfällt, würde sonst als 500 enden und beim Hub wie ein
// Serverausfall aussehen.
function adapter_tick_problem(array $data): ?array {
    if (($data['schema'] ?? null) !== 2) return ['schema', 'schema muss 2 sein'];
    if (!in_array($data['mod_id'] ?? null, ADAPTER_V2_MODS, true)) {
        return ['mod_id', 'Die Adapter-API v2 gilt nur für ' . implode(', ', ADAPTER_V2_MODS)];
    }
    if (!is_bool($data['want_commands'] ?? false)) return ['want_commands', 'want_commands muss true oder false sein'];

    $sync = $data['sync'] ?? [];
    if (!is_array($sync) || ($sync && array_is_list($sync))) return ['sync', 'sync muss ein Objekt sein'];
    foreach (['vehicles', 'hospitals', 'events', 'messages'] as $key) {
        $list = $sync[$key] ?? [];
        if (!is_array($list) || !array_is_list($list)) return ["sync.$key", "sync.$key muss eine Liste sein"];
        foreach ($list as $i => $item) {
            if (!is_array($item)) return ["sync.$key.$i", "sync.$key.$i muss ein Objekt sein"];
        }
    }
    if (!is_array($sync['players'] ?? [])) return ['sync.players', 'sync.players muss ein Objekt sein'];
    if (isset($sync['time'])) {
        $time = $sync['time'];
        if (!is_array($time) || !is_numeric($time['h'] ?? null) || !is_numeric($time['m'] ?? null)) {
            return ['sync.time', 'sync.time braucht die Zahlen h und m'];
        }
    }
    if (isset($sync['map_bounds'])) {
        $bounds = $sync['map_bounds'];
        if (!is_array($bounds)) return ['sync.map_bounds', 'sync.map_bounds muss ein Objekt sein'];
        foreach (['min_x', 'min_y', 'max_x', 'max_y'] as $key) {
            if (isset($bounds[$key]) && !is_numeric($bounds[$key])) return ["sync.map_bounds.$key", "sync.map_bounds.$key muss eine Zahl sein"];
        }
    }

    $ack = $data['ack'] ?? [];
    if (!is_array($ack) || !array_is_list($ack) || count($ack) > ADAPTER_TICK_MAX_ACK) {
        return ['ack', 'ack muss eine Liste mit höchstens ' . ADAPTER_TICK_MAX_ACK . ' Befehls-IDs sein'];
    }
    foreach ($ack as $i => $id) {
        if (!(is_int($id) && $id > 0) && !(is_string($id) && preg_match('/^[1-9][0-9]{0,18}$/', $id))) {
            return ["ack.$i", "ack.$i ist keine Befehls-ID"];
        }
    }
    if (!is_array($data['status'] ?? [])) return ['status', 'status muss ein Objekt sein'];
    $log = $data['log'] ?? [];
    if (!is_array($log) || !array_is_list($log) || count($log) > SESSION_LOG_MAX_ENTRIES) {
        return ['log', 'log muss eine Liste mit höchstens ' . SESSION_LOG_MAX_ENTRIES . ' Einträgen sein'];
    }
    return null;
}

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
