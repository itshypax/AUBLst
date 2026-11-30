<?php
declare(strict_types=1);

// KAPA: Behandlungskapazitäten je Fachbereich nach dem Vorbild IVENA.
// Ältere Spiele schicken weder areas noch patient, dann bleibt alles wie bisher.

const KAPA_AREA_NAMES = [
    'int' => 'Internistisch',
    'trauma' => 'Trauma',
    'icu' => 'Schockraum/Intensiv',
    'cath' => 'Herzkatheter',
    'burn' => 'Verbrennung',
    'iso' => 'Isolierbett',
];

function kapa_known_area($area): ?string {
    return is_string($area) && isset(KAPA_AREA_NAMES[$area]) ? $area : null;
}

function kapa_count($value): ?int {
    return is_int($value) && $value >= 0 ? $value : null;
}

// Nur die mitgeschickten und gültigen Felder; ein fehlendes Feld lässt den
// gespeicherten Wert stehen.
function kapa_hospital_fields(array $h): array {
    $fields = [];
    if (isset($h['areas']) && is_array($h['areas'])) {
        $areas = [];
        foreach ($h['areas'] as $key => $value) {
            if (kapa_known_area($key) === null || !is_array($value)) continue;
            $total = kapa_count($value['total'] ?? null);
            $free = kapa_count($value['free'] ?? null);
            if ($total === null || $free === null) continue;
            $areas[$key] = ['total' => $total, 'free' => min($free, $total)];
        }
        $fields['areas'] = json_encode((object)$areas);
    }
    if (isset($h['fallback']) && is_bool($h['fallback'])) {
        $fields['fallback'] = $h['fallback'] ? 1 : 0;
    }
    return $fields;
}

function kapa_store_hospital(PDO $pdo, $session_id, array $h): void {
    $fields = kapa_hospital_fields($h);
    if (!$fields) return;
    $set = implode(', ', array_map(static fn(string $column): string => "$column = ?", array_keys($fields)));
    $stmt = $pdo->prepare("UPDATE hospitals SET $set WHERE session_id = ? AND game_hospital_id = ?");
    $stmt->execute(array_merge(array_values($fields), [$session_id, $h['game_hospital_id']]));
}

// patient fehlt: gespeicherter Patient bleibt. patient null oder ungültig: kein Patient.
function kapa_vehicle_patient(array $vehicle, $saved): array {
    if (!array_key_exists('patient', $vehicle)) {
        return [
            'patient_code' => $saved['patient_code'] ?? null,
            'patient_area' => $saved['patient_area'] ?? null,
            'patient_doctor' => isset($saved['patient_doctor']) ? (int)$saved['patient_doctor'] : null,
        ];
    }
    $patient = $vehicle['patient'];
    $code = is_array($patient) ? ($patient['code'] ?? null) : null;
    if (!is_string($code) || preg_match('/^\d{3}-[1-3]$/', $code) !== 1) {
        return ['patient_code' => null, 'patient_area' => null, 'patient_doctor' => null];
    }
    return [
        'patient_code' => $code,
        'patient_area' => kapa_known_area($patient['area'] ?? null),
        'patient_doctor' => ($patient['doctor'] ?? false) === true ? 1 : 0,
    ];
}

// Grund, warum der Disponent dieses Fahrzeug nicht in diese Klinik schicken
// darf, oder null. Ohne Patientencode oder ohne KAPA-Daten der Klinik wie bisher.
function kapa_assignment_refusal(array $vehicle, array $hospital): ?string {
    $area = kapa_known_area($vehicle['patient_area'] ?? null);
    if ($area === null || (int)($hospital['fallback'] ?? 0) === 1) return null;
    $areas = is_string($hospital['areas'] ?? null) ? json_decode($hospital['areas'], true) : null;
    if (!is_array($areas) || isset($areas[$area])) return null;
    $name = trim((string)($hospital['name'] ?? '')) ?: 'Diese Klinik';
    return $name . ' hat keinen Fachbereich ' . KAPA_AREA_NAMES[$area] . '.';
}
