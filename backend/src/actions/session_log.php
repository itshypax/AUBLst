<?php
declare(strict_types=1);

// Das Fenster-Log des Adapters, für die Betreiberansicht. Der Adapter kürzt
// Pfade und lässt Spielzeilen, PIN und Namen weg, bevor er sendet.
const SESSION_LOG_LEVELS = ['info', 'good', 'warn', 'bad'];
const SESSION_LOG_MAX_ENTRIES = 50;
const SESSION_LOG_MAX_TEXT = 500;
const SESSION_LOG_MAX_PER_SESSION = 2000;
const SESSION_LOG_LIST_LIMIT = 5000;
// Der Hub schickt höchstens die letzten 2 MB der logfile.txt.
const SESSION_CRASH_MAX_BYTES = 3 * 1024 * 1024;
const SESSION_CRASH_MAX_PER_SESSION = 5;

function action_adapter_log(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $entries = $data['entries'] ?? null;
    if (!is_array($entries) || !array_is_list($entries) || count($entries) > SESSION_LOG_MAX_ENTRIES) {
        respond_json(400, ['error' => 'entries muss eine Liste mit höchstens ' . SESSION_LOG_MAX_ENTRIES . ' Einträgen sein']);
    }
    respond_json(200, ['ok' => true, 'stored' => store_adapter_log($pdo, $session, $entries, $data['status'] ?? null)]);
}

// Speichert Fenster-Log und Adapterstatus, gemeinsam für v1 und den Takt der Adapter-API v2.
function store_adapter_log(PDO $pdo, array $session, array $entries, $status): int {
    $rows = normalize_adapter_log_entries($entries, new DateTimeImmutable('now', app_time_zone()));

    // Ab Adapter 1.5 kommt bei jeder Lieferung mit, ob Spiel und Runde laufen.
    $status = normalize_adapter_status($status);
    if ($status !== null) {
        $stmt = $pdo->prepare('UPDATE sessions SET adapter_status = ?, adapter_seen_at = CURRENT_TIMESTAMP WHERE id = ?');
        $stmt->execute([json_encode($status), (int)$session['id']]);
        $stmt = $pdo->prepare('SELECT * FROM sessions WHERE id = ?');
        $stmt->execute([(int)$session['id']]);
        send_game_sync($pdo, $stmt->fetch(), new DateTimeImmutable('now', app_time_zone()));
    }

    if (!$rows) return 0;
    $count = $pdo->prepare('SELECT COUNT(*) FROM session_log WHERE session_id = ?');
    $count->execute([(int)$session['id']]);
    $room = max(0, SESSION_LOG_MAX_PER_SESSION - (int)$count->fetchColumn());
    $rows = array_slice($rows, 0, $room);

    $insert = $pdo->prepare('INSERT INTO session_log (session_id, created_at, level, text) VALUES (?, ?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute([(int)$session['id'], $row['created_at'], $row['level'], $row['text']]);
    }
    return count($rows);
}

// Ungültige Einträge fallen weg statt die ganze Lieferung abzulehnen. Die Uhr
// des Spielrechners kann falsch gehen, Zeiten außerhalb der letzten 24 Stunden
// werden zur Empfangszeit.
function normalize_adapter_log_entries(array $entries, DateTimeImmutable $now): array {
    $rows = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) continue;
        $level = $entry['level'] ?? null;
        $text = $entry['text'] ?? null;
        if (!is_string($level) || !in_array($level, SESSION_LOG_LEVELS, true) || !is_string($text)) continue;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') continue;
        $rows[] = [
            'created_at' => adapter_log_time($entry['time'] ?? null, $now),
            'level' => $level,
            'text' => mb_substr($text, 0, SESSION_LOG_MAX_TEXT),
        ];
    }
    return $rows;
}

function adapter_log_time(mixed $value, DateTimeImmutable $now): string {
    $time = $now;
    if (is_string($value)) {
        try {
            $time = new DateTimeImmutable($value);
        } catch (Throwable) {
        }
    }
    if ($time > $now || $time < $now->modify('-' . SESSION_LOG_KEEP_SECONDS . ' seconds')) $time = $now;
    return $time->setTimezone(app_time_zone())->format('Y-m-d H:i:s');
}

// Das Ende der logfile.txt nach einem Absturz. Pfade, IP-Adressen und Spielernamen
// nimmt der Hub vorher heraus.
function action_crash_log(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $log = crash_log_payload($data['log'] ?? null);
    if ($log === null) {
        respond_json(400, ['error' => 'log muss Text sein, mit gzip gepackt und in Base64, entpackt höchstens ' . SESSION_CRASH_MAX_BYTES . ' Bytes']);
    }
    $created_at = adapter_log_time($data['time'] ?? null, new DateTimeImmutable('now', app_time_zone()));
    if (!store_crash_log($pdo, (int)$session['id'], $created_at, $log)) {
        respond_json(409, ['error' => 'Für diese Sitzung liegen schon ' . SESSION_CRASH_MAX_PER_SESSION . ' Absturz-Logs vor']);
    }
    respond_json(200, ['ok' => true]);
}

// Liefert [gepackte Daten, Länge entpackt] oder null.
function crash_log_payload(mixed $value): ?array {
    if (!is_string($value) || strlen($value) > SESSION_CRASH_MAX_BYTES) return null;
    $packed = base64_decode($value, true);
    if ($packed === false) return null;
    // Die Grenze gilt beim Entpacken, sonst füllt ein kleines Paket den Speicher. gzdecode
    // nimmt sie nicht genau, deshalb danach noch einmal.
    $text = @gzdecode($packed, SESSION_CRASH_MAX_BYTES);
    if (!is_string($text) || $text === '' || strlen($text) > SESSION_CRASH_MAX_BYTES || !mb_check_encoding($text, 'UTF-8')) return null;
    return [$packed, strlen($text)];
}

function store_crash_log(PDO $pdo, int $session_id, string $created_at, array $log): bool {
    $count = $pdo->prepare('SELECT COUNT(*) FROM session_crashes WHERE session_id = ?');
    $count->execute([$session_id]);
    if ((int)$count->fetchColumn() >= SESSION_CRASH_MAX_PER_SESSION) return false;
    $pdo->prepare('INSERT INTO session_crashes (session_id, created_at, size, log) VALUES (?, ?, ?, ?)')
        ->execute([$session_id, $created_at, $log[1], $log[0]]);
    return true;
}

function action_session_crash_get(PDO $pdo): void {
    require_operator_key($pdo);
    $stmt = $pdo->prepare('SELECT log FROM session_crashes WHERE id = ?');
    $stmt->execute([(int)(get_json_input()['id'] ?? 0)]);
    $packed = $stmt->fetchColumn();
    if ($packed === false) respond_json(404, ['error' => 'Das Absturz-Log gibt es nicht mehr.']);
    respond_json(200, ['log' => gzdecode($packed)]);
}

function normalize_adapter_status(mixed $status): ?array {
    if (!is_array($status) || !is_bool($status['game'] ?? null) || !is_bool($status['round'] ?? null)) return null;
    $version = $status['version'] ?? null;
    $normalized = [
        'game' => $status['game'],
        'round' => $status['round'],
        'version' => is_string($version) ? mb_substr($version, 0, 20) : '',
    ];
    // Ab Adapter 1.6: Spielbefehle und die Codes, die die Mod versteht. Die
    // Grenzen halten den Zustand unter den 255 Zeichen der Spalte.
    $gameCommand = $status['game_command'] ?? null;
    if (is_int($gameCommand) && $gameCommand >= 1 && $gameCommand <= 99) {
        $normalized['game_command'] = $gameCommand;
    }
    $codes = $status['game_features']['commands'] ?? null;
    if (is_array($codes)) {
        $codes = array_values(array_unique(array_filter($codes,
            static fn($code): bool => is_int($code) && $code >= 500 && $code <= 999)));
        $normalized['game_features'] = ['commands' => array_slice($codes, 0, 16)];
    }
    return $normalized;
}

// Für die Leitstelle: der letzte gemeldete Zustand und wie alt er ist. Das Alter
// rechnet der Server, damit eine falsch gehende Uhr im Browser nichts verfälscht.
function adapter_status_view(array $session, DateTimeImmutable $now): ?array {
    $status = json_decode((string)($session['adapter_status'] ?? ''), true);
    $seen = $session['adapter_seen_at'] ?? null;
    if (!is_array($status) || !is_string($seen)) return null;
    $status['age'] = max(0, $now->getTimestamp() - (new DateTimeImmutable($seen, app_time_zone()))->getTimestamp());
    return $status;
}

function action_session_log_list(PDO $pdo): void {
    require_operator_key($pdo);
    respond_json(200, session_log_list($pdo, SESSION_LOG_LIST_LIMIT));
}

function session_log_list(PDO $pdo, int $limit): array {
    $entries = [];
    $limited = false;
    // Getrennt begrenzt: Die Logs abgestürzter Sitzungen bleiben länger und würden
    // sonst das heutige Log verdrängen oder selbst hinten herausfallen.
    foreach (['NOT IN', 'IN'] as $set) {
        $rows = $pdo->query("SELECT id, session_id, created_at, level, text FROM session_log
            WHERE session_id $set (SELECT session_id FROM session_crashes) ORDER BY id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
        $limited = $limited || count($rows) === $limit;
        foreach ($rows as $row) {
            $entries[] = [
                'id' => (int)$row['id'],
                'session_id' => (int)$row['session_id'],
                'created_at' => (string)$row['created_at'],
                'level' => (string)$row['level'],
                'text' => (string)$row['text'],
            ];
        }
    }
    $crashes = array_map(static fn(array $row): array => [
        'id' => (int)$row['id'],
        'session_id' => (int)$row['session_id'],
        'created_at' => (string)$row['created_at'],
        'size' => (int)$row['size'],
    ], $pdo->query('SELECT id, session_id, created_at, size FROM session_crashes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));
    return [
        'entries' => $entries,
        'limit' => $limit,
        'limited' => $limited,
        'crashes' => $crashes,
        'crash_keep_days' => intdiv(SESSION_CRASH_KEEP_SECONDS, 86400),
    ];
}
