<?php
declare(strict_types=1);

function action_update_events(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];

    $leaders_dirty = false;
    foreach (($data['updates'] ?? []) as $e) {
        $e['created_by'] = 'game';
        upsert_event($pdo, $sid, $e, $leaders_dirty);
    }
    if ($leaders_dirty) reconcile_event_leaders($pdo, $sid);
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true]);
}

function action_events_create(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $event = upsert_event($pdo, $sid, [
        'name' => $data['name'] ?? 'Event',
        'x' => n($data['x'] ?? 0),
        'y' => n($data['y'] ?? 0),
        'status' => 'active',
        'created_by' => 'frontend',
    ]);

    insert_command($pdo, $sid, 'event_create', [
        'event_id' => (int)$event['id'],
        'name' => em4_safe_text((string)($data['name'] ?? 'Event')),
        'target' => ['x' => (float)$data['x'], 'y' => (float)$data['y']],
    ]);
    record_event_journal($pdo, $sid, (int)$event['id'], 'dispatcher', 'event_created', 'Einsatz in der Leitstelle angelegt');
    touch_session($pdo, $sid);

    respond_json(200, ['ok' => true, 'event' => $event]);
}

function action_events_finish(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $event_id = $data['event_id'] ?? null;
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);

    $stmt = $pdo->prepare('SELECT * FROM events WHERE id = ? AND session_id = ?');
    $stmt->execute([$event_id, $sid]);
    $ev = $stmt->fetch();
    if (!$ev) respond_json(404, ['error' => 'Event not found']);
    if ($ev['created_by'] !== 'frontend') respond_json(403, ['error' => 'Only frontend-created events can be finished here']);

    $stmt = $pdo->prepare("UPDATE events SET status = 'completed', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND session_id = ?");
    $stmt->execute([$event_id, $sid]);

    insert_command($pdo, $sid, 'event_delete', [
        'event_id' => (int)$event_id,
        'event_game_id' => (int)$ev['game_event_id'],
    ]);
    record_event_journal($pdo, $sid, (int)$event_id, 'dispatcher', 'event_finished', 'Einsatz abgeschlossen');
    reconcile_event_leaders($pdo, $sid);
    touch_session($pdo, $sid);

    respond_json(200, ['ok' => true]);
}

function action_events_assign(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $event_id = $data['event_id'] ?? null;
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);
    $stmt = $pdo->prepare('SELECT * FROM events WHERE id = ? AND session_id = ?');
    $stmt->execute([$event_id, $sid]);
    $event = $stmt->fetch();
    if (!$event) respond_json(404, ['error' => 'Event not found']);

    $vehicle_ids = $data['vehicle_ids'] ?? [];
    if (!is_array($vehicle_ids) || count($vehicle_ids) === 0) {
        respond_json(400, ['error' => 'Keine Fahrzeuge ausgewählt.']);
    }
    $vehicle_ids = array_values(array_unique(array_map('intval', $vehicle_ids)));
    $choice = assign_player_choice($data['player_id'] ?? null, $event['assigned_player_id'] ?? null);
    $player_id = $choice['player_id'];
    $adopt_player = $choice['adopt'];
    $game_player_id = null;
    $player = null;
    $modes = $data['modes'] ?? null;
    $keyword = array_key_exists('keyword', $data) ? event_keyword_parse($data) : null;
    if ($keyword !== null && $keyword['error'] !== null) respond_json(400, ['error' => $keyword['error']]);

    $is_frontend_event = $event['created_by'] === 'frontend';
    $has_game_event = $event['game_event_id'] !== null && trim((string)$event['game_event_id']) !== '';
    if ($is_frontend_event && !$has_game_event) {
        respond_json(409, [
            'error' => 'Der Leitstellen-Einsatz wurde vom Spiel noch nicht übernommen. Bitte kurz warten und erneut versuchen.',
        ]);
    }
    if ($player_id) {
        $stmt = $pdo->prepare('SELECT id, player_uid, name FROM players WHERE id = ? AND session_id = ?');
        $stmt->execute([$player_id, $sid]);
        $player = $stmt->fetch();
        if (!$player) {
            respond_json(400, [
                'error' => 'Der ausgewählte Spieler ist nicht mehr verfügbar. Lade die Ansicht neu und wähle ihn erneut.',
            ]);
        }
        $game_player_id = $player['player_uid'];
    }

    $pdo->beginTransaction();
    // Vor den assign-Befehlen, damit der 507 den Adapter vor den 203 erreicht.
    if ($keyword !== null) apply_event_keyword($pdo, $session, $event, $keyword['fields']);
    $placeholders = implode(',', array_fill(0, count($vehicle_ids), '?'));
    $stmt = $pdo->prepare("SELECT id, game_vehicle_id, name, type, status FROM vehicles
        WHERE session_id = ? AND id IN ($placeholders) FOR UPDATE");
    $stmt->execute(array_merge([$sid], $vehicle_ids));
    $vehicles_by_id = [];
    foreach ($stmt->fetchAll() as $vehicle) {
        $vehicles_by_id[(int)$vehicle['id']] = $vehicle;
    }

    $unavailable = [];
    foreach ($vehicle_ids as $vid) {
        $vehicle = $vehicles_by_id[$vid] ?? null;
        if (!$vehicle) {
            $unavailable[] = "Fahrzeug #$vid";
            continue;
        }
        if (!vehicle_available_for_alarm($vehicle)) {
            $unavailable[] = $vehicle['name'] ?? $vehicle['game_vehicle_id'] ?? "Fahrzeug #$vid";
        }
    }
    if ($unavailable) {
        $pdo->rollBack();
        respond_json(409, [
            'error' => implode(', ', $unavailable) . (count($unavailable) === 1
                ? ' ist inzwischen alarmiert oder nicht mehr verfügbar.'
                : ' sind inzwischen alarmiert oder nicht mehr verfügbar.'),
        ]);
    }

    foreach ($vehicle_ids as $vid) {
        $veh = $vehicles_by_id[$vid];
        if (!vehicle_supports_multiple_assignments($veh)) {
            unassign_vehicle($pdo, $sid, $vid);
        }

        $stmt = $pdo->prepare('INSERT INTO assignments (session_id, event_id, vehicle_id, assigned_player_id, status)
            VALUES (?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE assigned_player_id = VALUES(assigned_player_id), status = VALUES(status), updated_at = CURRENT_TIMESTAMP');
        $stmt->execute([$sid, $event_id, $vid, $player_id, 'enroute']);

        $payload = [
            'event_id' => (int)$event_id,
            'event_game_id' => $event['game_event_id'] ?? null,
            'vehicle_id' => (int)$vid,
            'game_vehicle_id' => $veh['game_vehicle_id'],
            'target' => ['x' => (float)$event['x'], 'y' => (float)$event['y']],
            'assign_to_player_id' => $game_player_id !== null ? (string)$game_player_id : null,
        ];
        if (isset($modes[$vid])) {
            $payload['mode'] = $modes[$vid];
        }
        $command_id = insert_command($pdo, $sid, 'assign', $payload);
        insert_alarm_history($pdo, $sid, $command_id, $event, $veh, $player ?: null, isset($modes[$vid]) ? (string)$modes[$vid] : null);

        if ($player_id) {
            $stmt = $pdo->prepare('UPDATE vehicles SET assigned_player_id = ? WHERE id = ? AND session_id = ?');
            $stmt->execute([$player_id, $vid, $sid]);
        }
    }
    if ($adopt_player && $player_id) {
        $stmt = $pdo->prepare('UPDATE events SET assigned_player_id = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ? AND session_id = ? AND assigned_player_id IS NULL');
        $stmt->execute([$player_id, $event_id, $sid]);
    }
    $alarmNames = array_map(
        static fn(int $id): string => (string)($vehicles_by_id[$id]['name'] ?? $vehicles_by_id[$id]['game_vehicle_id'] ?? "Fahrzeug #$id"),
        $vehicle_ids
    );
    record_event_journal(
        $pdo,
        $sid,
        (int)$event_id,
        'dispatcher',
        'vehicles_dispatched',
        'Alarmiert: ' . implode(', ', $alarmNames),
        ['vehicle_ids' => $vehicle_ids]
    );
    reconcile_event_leaders($pdo, $sid);
    touch_session($pdo, $sid);
    $pdo->commit();
    revision_cache_refresh($pdo, $sid);
    command_cache_bump($sid);

    respond_json(200, ['ok' => true]);
}

function action_events_reassign(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    $vehicle_id = (int)($data['vehicle_id'] ?? 0);

    if (!$event_id || !$vehicle_id) {
        respond_json(400, ['error' => 'event_id und vehicle_id werden benötigt.']);
    }

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT id FROM events WHERE id = ? AND session_id = ? AND status = 'active' FOR UPDATE");
    $stmt->execute([$event_id, $sid]);
    if (!$stmt->fetchColumn()) {
        $pdo->rollBack();
        respond_json(404, ['error' => 'Der ausgewählte Einsatz ist nicht mehr aktiv.']);
    }

    $stmt = $pdo->prepare('SELECT id, game_vehicle_id, name, status FROM vehicles WHERE id = ? AND session_id = ? FOR UPDATE');
    $stmt->execute([$vehicle_id, $sid]);
    $vehicle = $stmt->fetch();
    if (!$vehicle) {
        $pdo->rollBack();
        respond_json(404, ['error' => 'Fahrzeug nicht gefunden.']);
    }
    if (!in_array((int)$vehicle['status'], [3, 4], true)) {
        $pdo->rollBack();
        respond_json(409, ['error' => 'Nur Fahrzeuge in Status 3 oder 4 können manuell umdisponiert werden.']);
    }

    $stmt = $pdo->prepare('SELECT event_id, assigned_player_id FROM assignments WHERE session_id = ? AND vehicle_id = ? LIMIT 1 FOR UPDATE');
    $stmt->execute([$sid, $vehicle_id]);
    $previous = $stmt->fetch() ?: null;

    unassign_vehicle($pdo, $sid, $vehicle_id);
    $stmt = $pdo->prepare('INSERT INTO assignments (session_id, event_id, vehicle_id, assigned_player_id, status)
        VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([
        $sid,
        $event_id,
        $vehicle_id,
        $previous['assigned_player_id'] ?? null,
        (int)$vehicle['status'] === 4 ? 'on_scene' : 'enroute',
    ]);
    $vehicleLabel = trim((string)($vehicle['name'] ?? '')) ?: (string)$vehicle['game_vehicle_id'];
    record_event_journal($pdo, $sid, $event_id, 'dispatcher', 'vehicle_reassigned', $vehicleLabel . ' diesem Einsatz zugeordnet');
    if ($previous && (int)$previous['event_id'] !== $event_id) {
        record_event_journal(
            $pdo,
            $sid,
            (int)$previous['event_id'],
            'dispatcher',
            'vehicle_reassigned',
            $vehicleLabel . ' zu Einsatz #' . $event_id . ' umdisponiert'
        );
    }
    reconcile_event_leaders($pdo, $sid);
    touch_session($pdo, $sid);
    $pdo->commit();
    revision_cache_refresh($pdo, $sid);

    respond_json(200, [
        'ok' => true,
        'previous_event_id' => $previous ? (int)$previous['event_id'] : null,
        'event_id' => $event_id,
        'vehicle_id' => $vehicle_id,
    ]);
}

function action_events_get_vehicles(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];

    $event_id = $data['event_id'] ?? null;
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);

    $stmt = $pdo->prepare('SELECT vehicles.id, name, game_vehicle_id, vehicles.status as status, h.mode,
            leaders.role AS leader_role, leaders.source AS leader_source
        FROM assignments
        JOIN vehicles ON vehicles.session_id = assignments.session_id AND vehicles.id = assignments.vehicle_id
        LEFT JOIN alarm_history h ON h.session_id = assignments.session_id
            AND h.event_id = assignments.event_id AND h.vehicle_id = assignments.vehicle_id AND h.mode IS NOT NULL
        LEFT JOIN event_leaders leaders ON leaders.session_id = assignments.session_id
            AND leaders.event_id = assignments.event_id AND leaders.vehicle_id = assignments.vehicle_id
        WHERE assignments.event_id = ? AND assignments.session_id = ?
        ORDER BY vehicles.id, h.id');
    $stmt->execute([$event_id, $sid]);
    $vehicles = [];
    foreach ($stmt->fetchAll() as $row) {
        $vehicleId = (int)$row['id'];
        if (!isset($vehicles[$vehicleId])) {
            $vehicles[$vehicleId] = [
                'id' => $vehicleId,
                'name' => $row['name'],
                'game_vehicle_id' => $row['game_vehicle_id'],
                'status' => (int)$row['status'],
                'alarm_modes' => [],
                'leader_role' => $row['leader_role'],
                'leader_source' => $row['leader_source'],
            ];
        }
        if ($row['mode'] !== null && trim((string)$row['mode']) !== '') {
            $vehicles[$vehicleId]['alarm_modes'][] = (string)$row['mode'];
        }
    }
    respond_json(200, ['ok' => true, 'vehicles' => array_values($vehicles)]);
}

function action_events_set_leader(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    $vehicle_id = isset($data['vehicle_id']) ? (int)$data['vehicle_id'] : null;
    $role = (string)($data['role'] ?? 'fire');

    if (!$event_id) respond_json(400, ['error' => 'event_id wird benötigt.']);
    if (!in_array($role, ['fire', 'medical'], true)) respond_json(400, ['error' => 'Unbekannte Einsatzleiterrolle.']);
    $event = $pdo->prepare("SELECT id FROM events WHERE id = ? AND session_id = ? AND status = 'active'");
    $event->execute([$event_id, $sid]);
    if (!$event->fetchColumn()) respond_json(404, ['error' => 'Der Einsatz ist nicht mehr aktiv.']);

    $pdo->beginTransaction();
    $current = $pdo->prepare('SELECT vehicle_id FROM event_leaders
        WHERE session_id = ? AND event_id = ? AND role = ? FOR UPDATE');
    $current->execute([$sid, $event_id, $role]);
    $previous_vehicle_id = $current->fetchColumn();
    $previous_vehicle_id = $previous_vehicle_id !== false ? (int)$previous_vehicle_id : null;

    if ($vehicle_id !== null && $vehicle_id > 0) {
        $vehicle = $pdo->prepare('SELECT v.id, v.game_vehicle_id, v.name, v.type, v.status
            FROM assignments a
            JOIN vehicles v ON v.session_id = a.session_id AND v.id = a.vehicle_id
            WHERE a.session_id = ? AND a.event_id = ? AND a.vehicle_id = ? FOR UPDATE');
        $vehicle->execute([$sid, $event_id, $vehicle_id]);
        $selected = $vehicle->fetch();
        if (!$selected) {
            $pdo->rollBack();
            respond_json(404, ['error' => 'Das Fahrzeug ist diesem Einsatz nicht mehr zugeordnet.']);
        }
        if (!in_array((int)$selected['status'], [3, 4], true)) {
            $pdo->rollBack();
            respond_json(409, ['error' => 'Ein Einsatzleiter muss Status 3 oder 4 haben.']);
        }
        $is_rescue = is_rescue_incident_vehicle($selected);
        if ($role === 'fire' && $is_rescue) {
            $pdo->rollBack();
            respond_json(409, ['error' => 'Einsatzleiter FW kann nur an ein Feuerwehrfahrzeug vergeben werden.']);
        }
        if ($role === 'medical' && !$is_rescue) {
            $pdo->rollBack();
            respond_json(409, ['error' => 'Einsatzleiter RD kann nur an ein Rettungsdienstfahrzeug vergeben werden.']);
        }
    }

    $clear = $pdo->prepare('DELETE FROM event_leaders
        WHERE session_id = ? AND event_id = ? AND role = ?');
    $clear->execute([$sid, $event_id, $role]);
    if ($vehicle_id !== null && $vehicle_id > 0) {
        $insert = $pdo->prepare("INSERT INTO event_leaders (session_id, event_id, vehicle_id, role, source)
            VALUES (?, ?, ?, ?, 'manual')");
        $insert->execute([$sid, $event_id, $vehicle_id, $role]);
    } else {
        reconcile_event_leaders($pdo, $sid, false);
    }

    $current->execute([$sid, $event_id, $role]);
    $next_vehicle_id = $current->fetchColumn();
    $next_vehicle_id = $next_vehicle_id !== false ? (int)$next_vehicle_id : null;
    record_event_leader_change(
        $pdo,
        $sid,
        $event_id,
        $role,
        $previous_vehicle_id,
        $next_vehicle_id,
        $vehicle_id === null || $vehicle_id <= 0
    );
    $leaderLabel = event_leader_vehicle_label($pdo, $sid, $next_vehicle_id);
    $roleLabel = $role === 'medical' ? 'Einsatzleiter RD' : 'Einsatzleiter FW';
    record_event_journal(
        $pdo,
        $sid,
        $event_id,
        'dispatcher',
        'leader_changed',
        $leaderLabel === null ? $roleLabel . ' auf Automatik gesetzt' : $roleLabel . ': ' . $leaderLabel
    );
    touch_session($pdo, $sid);
    $pdo->commit();
    revision_cache_refresh($pdo, $sid);
    respond_json(200, ['ok' => true]);
}

function action_events_set_keyword(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    if (!$event_id) respond_json(400, ['error' => 'event_id wird benötigt.']);
    $keyword = event_keyword_parse($data);
    if ($keyword['error'] !== null) respond_json(400, ['error' => $keyword['error']]);

    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT * FROM events WHERE id = ? AND session_id = ? AND status = 'active' FOR UPDATE");
    $stmt->execute([$event_id, $sid]);
    $event = $stmt->fetch();
    if (!$event) {
        $pdo->rollBack();
        respond_json(404, ['error' => 'Der Einsatz ist nicht mehr aktiv.']);
    }
    // Die Mod deckt einen Einsatz auf, sobald ein 507 ihn sucht. Vor dem ersten Alarm geht das Stichwort darum erst mit dem Alarm raus.
    $stmt = $pdo->prepare('SELECT 1 FROM assignments WHERE event_id = ? AND session_id = ? LIMIT 1');
    $stmt->execute([$event_id, $sid]);
    apply_event_keyword($pdo, $session, $event, $keyword['fields'], (bool)$stmt->fetchColumn());
    touch_session($pdo, $sid);
    $pdo->commit();
    revision_cache_refresh($pdo, $sid);
    command_cache_bump($sid);
    respond_json(200, ['ok' => true]);
}

// Der zuständige Spieler eines Einsatzes. Neu alarmierte Einheiten gehen an ihn,
// solange die Alarmierung keinen eigenen Spieler nennt.
function action_events_set_player(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    if (!$event_id) respond_json(400, ['error' => 'event_id wird benötigt.']);

    $raw = $data['player_id'] ?? null;
    $player_id = ($raw === null || $raw === '' || (int)$raw <= 0) ? null : (int)$raw;

    $stmt = $pdo->prepare("SELECT id FROM events WHERE id = ? AND session_id = ? AND status = 'active'");
    $stmt->execute([$event_id, $sid]);
    if (!$stmt->fetchColumn()) respond_json(404, ['error' => 'Der Einsatz ist nicht mehr aktiv.']);

    $player = null;
    if ($player_id !== null) {
        $stmt = $pdo->prepare('SELECT id, name, player_uid FROM players WHERE id = ? AND session_id = ?');
        $stmt->execute([$player_id, $sid]);
        $player = $stmt->fetch();
        if (!$player) respond_json(404, ['error' => 'Der Spieler gehört nicht zu dieser Sitzung.']);
    }

    $stmt = $pdo->prepare('UPDATE events SET assigned_player_id = ?, updated_at = CURRENT_TIMESTAMP
        WHERE id = ? AND session_id = ?');
    $stmt->execute([$player_id, $event_id, $sid]);

    record_event_journal(
        $pdo,
        $sid,
        $event_id,
        'dispatcher',
        'player_changed',
        $player === null
            ? 'Kein Spieler mehr zuständig'
            : 'Zuständig: ' . (string)($player['name'] ?: $player['player_uid'])
    );
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true, 'player_id' => $player_id]);
}

function action_events_unassign(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $vehicle_ids = $data['vehicle_ids'] ?? [];
    if (!is_array($vehicle_ids) || count($vehicle_ids) === 0) {
        respond_json(400, ['error' => 'Missing vehicle_ids']);
    }
    $event_id = isset($data['event_id']) ? (int)$data['event_id'] : null;
    if ($event_id !== null && $event_id <= 0) {
        respond_json(400, ['error' => 'Ungültige event_id']);
    }

    $vehLookup = $pdo->prepare('SELECT id, game_vehicle_id, name FROM vehicles WHERE id = ? AND session_id = ?');

    $pdo->beginTransaction();
    $removedByEvent = [];
    foreach ($vehicle_ids as $vid) {
        $vehLookup->execute([$vid, $sid]);
        $veh = $vehLookup->fetch();
        if (!$veh) {
            continue;
        }
        $label = trim((string)($veh['name'] ?? '')) ?: (string)$veh['game_vehicle_id'];
        if ($event_id !== null) {
            $removedByEvent[$event_id][] = $label;
        } else {
            $assigned = $pdo->prepare('SELECT event_id FROM assignments WHERE session_id = ? AND vehicle_id = ?');
            $assigned->execute([$sid, $vid]);
            foreach ($assigned->fetchAll(PDO::FETCH_COLUMN) as $assignedEventId) {
                $removedByEvent[(int)$assignedEventId][] = $label;
            }
        }
        if ($event_id !== null) {
            unassign_vehicle_from_event($pdo, $sid, $vid, $event_id);
        } else {
            unassign_vehicle($pdo, $sid, $vid);
        }
        insert_command($pdo, $sid, 'unassign', [
            'event_id' => -1,
            'vehicle_id' => (int)$vid,
            'game_vehicle_id' => $veh['game_vehicle_id'],
            'assign_to_player_id' => null,
        ]);
    }
    foreach ($removedByEvent as $removedEventId => $labels) {
        record_event_journal(
            $pdo,
            $sid,
            (int)$removedEventId,
            'dispatcher',
            'vehicles_unassigned',
            'Aus Einsatz gelöst: ' . implode(', ', array_values(array_unique($labels)))
        );
    }
    reconcile_event_leaders($pdo, $sid);
    touch_session($pdo, $sid);
    $pdo->commit();
    revision_cache_refresh($pdo, $sid);
    command_cache_bump($sid);

    respond_json(200, ['ok' => true]);
}

function action_events_get_logs(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];

    $event_id = $data['event_id'] ?? null;
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);

    $stmt = $pdo->prepare('SELECT * FROM activity_logs WHERE session_id = ? AND event_id = ?
        ORDER BY updated_at ASC, id ASC LIMIT 100');
    $stmt->execute([$sid, $event_id]);
    respond_json(200, ['logs' => $stmt->fetchAll()]);
}

function action_events_get_note(PDO $pdo): void {
    $data = get_json_input();
    $token = $data['session_token'] ?? null;
    $event_id = $data['event_id'] ?? null;
    $session = require_session($pdo, $token);
    $sid = $session['id'];

    if (!$token || !$event_id) {
        respond_json(400, ['error' => 'session_token, event_id needed']);
    }
    $stmt = $pdo->prepare('SELECT * FROM notes WHERE session_id = ? AND event_id = ?');
    $stmt->execute([$sid, $event_id]);
    respond_json(200, ['notes' => $stmt->fetchAll()]);
}

function action_events_set_note(PDO $pdo): void {
    $data = get_json_input();
    $token = $data['session_token'] ?? null;
    $event_id = $data['event_id'] ?? null;
    $content = $data['content'] ?? null;
    if (!$token || !$event_id || !array_key_exists('content', $data)) {
        respond_json(400, ['error' => 'session_token, event_id, content needed']);
    }
    $session = require_session($pdo, $token, $data['pin'] ?? null, true);
    $sid = $session['id'];

    $note = upsert_note($pdo, $sid, $data);
    record_event_journal($pdo, $sid, (int)$event_id, 'dispatcher', 'note_changed', 'Einsatznotiz geändert');
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true, 'note' => $note]);
}

function action_events_archive(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];
    backfill_alarm_history($pdo, $sid);

    $stmt = $pdo->prepare('SELECT e.*,
        (SELECT COUNT(*) FROM alarm_history h WHERE h.session_id = e.session_id AND h.event_id = e.id) AS dispatch_count,
        (SELECT COUNT(*) FROM activity_logs l WHERE l.session_id = e.session_id AND l.event_id = e.id) AS log_count,
        (EXISTS(SELECT 1 FROM notes n WHERE n.session_id = e.session_id AND n.event_id = e.id AND n.content <> \'\')
          OR EXISTS(SELECT 1 FROM event_feedback f WHERE f.session_id = e.session_id AND f.event_id = e.id)) AS has_note
        FROM events e WHERE e.session_id = ? ORDER BY e.created_at DESC, e.id DESC LIMIT 500');
    $stmt->execute([$sid]);
    respond_json(200, ['events' => $stmt->fetchAll()]);
}

function action_event_record(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);
    backfill_alarm_history($pdo, $sid);

    $stmt = $pdo->prepare('SELECT * FROM events WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $event_id]);
    $event = $stmt->fetch();
    if (!$event) respond_json(404, ['error' => 'Event not found']);

    $stmt = $pdo->prepare('SELECT id, event_id, event_name, vehicle_id, game_vehicle_id, vehicle_name,
        assigned_player_id, player_name, mode, created_at
        FROM alarm_history WHERE session_id = ? AND event_id = ? ORDER BY created_at ASC, id ASC');
    $stmt->execute([$sid, $event_id]);
    $alarms = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, type, entity_id, message, long_message, state, created_at, updated_at
        FROM activity_logs WHERE session_id = ? AND event_id = ? ORDER BY updated_at ASC, id ASC');
    $stmt->execute([$sid, $event_id]);
    $logs = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, content, created_at, updated_at FROM notes WHERE session_id = ? AND event_id = ?');
    $stmt->execute([$sid, $event_id]);
    $note = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare('SELECT id, event_id, content, created_at FROM event_feedback
        WHERE session_id = ? AND event_id = ? ORDER BY created_at ASC, id ASC');
    $stmt->execute([$sid, $event_id]);
    $feedback = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT id, event_id, source, action_type, summary, payload, created_at
        FROM event_journal WHERE session_id = ? AND event_id = ? ORDER BY created_at ASC, id ASC');
    $stmt->execute([$sid, $event_id]);
    $journal = $stmt->fetchAll();

    $stmt = $pdo->prepare('SELECT p.id, p.event_id, p.vehicle_id, p.x, p.y, p.status, p.recorded_at,
            v.game_vehicle_id, v.name AS vehicle_name
        FROM vehicle_position_history p
        JOIN vehicles v ON v.id = p.vehicle_id AND v.session_id = p.session_id
        WHERE p.session_id = ? AND p.event_id = ? ORDER BY p.recorded_at ASC, p.id ASC');
    $stmt->execute([$sid, $event_id]);
    $positions = $stmt->fetchAll();

    respond_json(200, [
        'event' => $event,
        'alarms' => $alarms,
        'logs' => $logs,
        'note' => $note,
        'feedback' => $feedback,
        'journal' => $journal,
        'positions' => $positions,
    ]);
}

function action_events_get_feedback(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);

    $stmt = $pdo->prepare('SELECT id, event_id, content, created_at
        FROM event_feedback
        WHERE session_id = ? AND event_id = ?
        ORDER BY created_at ASC, id ASC');
    $stmt->execute([$sid, $event_id]);
    respond_json(200, ['feedback' => $stmt->fetchAll()]);
}

function action_events_add_feedback(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $event_id = (int)($data['event_id'] ?? 0);
    $content = trim((string)($data['content'] ?? ''));

    if (!$event_id) respond_json(400, ['error' => 'Missing event_id']);
    if ($content === '') respond_json(400, ['error' => 'Die Rueckmeldung ist leer.']);
    if (strlen($content) > 4000) respond_json(400, ['error' => 'Die Rueckmeldung ist zu lang.']);

    $stmt = $pdo->prepare('SELECT id FROM events WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $event_id]);
    if (!$stmt->fetchColumn()) respond_json(404, ['error' => 'Event not found']);

    $stmt = $pdo->prepare('INSERT INTO event_feedback (session_id, event_id, content) VALUES (?, ?, ?)');
    $stmt->execute([$sid, $event_id, $content]);
    $id = (int)$pdo->lastInsertId();
    record_event_journal($pdo, $sid, $event_id, 'dispatcher', 'feedback_added', 'Rückmeldung ergänzt');
    touch_session($pdo, $sid);

    $stmt = $pdo->prepare('SELECT id, event_id, content, created_at FROM event_feedback WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $id]);
    respond_json(200, ['ok' => true, 'feedback' => $stmt->fetch()]);
}
