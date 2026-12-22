<?php
declare(strict_types=1);

// KRAN ist der Kran der Stadtwerke aus Auenburg+, gezielt alarmierbar neben TD
const UNTRACKED_ALARM_UNITS = ['ASF', 'BSW', 'JA', 'FUSTW', 'TD', 'KRAN'];

function valid_vehicle_status($status): bool {
    return is_numeric($status) && (int)$status >= 0 && (int)$status <= 9;
}

// Spurstand der Autobahn-Schilderbrücken (LZA.script der Mod), je eine Ziffer für
// Richtung Westen und Richtung Osten: 0 frei, 1 rechte Spur dicht, 2 linke Spur dicht, 3 beide dicht.
function valid_vehicle_lanes($lanes): bool {
    return is_string($lanes) && preg_match('/^[0-3]{2}$/', $lanes) === 1;
}

// Der Modus, auf dem das Fahrzeug im Spiel steht (geladener AB, Besatzung des ITW).
// Leer heißt ohne, etwa ein WLF ohne Container. Fehlt das Feld, gilt der letzte Stand.
function vehicle_mode($saved, array $vehicle): ?string {
    if (!is_string($vehicle['mode'] ?? null)) return $saved['mode'] ?? null;
    $mode = mb_substr(trim($vehicle['mode']), 0, 255);
    return $mode === '' ? null : $mode;
}

function normalized_vehicle_markers(array $vehicle): array {
    return array_map(
        static fn($value): string => strtoupper(trim((string)$value)),
        [$vehicle['game_vehicle_id'] ?? '', $vehicle['type'] ?? '']
    );
}

function is_untracked_alarm_unit(array $vehicle): bool {
    foreach (normalized_vehicle_markers($vehicle) as $marker) {
        if (in_array($marker, UNTRACKED_ALARM_UNITS, true)) return true;
    }
    return false;
}

function vehicle_available_for_alarm(array $vehicle): bool {
    return is_untracked_alarm_unit($vehicle) || in_array((int)($vehicle['status'] ?? -1), [1, 2], true);
}

// Ein Abbruch in Status C geht sofort als 204 ins Spiel. Dort klappt er nur,
// solange das Fahrzeug an der Wache steht oder mit voller Besatzung fährt; fährt
// es trotzdem in Status 3 los, geht der Abbruch noch einmal raus. Die Marke
// läuft ab, damit ein späterer Alarm aus dem Spiel selbst nicht abgebrochen wird.
const VEHICLE_CANCEL_WINDOW_SECONDS = 180;

// 'resend' bei Status 3, 'release' bei 1 oder 2 (Zuordnung lösen, Marke bleibt
// für den Fall, dass das Spiel nach dem Lösen der Alarmsperre doch noch losfährt),
// 'expired' räumt die Marke ab, 'wait' und 'none' tun nichts.
function vehicle_cancel_followup(?int $age_seconds, int $status): string {
    if ($age_seconds === null) return 'none';
    if ($age_seconds > VEHICLE_CANCEL_WINDOW_SECONDS) return 'expired';
    if ($status === 3) return 'resend';
    if ($status === 1 || $status === 2) return 'release';
    return 'wait';
}

function vehicle_supports_multiple_assignments(array $vehicle): bool {
    return is_untracked_alarm_unit($vehicle);
}

// Wer eine Alarmierung im Spiel bekommt: die Wahl im Alarmdialog, sonst der
// zuständige Spieler des Einsatzes. Ist noch keiner zuständig, wird es der
// erste ausdrücklich gewählte ("adopt").
function assign_player_choice($requested, $event_player): array {
    $requested = (int)$requested > 0 ? (int)$requested : null;
    $event_player = (int)$event_player > 0 ? (int)$event_player : null;
    if ($requested === null) return ['player_id' => $event_player, 'adopt' => false];
    return ['player_id' => $requested, 'adopt' => $event_player === null];
}

function is_hospital_transport_vehicle(array $vehicle): bool {
    $text = strtoupper(implode(' ', array_filter([
        $vehicle['game_vehicle_id'] ?? null,
        $vehicle['name'] ?? null,
        $vehicle['type'] ?? null,
    ])));
    return preg_match('/(^|[^A-Z])(RTW|ITW)([^A-Z]|$)/', $text) === 1;
}

function hospital_reservation_can_be_created(array $vehicle, bool $hasReservation): bool {
    return $hasReservation || in_array((int)($vehicle['status'] ?? -1), [3, 4, 5, 7], true);
}

function hospital_reservation_should_clear($status): bool {
    return in_array((int)$status, [1, 2], true);
}

// Klinikzuweisung des OrgL aus dem Spiel, als Meldung mit Zusatzfeldern.
function orgl_hospital_report(array $message): ?array {
    $vehicle = (string)($message['entity_id'] ?? '');
    $hospital = $message['orgl_hospital'] ?? null;
    $bed = $message['bed_type'] ?? null;
    if ($vehicle === '' || !is_int($hospital) || $hospital < 0 || $hospital > 3) return null;
    if (!in_array($bed, ['ward', 'icu'], true)) return null;
    return ['game_vehicle_id' => $vehicle, 'game_hospital_id' => $hospital, 'bed_type' => $bed];
}

// Wie im Spiel: Ist Normal voll, belegt der Patient ein Intensivbett. Ein
// Intensivpatient bekommt nie ein Normalbett, das Spiel schickt ihn weiter.
function hospital_bed_for(string $requested, int $freeWard, int $freeIcu): ?string {
    if ($requested === 'icu') return $freeIcu > 0 ? 'icu' : null;
    if ($requested !== 'ward') return null;
    if ($freeWard > 0) return 'ward';
    return $freeIcu > 0 ? 'icu' : null;
}

// Der Adapter schickt einen Stapel nach einem Netzfehler noch einmal.
function orgl_reservation_unchanged(?array $current, int $hospitalId, string $bedType): bool {
    return $current !== null
        && ($current['status'] ?? '') === 'reserved'
        && ($current['assigned_by'] ?? '') === 'orgl'
        && (int)($current['hospital_id'] ?? 0) === $hospitalId
        && ($current['bed_type'] ?? '') === $bedType;
}

function vehicle_has_incident_type(array $vehicle, string $type): bool {
    $text = strtoupper(implode(' ', array_filter([
        $vehicle['game_vehicle_id'] ?? null,
        $vehicle['name'] ?? null,
        $vehicle['type'] ?? null,
    ])));
    return preg_match('/(^|[^A-Z])' . preg_quote(strtoupper($type), '/') . '([^A-Z]|$)/', $text) === 1;
}

function is_rescue_incident_vehicle(array $vehicle): bool {
    foreach (['RTW', 'KTW', 'NKTW', 'GRTW', 'ITW', 'NEF', 'NAW', 'RTH', 'ITH', 'CHRISTOPH', 'GWSAN', 'GWRH', 'ORGL'] as $type) {
        if (vehicle_has_incident_type($vehicle, $type)) return true;
    }
    return false;
}

// Der ITW kann ohne Notarzt ausrücken und zählt dann wie ein RTW.
function itw_without_physician(array $vehicle): bool {
    return vehicle_has_incident_type($vehicle, 'ITW')
        && in_array($vehicle['mode'] ?? null, ['Ohne Notarzt', 'Without Doctor'], true);
}

function is_physician_staffed_incident_vehicle(array $vehicle): bool {
    if (itw_without_physician($vehicle)) return false;
    foreach (['NEF', 'NAW', 'ITW', 'RTH', 'ITH', 'CHRISTOPH'] as $type) {
        if (vehicle_has_incident_type($vehicle, $type)) return true;
    }
    return false;
}

function select_medical_incident_leader(array $vehicles): ?int {
    // Der Organisatorische Leiter vor Ort führt den RD immer, auch unter drei RTW.
    foreach ($vehicles as $vehicle) {
        if (vehicle_has_incident_type($vehicle, 'ORGL')
            && in_array((int)($vehicle['status'] ?? -1), [3, 4], true)
            && !empty($vehicle['first_status_4_at'])) return (int)$vehicle['id'];
    }
    $isRtw = static fn(array $vehicle): bool => vehicle_has_incident_type($vehicle, 'RTW') || itw_without_physician($vehicle);
    $rtwCount = count(array_filter($vehicles, $isRtw));
    $physicianCount = count(array_filter($vehicles, 'is_physician_staffed_incident_vehicle'));
    if ($rtwCount < 3 && $physicianCount < 2) return null;

    $eligible = array_values(array_filter($vehicles, static function (array $vehicle): bool {
        return in_array((int)($vehicle['status'] ?? -1), [3, 4], true)
            && !empty($vehicle['first_status_4_at']);
    }));
    usort($eligible, static function (array $left, array $right): int {
        return strcmp((string)$left['first_status_4_at'], (string)$right['first_status_4_at'])
            ?: ((int)$left['id'] <=> (int)$right['id']);
    });

    foreach ($eligible as $vehicle) {
        if (is_physician_staffed_incident_vehicle($vehicle)) return (int)$vehicle['id'];
    }
    foreach ($eligible as $vehicle) {
        if ($isRtw($vehicle)) return (int)$vehicle['id'];
    }
    return null;
}

function normalized_incident_vehicle_id(array $vehicle): string {
    $identifier = trim((string)($vehicle['game_vehicle_id'] ?? ''));
    if ($identifier === '') $identifier = trim((string)($vehicle['name'] ?? ''));
    return trim((string)preg_replace('/[^A-Z0-9]+/', '_', strtoupper($identifier)), '_');
}

function select_fire_incident_leader(array $vehicles): ?int {
    $eligible = array_values(array_filter($vehicles, static function (array $vehicle): bool {
        return in_array((int)($vehicle['status'] ?? -1), [3, 4], true)
            && !empty($vehicle['first_status_4_at']);
    }));
    usort($eligible, static function (array $left, array $right): int {
        return strcmp((string)$left['first_status_4_at'], (string)$right['first_status_4_at'])
            ?: ((int)$left['id'] <=> (int)$right['id']);
    });

    foreach ($eligible as $vehicle) {
        if (normalized_incident_vehicle_id($vehicle) === '1_KDOW_1') return (int)$vehicle['id'];
    }
    foreach ($eligible as $vehicle) {
        if (vehicle_has_incident_type($vehicle, 'ELW')) return (int)$vehicle['id'];
    }
    foreach ($eligible as $vehicle) {
        if (vehicle_has_incident_type($vehicle, 'HLF')) return (int)$vehicle['id'];
    }
    return null;
}

// Der Sync erhöht die Revision spätestens nach dieser Zeit auch ohne
// erkennbare Änderung, damit Leitstellen nach Änderungen, die nur in der
// Datenbank passiert sind, sicher wieder auf Stand kommen.
const SYNC_REVISION_MAX_AGE_SECONDS = 15;

// Welche Art von Änderung ein Fahrzeugupdate enthält. $row ist die Zeile,
// wie sie gespeichert wird (fehlende Felder sind bereits aus $saved ergänzt).
function vehicle_change_kinds($saved, array $row): array {
    if (!$saved) return ['positions' => true, 'data' => true];
    $positions = (float)$saved['x'] !== (float)$row['x'] || (float)$saved['y'] !== (float)$row['y'];
    $data = (int)$saved['status'] !== (int)$row['status'];
    foreach (['name', 'type', 'modes', 'mode', 'lanes'] as $field) {
        if ((string)($saved[$field] ?? '') !== (string)($row[$field] ?? '')) $data = true;
    }
    return ['positions' => $positions, 'data' => $data];
}

// Fingerabdruck über den Sync-Inhalt ohne Fahrzeugpositionen. Bleibt er
// gleich, hat sich außer Positionen nichts geändert und die Zustandsrevision
// muss nicht steigen.
function sync_fingerprint(array $data): string {
    $vehicles = [];
    foreach (($data['vehicles'] ?? []) as $vehicle) {
        if (!is_array($vehicle)) continue;
        $id = trim((string)($vehicle['game_vehicle_id'] ?? ''));
        if ($id === '') continue;
        unset($vehicle['x'], $vehicle['y']);
        ksort($vehicle);
        $vehicles[$id] = $vehicle;
    }
    ksort($vehicles);
    $payload = [
        'players' => $data['players'] ?? null,
        'hospitals' => $data['hospitals'] ?? null,
        'messages' => $data['messages'] ?? null,
        'events' => $data['events'] ?? null,
        'time' => $data['time'] ?? null,
        'map_bounds' => $data['map_bounds'] ?? null,
        'vehicles' => $vehicles,
    ];
    return hash('sha256', (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// Status vor der Alarmierung, damit die Anzeige "2C" zeigen kann: Beim
// Wechsel auf Status 0 wird der bisherige Status gemerkt, solange 0 anliegt
// bleibt er stehen, mit dem nächsten anderen Status ist er weg.
function vehicle_alarm_from_status($saved, int $new_status): ?int {
    if ($new_status !== 0) return null;
    $saved_status = $saved && isset($saved['status']) ? (int)$saved['status'] : null;
    if ($saved_status === 0) {
        $kept = $saved['alarm_from_status'] ?? null;
        return $kept === null ? null : (int)$kept;
    }
    return $saved_status === null || $saved_status === 0 ? null : $saved_status;
}

// Wirkstatus eines Fahrzeugs. Hat der Disponent das Fahrzeug außer Dienst
// gesetzt (Status 6), bleibt dieser Status stehen, bis das Spiel Status 2
// meldet; der echte Spielstatus läuft in game_status mit. Ein vom Spiel
// gemeldeter Status 6 ist kein Override.
function vehicle_effective_status($saved, $incoming_status): array {
    $saved_game = $saved ? (int)($saved['game_status'] ?? $saved['status'] ?? 2) : 2;
    $game = $incoming_status === null ? $saved_game : (int)$incoming_status;
    $override = (bool)($saved ? ($saved['unavailable_override'] ?? 0) : 0) && $game !== 2;
    return [
        'status' => $override ? 6 : $game,
        'game_status' => $game,
        'override' => $override,
    ];
}
