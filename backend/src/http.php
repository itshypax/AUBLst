<?php
declare(strict_types=1);

function cors_origin_allowed(string $origin, string $configured, string $requestHost): bool {
    if ($origin === '') return true;
    if ($configured === '*') return true;
    if ($configured !== '') {
        $allowed = array_filter(array_map(
            static fn(string $item): string => rtrim(trim($item), '/'),
            explode(',', $configured)
        ));
        return in_array(rtrim($origin, '/'), $allowed, true);
    }

    $originHost = parse_url($origin, PHP_URL_HOST);
    $host = preg_replace('/:\d+$/', '', $requestHost);
    return is_string($originHost) && $originHost !== '' && strcasecmp($originHost, (string)$host) === 0;
}

function current_cors_request_allowed(): bool {
    return cors_origin_allowed(
        (string)($_SERVER['HTTP_ORIGIN'] ?? ''),
        (string)CORS_ALLOW_ORIGIN,
        (string)($_SERVER['HTTP_HOST'] ?? '')
    );
}

function send_cors_headers(): void {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && current_cors_request_allowed()) {
        header('Access-Control-Allow-Origin: ' . (CORS_ALLOW_ORIGIN === '*' ? '*' : $origin));
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
}

// Die Adapter-API v2 meldet Fehler als Objekt mit Code und Wiederholhinweis.
// adapter.php schaltet das für /v2/… ein, alle anderen Wege bleiben bei {"error": "Text"}.
function adapter_v2_errors(?bool $on = null): bool {
    static $enabled = false;
    if ($on !== null) $enabled = $on;
    return $enabled;
}

// retry sagt dem Hub, ob dieselben Daten später durchgehen. Nur dann hebt er sie auf,
// sonst verwirft er sie nach einigen Versuchen.
function adapter_error(int $code, string $message): array {
    $codes = [
        400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found',
        405 => 'method_not_allowed', 409 => 'conflict', 413 => 'too_large', 422 => 'invalid_payload',
        429 => 'rate_limited', 503 => 'unavailable',
    ];
    return [
        'code' => $codes[$code] ?? ($code >= 500 ? 'server_error' : 'error'),
        'message' => $message,
        'retry' => in_array($code, [429, 503], true),
    ];
}

function respond_json(int $code, $data): void {
    if ($code >= 400 && adapter_v2_errors() && is_array($data) && is_string($data['error'] ?? null)) {
        $data['error'] = adapter_error($code, $data['error']);
    }
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    send_cors_headers();
    echo json_encode($data);
    exit;
}

// Die Adapter-API ab v1 bringt den Sitzungscode im Header mit. adapter.php legt ihn
// hier ab, und get_json_input() reicht ihn an die Actions weiter, als stünde er im Body.
function request_session_token(?string $token = null): ?string {
    static $stored = null;
    if ($token !== null) $stored = $token;
    return $stored;
}

function get_json_input(): array {
    static $cached = null;
    if ($cached !== null) return $cached;
    $raw = file_get_contents('php://input');
    $data = [];
    if (trim($raw) !== '') {
        $data = json_decode($raw, true);
        if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
            respond_json(400, ['error' => 'Invalid JSON']);
        }
        if (!is_array($data)) $data = [];
    }
    $token = request_session_token();
    if ($token !== null) $data['session_token'] = $token;
    return $cached = $data;
}

function request_value(string $key, $default = null) {
    if (array_key_exists($key, $_GET)) return $_GET[$key];
    if (array_key_exists($key, $_POST)) return $_POST[$key];
    $data = get_json_input();
    return $data[$key] ?? $default;
}

function n($v) {
    return is_null($v) ? null : 0 + $v;
}
