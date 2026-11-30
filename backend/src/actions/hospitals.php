<?php
declare(strict_types=1);

function action_update_hospitals(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null);
    $sid = $session['id'];

    foreach (($data['updates'] ?? []) as $h) {
        upsert_hospital($pdo, $sid, $h);
    }
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true]);
}

function action_hospital_reservation_set(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $vehicle_id = (int)($data['vehicle_id'] ?? 0);
    $hospital_id = (int)($data['hospital_id'] ?? 0);
    $bed_type = (string)($data['bed_type'] ?? '');
    if (!$vehicle_id || !$hospital_id || !in_array($bed_type, ['ward', 'icu'], true)) {
        respond_json(400, ['error' => 'Fahrzeug, Klinik und Bettenart werden benötigt.']);
    }

    $stmt = $pdo->prepare('SELECT * FROM vehicles WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $vehicle_id]);
    $vehicle = $stmt->fetch();
    if (!$vehicle) {
        respond_json(404, ['error' => 'Fahrzeug nicht gefunden.']);
    }
    if (!is_hospital_transport_vehicle($vehicle)) {
        respond_json(400, ['error' => 'Eine Klinik kann nur einem RTW oder ITW zugewiesen werden.']);
    }
    $stmt = $pdo->prepare("SELECT id FROM hospital_reservations WHERE session_id = ? AND vehicle_id = ? AND status = 'reserved'");
    $stmt->execute([$sid, $vehicle_id]);
    $has_reservation = (bool)$stmt->fetchColumn();
    if (!hospital_reservation_can_be_created($vehicle, $has_reservation)) {
        respond_json(409, ['error' => 'Eine neue Klinikzuweisung ist für RTW und ITW in Status 4, 5 oder 7 möglich.']);
    }

    $stmt = $pdo->prepare('SELECT * FROM hospitals WHERE session_id = ? AND id = ?');
    $stmt->execute([$sid, $hospital_id]);
    $hospital = $stmt->fetch();
    if (!$hospital) respond_json(404, ['error' => 'Klinik nicht gefunden.']);
    $refusal = kapa_assignment_refusal($vehicle, $hospital);
    if ($refusal !== null) respond_json(409, ['error' => $refusal]);

    $free = hospital_free_beds($pdo, $sid, $hospital, $vehicle_id);
    $booked = hospital_bed_for($bed_type, $free['ward'], $free['icu']);
    if ($booked === null) {
        respond_json(409, ['error' => $bed_type === 'icu'
            ? 'In dieser Klinik ist kein Intensivbett mehr frei.'
            : 'In dieser Klinik ist kein Bett mehr frei.']);
    }
    store_hospital_reservation($pdo, $session, $vehicle, $hospital, $booked, 'dispatch');
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true, 'bed_type' => $booked]);
}

// Gemeldete freie Betten minus Vormerkungen anderer Fahrzeuge, darf negativ werden.
function hospital_free_beds(PDO $pdo, int $sid, array $hospital, int $vehicle_id): array {
    $stmt = $pdo->prepare("SELECT r.bed_type, COUNT(*) FROM hospital_reservations r
        JOIN vehicles v ON v.id = r.vehicle_id AND v.session_id = r.session_id
        WHERE r.session_id = ? AND r.hospital_id = ? AND r.vehicle_id <> ?
          AND (r.status = 'reserved' OR (r.status = 'arrived' AND v.status = 8))
        GROUP BY r.bed_type");
    $stmt->execute([$sid, (int)$hospital['id'], $vehicle_id]);
    $reserved = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'ward' => (int)$hospital['ward_available'] - (int)($reserved['ward'] ?? 0),
        'icu' => (int)$hospital['icu_available'] - (int)($reserved['icu'] ?? 0),
    ];
}

function store_hospital_reservation(PDO $pdo, array $session, array $vehicle, array $hospital, string $bed_type, string $origin): void {
    $sid = (int)$session['id'];
    $vehicle_id = (int)$vehicle['id'];
    $available = (int)$hospital[$bed_type === 'icu' ? 'icu_available' : 'ward_available'];
    $stmt = $pdo->prepare("INSERT INTO hospital_reservations
        (session_id, vehicle_id, hospital_id, bed_type, status, baseline_available, assigned_by, area)
        VALUES (?, ?, ?, ?, 'reserved', ?, ?, ?)
        ON DUPLICATE KEY UPDATE hospital_id = VALUES(hospital_id), bed_type = VALUES(bed_type),
            status = 'reserved', baseline_available = VALUES(baseline_available), arrived_at = NULL,
            assigned_by = VALUES(assigned_by), area = VALUES(area), updated_at = CURRENT_TIMESTAMP");
    $stmt->execute([$sid, $vehicle_id, (int)$hospital['id'], $bed_type, $available, $origin,
        kapa_known_area($vehicle['patient_area'] ?? null)]);
    send_hospital_assignment($pdo, $session, (string)$vehicle['game_vehicle_id'], (string)$hospital['game_hospital_id'], $bed_type);
    $vehicleLabel = trim((string)($vehicle['name'] ?? '')) ?: (string)$vehicle['game_vehicle_id'];
    $hospitalLabel = trim((string)($hospital['name'] ?? '')) ?: 'Klinik #' . (int)$hospital['id'];
    $summary = $vehicleLabel . ' für ' . $hospitalLabel . ' vorgemerkt (' . ($bed_type === 'icu' ? 'Intensiv' : 'Normal') . ')';
    if ($origin === 'orgl') {
        record_vehicle_event_journal($pdo, $sid, $vehicle_id, 'hospital_assigned', 'OrgL: ' . $summary, 'game');
    } else {
        record_vehicle_event_journal($pdo, $sid, $vehicle_id, 'hospital_assigned', $summary);
    }
}

// Zuweisung des OrgL aus dem Spiel. Liefert den Grund einer Ablehnung oder null.
// Abgelehnt geht die geltende Zuweisung zurück ins Spiel, damit dort nie eine
// Klinik steht, die die Leitstelle nicht kennt.
function apply_orgl_hospital_report(PDO $pdo, array $session, array $report): ?string {
    $sid = (int)$session['id'];
    $vehicle = get_vehicle_by_game_id($pdo, $sid, $report['game_vehicle_id']);
    if (!$vehicle) {
        send_hospital_assignment($pdo, $session, $report['game_vehicle_id'], '-1');
        return 'Fahrzeug unbekannt';
    }

    $stmt = $pdo->prepare("SELECT r.*, h.game_hospital_id FROM hospital_reservations r
        JOIN hospitals h ON h.id = r.hospital_id AND h.session_id = r.session_id
        WHERE r.session_id = ? AND r.vehicle_id = ? AND r.status = 'reserved'");
    $stmt->execute([$sid, (int)$vehicle['id']]);
    $current = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare('SELECT * FROM hospitals WHERE session_id = ? AND game_hospital_id = ?');
    $stmt->execute([$sid, $report['game_hospital_id']]);
    $hospital = $stmt->fetch();

    $reason = null;
    $booked = null;
    if (!is_hospital_transport_vehicle($vehicle)) $reason = 'kein RTW oder ITW';
    elseif (!$hospital) $reason = 'Klinik unbekannt';
    elseif (!hospital_reservation_can_be_created($vehicle, $current !== null)) $reason = 'Status ' . (int)$vehicle['status'];
    else {
        $free = hospital_free_beds($pdo, $sid, $hospital, (int)$vehicle['id']);
        $booked = hospital_bed_for($report['bed_type'], $free['ward'], $free['icu']);
        if ($booked === null) $reason = 'Klinik voll';
    }
    if ($reason !== null) {
        send_hospital_assignment($pdo, $session, (string)$vehicle['game_vehicle_id'],
            $current ? (string)$current['game_hospital_id'] : '-1', $current ? (string)$current['bed_type'] : null);
        return $reason;
    }
    if (orgl_reservation_unchanged($current, (int)$hospital['id'], $booked)) return null;
    store_hospital_reservation($pdo, $session, $vehicle, $hospital, $booked, 'orgl');
    return null;
}

function action_hospital_reservation_clear(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $sid = $session['id'];
    $vehicle_id = (int)($data['vehicle_id'] ?? 0);
    if (!$vehicle_id) respond_json(400, ['error' => 'Fahrzeug fehlt.']);
    $vehicle = $pdo->prepare('SELECT game_vehicle_id, name FROM vehicles WHERE session_id = ? AND id = ?');
    $vehicle->execute([$sid, $vehicle_id]);
    $vehicle = $vehicle->fetch();
    $stmt = $pdo->prepare('DELETE FROM hospital_reservations WHERE session_id = ? AND vehicle_id = ?');
    $stmt->execute([$sid, $vehicle_id]);
    if ($vehicle) {
        send_hospital_assignment($pdo, $session, (string)$vehicle['game_vehicle_id'], '-1');
        $vehicleLabel = trim((string)($vehicle['name'] ?? '')) ?: (string)$vehicle['game_vehicle_id'];
        record_vehicle_event_journal($pdo, $sid, $vehicle_id, 'hospital_cleared', 'Klinikvormerkung für ' . $vehicleLabel . ' aufgehoben');
    }
    touch_session($pdo, $sid);
    respond_json(200, ['ok' => true]);
}
