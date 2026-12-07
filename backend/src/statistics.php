<?php
declare(strict_types=1);

// Nutzungsstatistik der Zentrale. Sitzungen verfallen samt Einsätzen und
// Alarmen nach SESSION_TTL_SECONDS, deshalb übernimmt der Aufräumjob sie vorher
// in die stat_*-Tabellen. Keine Spielernamen; Stichworte nur von Einsätzen aus
// dem Spiel, weil im Browser angelegte Einsätze freien Text tragen.

const STATISTICS_KEEP_DAYS = 396;
const STATISTICS_RANGES = [7, 30, 90, 365];
// Ältere Submod-Stände melden sich noch mit der alten Kennung.
const STATISTICS_MOD_ALIASES = ['AUBMP_Hypax_Submod' => 'AUBPlus'];

// Steht auch so in schema.sql.
function statistics_tables(): array {
    return [
        "CREATE TABLE IF NOT EXISTS stat_sessions (
            session_id INT PRIMARY KEY,
            mod_id VARCHAR(255) NULL,
            started_at DATETIME NOT NULL,
            last_activity_at DATETIME NOT NULL,
            players INT NOT NULL DEFAULT 0,
            INDEX idx_stat_sessions_started (started_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS stat_events (
            event_id INT PRIMARY KEY,
            session_id INT NOT NULL,
            name VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            duration_s INT NULL,
            INDEX idx_stat_events_created (created_at),
            INDEX idx_stat_events_session (session_id)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS stat_alarms (
            alarm_id INT PRIMARY KEY,
            session_id INT NOT NULL,
            event_id INT NULL,
            game_vehicle_id VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL,
            INDEX idx_stat_alarms_created (created_at),
            INDEX idx_stat_alarms_event (event_id)
        ) ENGINE=InnoDB",
    ];
}

// Nur portables SQL, der Test läuft gegen SQLite.
function snapshot_statistics(PDO $pdo, DateTimeImmutable $now): void {
    if (defined('ENABLE_ANONYMOUS_METRICS') && !ENABLE_ANONYMOUS_METRICS) return;

    $pdo->exec('INSERT INTO stat_sessions (session_id, mod_id, started_at, last_activity_at, players)
        SELECT s.id, s.mod_id, s.created_at, s.last_activity_at, 0 FROM sessions s
        LEFT JOIN stat_sessions st ON st.session_id = s.id
        WHERE st.session_id IS NULL');
    // Spieler verlassen die Runde wieder, gezählt wird der Höchststand.
    $pdo->exec('UPDATE stat_sessions SET
        mod_id = (SELECT s.mod_id FROM sessions s WHERE s.id = stat_sessions.session_id),
        last_activity_at = (SELECT s.last_activity_at FROM sessions s WHERE s.id = stat_sessions.session_id),
        players = (SELECT CASE WHEN COUNT(*) > stat_sessions.players THEN COUNT(*) ELSE stat_sessions.players END
            FROM players p WHERE p.session_id = stat_sessions.session_id)
        WHERE session_id IN (SELECT id FROM sessions)');

    $pdo->exec("INSERT INTO stat_events (event_id, session_id, name, created_at)
        SELECT e.id, e.session_id, CASE WHEN e.created_by = 'game' THEN e.name END, e.created_at FROM events e
        LEFT JOIN stat_events st ON st.event_id = e.id
        WHERE st.event_id IS NULL");
    $ended = $pdo->query("SELECT st.event_id, st.created_at, e.updated_at FROM stat_events st
        JOIN events e ON e.id = st.event_id
        WHERE st.duration_s IS NULL AND e.status <> 'active'")->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE stat_events SET duration_s = ? WHERE event_id = ?');
    foreach ($ended as $row) {
        $update->execute([max(0, strtotime((string)$row['updated_at']) - strtotime((string)$row['created_at'])), $row['event_id']]);
    }

    $pdo->exec('INSERT INTO stat_alarms (alarm_id, session_id, event_id, game_vehicle_id, created_at)
        SELECT a.id, a.session_id, a.event_id, a.game_vehicle_id, a.created_at FROM alarm_history a
        LEFT JOIN stat_alarms st ON st.alarm_id = a.id
        WHERE st.alarm_id IS NULL');

    $cutoff = $now->setTimezone(app_time_zone())->modify('-' . STATISTICS_KEEP_DAYS . ' days')->format('Y-m-d H:i:s');
    foreach (['stat_alarms' => 'created_at', 'stat_events' => 'created_at', 'stat_sessions' => 'last_activity_at'] as $table => $column) {
        $pdo->prepare("DELETE FROM $table WHERE $column < ?")->execute([$cutoff]);
    }
}

function statistics_mod(?string $mod_id): ?string {
    return $mod_id === null ? null : (STATISTICS_MOD_ALIASES[$mod_id] ?? $mod_id);
}

// Rohzählungen je Mod; Filter nach Mod und alle Summen rechnet die Zentrale,
// damit ein Mod-Wechsel ohne neue Abfrage auskommt. Der Vorzeitraum liefert
// nur Summen für den Vergleich.
function statistics_summary(PDO $pdo, int $days, DateTimeImmutable $now): array {
    $end = $now->setTimezone(app_time_zone())->setTime(0, 0)->modify('+1 day');
    $start = $end->modify("-$days days");
    $previous_start = $start->modify("-$days days");
    $range = [$previous_start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    $split = $start->format('Y-m-d H:i:s');
    $current = [$split, $range[1]];

    $previous = [];
    $bump = static function (?string $mod, string $field, int $value) use (&$previous): void {
        $key = $mod ?? '';
        $previous[$key] ??= ['mod' => $mod, 'sessions' => 0, 'minutes' => 0, 'players' => 0, 'events' => 0, 'alarms' => 0];
        $previous[$key][$field] += $value;
    };

    $stmt = $pdo->prepare('SELECT st.mod_id, st.started_at, st.last_activity_at, st.players,
            (SELECT COUNT(*) FROM stat_events e WHERE e.session_id = st.session_id) AS events
        FROM stat_sessions st WHERE st.started_at >= ? AND st.started_at < ? ORDER BY st.started_at');
    $stmt->execute($range);
    $sessions = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mod = statistics_mod($row['mod_id']);
        $minutes = (int)round(max(0, strtotime((string)$row['last_activity_at']) - strtotime((string)$row['started_at'])) / 60);
        if ((string)$row['started_at'] < $split) {
            $bump($mod, 'sessions', 1);
            $bump($mod, 'minutes', $minutes);
            $bump($mod, 'players', (int)$row['players']);
            continue;
        }
        $sessions[] = ['mod' => $mod, 'started_at' => (string)$row['started_at'], 'minutes' => $minutes, 'players' => (int)$row['players'], 'events' => (int)$row['events']];
    }

    $stmt = $pdo->prepare('SELECT st.mod_id, SUBSTR(e.created_at, 1, 13) AS hour_key, COUNT(*) AS n
        FROM stat_events e JOIN stat_sessions st ON st.session_id = e.session_id
        WHERE e.created_at >= ? AND e.created_at < ? GROUP BY st.mod_id, SUBSTR(e.created_at, 1, 13)');
    $stmt->execute($range);
    $events = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mod = statistics_mod($row['mod_id']);
        $key = (string)$row['hour_key'];
        if ($key < substr($split, 0, 13)) {
            $bump($mod, 'events', (int)$row['n']);
            continue;
        }
        $events[] = ['mod' => $mod, 'day' => substr($key, 0, 10), 'hour' => (int)substr($key, 11, 2), 'count' => (int)$row['n']];
    }

    $stmt = $pdo->prepare('SELECT st.mod_id, SUBSTR(a.created_at, 1, 10) AS day, COUNT(*) AS n
        FROM stat_alarms a JOIN stat_sessions st ON st.session_id = a.session_id
        WHERE a.created_at >= ? AND a.created_at < ? GROUP BY st.mod_id, SUBSTR(a.created_at, 1, 10)');
    $stmt->execute($range);
    $alarms = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $mod = statistics_mod($row['mod_id']);
        if ((string)$row['day'] < substr($split, 0, 10)) {
            $bump($mod, 'alarms', (int)$row['n']);
            continue;
        }
        $alarms[] = ['mod' => $mod, 'day' => (string)$row['day'], 'count' => (int)$row['n']];
    }

    $stmt = $pdo->prepare('SELECT st.mod_id, e.name, COUNT(*) AS n, SUM(e.duration_s) AS duration_sum,
            COUNT(e.duration_s) AS duration_count, SUM(COALESCE(a.n, 0)) AS alarms
        FROM stat_events e JOIN stat_sessions st ON st.session_id = e.session_id
        LEFT JOIN (SELECT event_id, COUNT(*) AS n FROM stat_alarms WHERE created_at >= ? GROUP BY event_id) a
            ON a.event_id = e.event_id
        WHERE e.created_at >= ? AND e.created_at < ? GROUP BY st.mod_id, e.name');
    $stmt->execute([$split, ...$current]);
    $keywords = array_map(static fn(array $row): array => [
        'mod' => statistics_mod($row['mod_id']),
        'name' => $row['name'] !== null ? (string)$row['name'] : null,
        'count' => (int)$row['n'],
        'duration_sum' => (int)$row['duration_sum'],
        'duration_count' => (int)$row['duration_count'],
        'alarms' => (int)$row['alarms'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));

    $stmt = $pdo->prepare('SELECT st.mod_id, a.game_vehicle_id, COUNT(*) AS n
        FROM stat_alarms a JOIN stat_sessions st ON st.session_id = a.session_id
        WHERE a.created_at >= ? AND a.created_at < ? GROUP BY st.mod_id, a.game_vehicle_id');
    $stmt->execute($current);
    $vehicles = array_map(static fn(array $row): array => [
        'mod' => statistics_mod($row['mod_id']),
        'vehicle' => (string)$row['game_vehicle_id'],
        'count' => (int)$row['n'],
    ], $stmt->fetchAll(PDO::FETCH_ASSOC));

    $mods = [];
    foreach ($pdo->query('SELECT mod_id, name FROM mods ORDER BY mod_id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (isset(STATISTICS_MOD_ALIASES[$row['mod_id']])) continue;
        $mods[] = ['id' => (string)$row['mod_id'], 'name' => (string)($row['name'] ?: $row['mod_id'])];
    }
    $since = $pdo->query('SELECT MIN(started_at) FROM stat_sessions')->fetchColumn();

    return [
        'enabled' => !defined('ENABLE_ANONYMOUS_METRICS') || ENABLE_ANONYMOUS_METRICS,
        'days' => $days,
        'start' => $start->format('Y-m-d'),
        'end' => $end->modify('-1 day')->format('Y-m-d'),
        'since' => $since !== false && $since !== null ? (string)$since : null,
        'mods' => $mods,
        'sessions' => $sessions,
        'events' => $events,
        'alarms' => $alarms,
        'keywords' => $keywords,
        'vehicles' => $vehicles,
        'previous' => array_values($previous),
    ];
}
