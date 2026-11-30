<?php
declare(strict_types=1);

// Gleich INITIAL_LOG_CURSOR im Frontend.
const LOG_CURSOR_START = '2000-01-01 00:00:00';

function action_logs(PDO $pdo): void {
    $token = request_value('session_token');
    $since = request_value('since', 0);
    $sinceId = max(0, (int)request_value('since_id', 0));
    // MySQL 8 wertet updated_at > '0' als leer aus, ältere Versionen als "alles".
    // Der Startwert liegt bewusst weit über dem TIMESTAMP-Minimum, weil die
    // Verbindung mit Zeitzonen-Offset läuft und 1970-01-01 00:00:01 in UTC
    // umgerechnet außerhalb des gültigen Bereichs läge.
    $initial = !$since || (string)$since <= LOG_CURSOR_START;
    if ($initial) {
        $since = LOG_CURSOR_START;
    }
    $session = require_session($pdo, $token);
    $sid = $session['id'];

    // Erledigte Einträge erst nach dem ersten Abruf mitschicken: Sonst behalten
    // andere Disponenten den Sprechwunsch, den einer erledigt hat.
    $states = $initial ? "'active', 'disabled'" : "'active', 'disabled', 'inactive'";
    $stmt = $pdo->prepare("SELECT * FROM activity_logs
        WHERE session_id = ?
          AND (updated_at > ? OR (updated_at = ? AND id > ?))
          AND state IN ($states)
        ORDER BY updated_at ASC, id ASC LIMIT 100");
    $stmt->execute([$sid, $since, $since, $sinceId]);
    respond_json(200, [
        'logs' => $stmt->fetchAll(),
        // Fährt beim Funk-Abruf mit, der ohnehin alle zwei Sekunden läuft.
        'adapter' => adapter_status_view($session, new DateTimeImmutable('now', app_time_zone())),
    ]);
}

function action_log_viewed(PDO $pdo): void {
    $data = get_json_input();
    $mid = $data['mid'] ?? 0;
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $stmt = $pdo->prepare('SELECT id, occurrence_id, event_id FROM activity_logs WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $mid]);
    $log = $stmt->fetch();
    if (!$log) respond_json(404, ['error' => 'Log entry not found']);
    if (!empty($log['event_id'])) {
        record_event_journal($pdo, $sid, (int)$log['event_id'], 'dispatcher', 'radio_closed', 'Funkmeldung abgeschlossen');
    }

    $occurrenceId = (int)($log['occurrence_id'] ?? 0);
    if ($occurrenceId > 0) {
        $stmt = $pdo->prepare("UPDATE speech_request_occurrences
            SET state = 'inactive', updated_at = CURRENT_TIMESTAMP(6)
            WHERE session_id = ? AND id = ?");
        $stmt->execute([$sid, $occurrenceId]);
        $stmt = $pdo->prepare('SELECT id FROM activity_logs WHERE session_id = ? AND occurrence_id = ?');
        $stmt->execute([$sid, $occurrenceId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt = $pdo->prepare("UPDATE activity_logs
            SET state = 'inactive', updated_at = CURRENT_TIMESTAMP(6)
            WHERE session_id = ? AND occurrence_id = ?");
        $stmt->execute([$sid, $occurrenceId]);
    } else {
        $ids = [(int)$log['id']];
        $stmt = $pdo->prepare("UPDATE activity_logs
            SET state = 'inactive', updated_at = CURRENT_TIMESTAMP(6)
            WHERE session_id = ? AND id = ?");
        $stmt->execute([$sid, $mid]);
    }

    $stmt = $pdo->prepare('SELECT MAX(updated_at) FROM activity_logs WHERE session_id = ? AND id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute(array_merge([$sid], $ids));
    $updatedAt = $stmt->fetchColumn();
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true, 'ids' => $ids, 'updated_at' => $updatedAt ?: null]);
}

function action_log_acknowledge(PDO $pdo): void {
    $data = get_json_input();
    $mid = (int)($data['mid'] ?? 0);
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $stmt = $pdo->prepare('SELECT id, occurrence_id, event_id, entity_id, message, long_message FROM activity_logs WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $mid]);
    $log = $stmt->fetch();
    if (!$log) respond_json(404, ['error' => 'Log entry not found']);
    if (!empty($log['event_id'])) {
        record_event_journal($pdo, $sid, (int)$log['event_id'], 'dispatcher', 'radio_acknowledged', 'Funkmeldung angenommen');
    }

    $occurrenceId = (int)($log['occurrence_id'] ?? 0);
    if ($occurrenceId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM activity_logs WHERE session_id = ? AND occurrence_id = ?');
        $stmt->execute([$sid, $occurrenceId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        $stmt = $pdo->prepare("UPDATE activity_logs
            SET acknowledged = 1, updated_at = CURRENT_TIMESTAMP(6)
            WHERE session_id = ? AND occurrence_id = ? AND state = 'active' AND acknowledged = 0");
        $stmt->execute([$sid, $occurrenceId]);
    } else {
        $ids = [(int)$log['id']];
        $stmt = $pdo->prepare("UPDATE activity_logs
            SET acknowledged = 1, updated_at = CURRENT_TIMESTAMP(6)
            WHERE session_id = ? AND id = ? AND state = 'active' AND acknowledged = 0");
        $stmt->execute([$sid, $mid]);
    }

    $stmt = $pdo->prepare('SELECT MAX(updated_at) FROM activity_logs WHERE session_id = ? AND id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute(array_merge([$sid], $ids));
    $updatedAt = $stmt->fetchColumn();
    // Quittierter Sprechwunsch: das Fahrzeug bekommt im Spiel die Sprechaufforderung (J).
    $entity = (string)($log['entity_id'] ?? '');
    if ($entity !== '' && message_is_speech_request($log)
        && game_command_enabled($session, 506, new DateTimeImmutable('now', app_time_zone()))) {
        insert_game_command($pdo, (int)$sid, 506, [$entity]);
    }
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true, 'ids' => $ids, 'updated_at' => $updatedAt ?: null]);
}
