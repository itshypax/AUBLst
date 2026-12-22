<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/database.php';
require_once __DIR__ . '/../src/domain.php';
require_once __DIR__ . '/../src/http.php';
require_once __DIR__ . '/../src/adapter_api.php';
require_once __DIR__ . '/../src/migrations.php';
require_once __DIR__ . '/../src/repository.php';
require_once __DIR__ . '/../src/game_commands.php';
require_once __DIR__ . '/../src/actions/mods.php';
require_once __DIR__ . '/../src/actions/state.php';
require_once __DIR__ . '/../src/actions/layouts.php';
require_once __DIR__ . '/../src/actions/system.php';
require_once __DIR__ . '/../src/actions/session_log.php';
require_once __DIR__ . '/../src/actions/admin.php';
require_once __DIR__ . '/../src/monitor_redirect.php';
require_once __DIR__ . '/../src/discord.php';
require_once __DIR__ . '/../src/actions/hub_login.php';

$tests = [];

function test_case(string $name, callable $test): void {
    global $tests;
    $tests[$name] = $test;
}

function expect_true(bool $value, string $message = 'Erwartung nicht erfüllt'): void {
    if (!$value) throw new RuntimeException($message);
}

function expect_same($expected, $actual, string $message = ''): void {
    if ($expected !== $actual) {
        throw new RuntimeException($message ?: 'Erwartet ' . var_export($expected, true) . ', erhalten ' . var_export($actual, true));
    }
}

test_case('Betreiberansicht fasst Messwerte je Tag zusammen', static function (): void {
    $days = metrics_summary_days([
        ['metric_day' => '2026-09-05', 'metric_name' => 'active_events', 'sample_count' => 4, 'value_sum' => 10, 'value_max' => 5],
        ['metric_day' => '2026-09-05', 'metric_name' => 'events_created', 'sample_count' => 3, 'value_sum' => 3, 'value_max' => 1],
        ['metric_day' => '2026-09-04', 'metric_name' => 'state_load_ms', 'sample_count' => 0, 'value_sum' => 0, 'value_max' => 0],
    ]);
    expect_same(2, count($days));
    expect_same('2026-09-05', $days[0]['day']);
    expect_same(2.5, $days[0]['metrics']['active_events']['average']);
    expect_same(3, $days[0]['metrics']['events_created']['count']);
    expect_same(0.0, $days[1]['metrics']['state_load_ms']['average'], 'Ohne Stichproben bleibt der Mittelwert 0');
});

test_case('Mod-Übersicht nennt die Datei vor der Datenbank', static function (): void {
    $row = [
        'mod_id' => 'AUBMP',
        'name' => 'Auenburg',
        'mime_type' => 'image/png',
        'meters_per_world_unit' => 0.1,
        'updated_at' => '2026-11-14 10:00:00',
        'image_bytes' => 2048,
        'routing_graph' => json_encode(['nodes' => [['id' => 'a']], 'edges' => []]),
        'sessions' => 3,
    ];

    $only_database = admin_mod_row($row, null, null);
    expect_same('database', $only_database['map_source']);
    expect_same('image/png', $only_database['map_mime_type']);
    expect_same('database', $only_database['routing_source']);
    expect_same(1, $only_database['routing_nodes']);

    $routing_file = tempnam(sys_get_temp_dir(), 'routing');
    file_put_contents($routing_file, json_encode(['nodes' => [['id' => 'a'], ['id' => 'b']], 'edges' => [['id' => 'e']], 'bma_zones' => []]));
    try {
        $with_files = admin_mod_row($row, ['file' => '/maps/AUBMP_2.webp', 'content_rect' => null], $routing_file);
    } finally {
        unlink($routing_file);
    }
    expect_same('file', $with_files['map_source']);
    expect_same('AUBMP_2.webp', $with_files['map_file']);
    expect_same('file', $with_files['routing_source']);
    expect_same(2, $with_files['routing_nodes'], 'Die Datei sticht den Graphen aus der Datenbank');
    expect_same(1, $with_files['routing_edges']);

    $empty = admin_mod_row(['mod_id' => 'leer', 'name' => null, 'image_bytes' => 0, 'routing_graph' => null], null, null);
    expect_same('none', $empty['map_source']);
    expect_same('none', $empty['routing_source']);
    expect_same(null, $empty['map_mime_type']);
});

test_case('Sitzungs-Log wird nach 24 Stunden gelöscht', static function (): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE session_log (id INTEGER PRIMARY KEY, session_id INT, created_at TEXT, level TEXT, text TEXT)');
    $pdo->exec('CREATE TABLE session_crashes (id INTEGER PRIMARY KEY, session_id INT, created_at TEXT, size INT, log BLOB)');
    $now = new DateTimeImmutable('2026-11-14 12:00:00', app_time_zone());
    $insert = $pdo->prepare("INSERT INTO session_log (session_id, created_at, level, text) VALUES (1, ?, 'info', ?)");
    foreach (['-25 hours' => 'alt', '-24 hours -1 second' => 'knapp alt', '-23 hours' => 'frisch', '-1 minute' => 'neu'] as $age => $text) {
        $insert->execute([$now->modify($age)->format('Y-m-d H:i:s'), $text]);
    }
    expect_same(2, delete_expired_session_log($pdo, $now));
    expect_same(['frisch', 'neu'], $pdo->query('SELECT text FROM session_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
});

test_case('Absturz-Log hält das Log seiner Sitzung 14 Tage', static function (): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE session_log (id INTEGER PRIMARY KEY, session_id INT, created_at TEXT, level TEXT, text TEXT)');
    $pdo->exec('CREATE TABLE session_crashes (id INTEGER PRIMARY KEY, session_id INT, created_at TEXT, size INT, log BLOB)');
    $now = new DateTimeImmutable('2026-12-22 12:00:00', app_time_zone());
    $at = static fn(string $age): string => $now->modify($age)->format('Y-m-d H:i:s');
    $insert = $pdo->prepare("INSERT INTO session_log (session_id, created_at, level, text) VALUES (?, ?, 'info', ?)");
    $insert->execute([1, $at('-3 days'), 'ohne Absturz']);
    $insert->execute([2, $at('-3 days'), 'mit Absturz']);
    $insert->execute([3, $at('-15 days'), 'Absturz abgelaufen']);
    $insert->execute([4, $at('-1 hour'), 'heute']);
    $log = crash_log_payload(base64_encode((string)gzencode("Zeile ä\n")));
    expect_true(store_crash_log($pdo, 2, $at('-3 days'), $log));
    expect_true(store_crash_log($pdo, 3, $at('-15 days'), $log));

    expect_same(2, delete_expired_session_log($pdo, $now));
    $list = session_log_list($pdo, 5000);
    expect_same(['heute', 'mit Absturz'], array_column($list['entries'], 'text'));
    expect_same([['id' => 1, 'session_id' => 2, 'created_at' => $at('-3 days'), 'size' => 9]], $list['crashes']);
    expect_same([false, 14], [$list['limited'], $list['crash_keep_days']]);
    expect_same("Zeile ä\n", gzdecode($pdo->query('SELECT log FROM session_crashes')->fetchColumn()));

    $insert->execute([4, $at('-1 minute'), 'neuer']);
    $short = session_log_list($pdo, 1);
    expect_same(['neuer', 'mit Absturz'], array_column($short['entries'], 'text'), 'Beide Gruppen haben ihre eigene Grenze');
    expect_true($short['limited']);
});

test_case('Absturz-Log nimmt nur gepackten Text und begrenzt Größe und Anzahl', static function (): void {
    $pack = static fn(string $text): string => base64_encode((string)gzencode($text));
    foreach ([null, ['x'], '', 'kein Base64!', base64_encode('nicht gepackt'), $pack(''), $pack("\xff\xfe"),
        $pack(str_repeat('a', SESSION_CRASH_MAX_BYTES + 1))] as $bad) {
        expect_same(null, crash_log_payload($bad));
    }
    expect_same(SESSION_CRASH_MAX_BYTES, crash_log_payload($pack(str_repeat('a', SESSION_CRASH_MAX_BYTES)))[1]);

    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE session_crashes (id INTEGER PRIMARY KEY, session_id INT, created_at TEXT, size INT, log BLOB)');
    for ($i = 0; $i < SESSION_CRASH_MAX_PER_SESSION; $i++) expect_true(store_crash_log($pdo, 1, '2026-12-22 12:00:00', ['x', 1]));
    expect_true(!store_crash_log($pdo, 1, '2026-12-22 12:00:00', ['x', 1]));
    expect_true(store_crash_log($pdo, 2, '2026-12-22 12:00:00', ['x', 1]), 'Die Grenze gilt je Sitzung');
});

test_case('Adapter-Log nimmt nur gültige Einträge und begrenzt Text und Zeit', static function (): void {
    $now = new DateTimeImmutable('2026-11-14 12:00:00', app_time_zone());
    $rows = normalize_adapter_log_entries([
        ['time' => '2026-11-14T11:59:30+01:00', 'level' => 'bad', 'text' => "Server  antwortet\nnicht"],
        ['time' => '2026-11-14T13:00:00+01:00', 'level' => 'info', 'text' => 'Zukunft'],
        ['time' => 'Quatsch', 'level' => 'warn', 'text' => str_repeat('ä', 600)],
        ['level' => 'debug', 'text' => 'falsches Level'],
        ['level' => 'info', 'text' => '   '],
        ['level' => 'info', 'text' => ['kein Text']],
        'kein Eintrag',
    ], $now);
    expect_same(3, count($rows));
    expect_same(['created_at' => '2026-11-14 11:59:30', 'level' => 'bad', 'text' => 'Server antwortet nicht'], $rows[0]);
    expect_same('2026-11-14 12:00:00', $rows[1]['created_at'], 'Zeiten in der Zukunft werden zur Empfangszeit');
    expect_same('2026-11-14 12:00:00', $rows[2]['created_at']);
    expect_same(SESSION_LOG_MAX_TEXT, mb_strlen($rows[2]['text']));
});

test_case('Adapter-Zustand nimmt nur Wahrheitswerte und meldet sein Alter', static function (): void {
    expect_same(null, normalize_adapter_status(null));
    expect_same(null, normalize_adapter_status(['game' => 1, 'round' => false]));
    expect_same(['game' => true, 'round' => false, 'version' => ''], normalize_adapter_status(['game' => true, 'round' => false]));
    expect_same(20, mb_strlen(normalize_adapter_status(['game' => true, 'round' => true, 'version' => str_repeat('1', 50)])['version']));

    $now = new DateTimeImmutable('2026-11-14 12:00:30', app_time_zone());
    expect_same(null, adapter_status_view(['adapter_status' => null, 'adapter_seen_at' => null], $now), 'Ältere Adapter melden nichts');
    $view = adapter_status_view([
        'adapter_status' => '{"game":true,"round":false,"version":"1.5.0"}',
        'adapter_seen_at' => '2026-11-14 12:00:00',
    ], $now);
    expect_same(['game' => true, 'round' => false, 'version' => '1.5.0', 'age' => 30], $view);
});

test_case('Adapter-Zustand übernimmt Spielbefehle nur in gültiger Form', static function (): void {
    $s = normalize_adapter_status(['game' => true, 'round' => true, 'version' => '1.6.0', 'game_command' => 1,
        'game_features' => ['commands' => [501, 505, 'x', 42, 506]]]);
    expect_same(1, $s['game_command']);
    expect_same([501, 505, 506], $s['game_features']['commands']);
    $old = normalize_adapter_status(['game' => true, 'round' => true, 'version' => '1.5.1']);
    expect_true(!isset($old['game_command']) && !isset($old['game_features']));
    $many = normalize_adapter_status(['game' => true, 'round' => true, 'game_command' => 1,
        'game_features' => ['commands' => range(500, 540)]]);
    expect_same(16, count($many['game_features']['commands']));
    expect_true(strlen(json_encode($many)) <= 255);
});

test_case('Spielbefehle nur mit frischem Adapter und gemeldetem Code', static function (): void {
    $now = new DateTimeImmutable('2026-11-27 12:00:20', app_time_zone());
    $status = ['game' => true, 'round' => true, 'version' => '1.6.0', 'game_command' => 1, 'game_features' => ['commands' => [501, 505]]];
    $session = ['adapter_status' => json_encode($status), 'adapter_seen_at' => '2026-11-27 12:00:10'];
    expect_true(game_command_enabled($session, 505, $now));
    expect_true(!game_command_enabled($session, 506, $now));
    expect_true(!game_command_enabled(['adapter_seen_at' => '2026-11-27 12:00:00'] + $session, 505, $now));
    unset($status['game_command']);
    expect_true(!game_command_enabled(['adapter_status' => json_encode($status)] + $session, 505, $now));
    expect_true(!game_command_enabled(['adapter_status' => null, 'adapter_seen_at' => null], 505, $now));
});

test_case('Spielbefehlfelder bleiben eine Zeile', static function (): void {
    expect_true(game_command_fields_valid(['1_RTW_A', 2, -1]));
    expect_true(!game_command_fields_valid(['1|RTW']));
    expect_true(!game_command_fields_valid(["a\nb"]));
    expect_true(!game_command_fields_valid([str_repeat('a', 65)]));
    expect_true(!game_command_fields_valid([['nested']]));
});

test_case('Abgleich schickt Freischaltung und nur offene Vormerkungen', static function (): void {
    $payloads = game_sync_payloads([501, 505, 506, 507], [
        ['game_vehicle_id' => '1_RTW_A', 'game_hospital_id' => 2, 'status' => 'reserved', 'bed_type' => 'icu'],
        ['game_vehicle_id' => '2_RTW_A', 'game_hospital_id' => 0, 'status' => 'arrived', 'bed_type' => 'ward'],
    ]);
    expect_same([['code' => 501, 'fields' => [505, 506, 507]], ['code' => 505, 'fields' => ['1_RTW_A', 2, 'icu']]], $payloads);
    expect_same([['code' => 501, 'fields' => [506]]], game_sync_payloads([501, 506], [
        ['game_vehicle_id' => '1_RTW_A', 'game_hospital_id' => 2, 'status' => 'reserved'],
    ]));
    expect_same([], game_sync_payloads([505], []));
});

test_case('Spielbefehl 507 ist bekannt', static function (): void {
    expect_same([505, 506, 507], GAME_COMMAND_CODES);
});

test_case('Alarmierung prüft das Sondersignal', static function (): void {
    expect_same(1, assign_signal([]), 'Ohne Feld wie bisher');
    foreach ([1, true, '1'] as $value) expect_same(1, assign_signal(['signal' => $value]));
    foreach ([0, false, '0'] as $value) expect_same(0, assign_signal(['signal' => $value]));
    foreach ([null, 2, -1, '', 'ja', '01', 0.0, 1.0, [], ['0']] as $value) {
        expect_same(null, assign_signal(['signal' => $value]), 'Ungültig: ' . var_export($value, true));
    }
});

test_case('Ohne Sondersignal geht 507 direkt vor jede Alarmierung', static function (): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE commands (id INTEGER PRIMARY KEY, session_id INT, type TEXT, payload TEXT)');
    $seen = (new DateTimeImmutable('now', app_time_zone()))->format('Y-m-d H:i:s');
    $status = ['game' => true, 'round' => true, 'version' => '1.7.0', 'game_command' => 1, 'game_features' => ['commands' => [501, 507]]];
    $session = ['id' => 3, 'adapter_status' => json_encode($status), 'adapter_seen_at' => $seen];
    $without_507 = ['adapter_status' => json_encode(['game_features' => ['commands' => [501]]] + $status)] + $session;
    $commands = static function () use ($pdo): array {
        $rows = $pdo->query('SELECT type, payload FROM commands ORDER BY id')->fetchAll();
        $pdo->exec('DELETE FROM commands');
        return array_map(static function (array $row): string {
            $payload = json_decode($row['payload'], true);
            return $row['type'] === 'game_command'
                ? $payload['code'] . '|' . implode('|', $payload['fields'])
                : $row['type'] . ' ' . $payload['game_vehicle_id'];
        }, $rows);
    };

    foreach (['1_HLF_1', '4_RTW_B'] as $vehicle) {
        $id = insert_assign_command($pdo, $session, ['game_vehicle_id' => $vehicle], 0);
        expect_same('assign', $pdo->query("SELECT type FROM commands WHERE id = $id")->fetchColumn(), 'Gibt die ID der Alarmierung zurück');
    }
    expect_same(['507|1_HLF_1', 'assign 1_HLF_1', '507|4_RTW_B', 'assign 4_RTW_B'], $commands());

    insert_assign_command($pdo, $session, ['game_vehicle_id' => '1_HLF_1'], 1);
    insert_assign_command($pdo, $without_507, ['game_vehicle_id' => '1_HLF_1'], 0);
    insert_assign_command($pdo, $session, ['game_vehicle_id' => ''], 0);
    expect_same(['assign 1_HLF_1', 'assign 1_HLF_1', 'assign '], $commands(), 'Mit Sondersignal, ohne Freischaltung oder ohne Spiel-ID kein 507');
});

test_case('Alarmierung akzeptiert nur verfügbare Status', static function (): void {
    expect_true(vehicle_available_for_alarm(['game_vehicle_id' => '1_HLF_1', 'type' => 'HLF', 'status' => 1]));
    expect_true(vehicle_available_for_alarm(['game_vehicle_id' => '1_HLF_1', 'type' => 'HLF', 'status' => 2]));
    expect_true(!vehicle_available_for_alarm(['game_vehicle_id' => '1_HLF_1', 'type' => 'HLF', 'status' => 4]));
});

test_case('Abbruch in Status C fasst bei Status 3 nach', static function (): void {
    expect_same('none', vehicle_cancel_followup(null, 3), 'Ohne Marke kein Nachfassen');
    expect_same('wait', vehicle_cancel_followup(5, 0), 'In C wird gewartet');
    expect_same('release', vehicle_cancel_followup(5, 2), 'Status 2 bestätigt den Abbruch');
    expect_same('release', vehicle_cancel_followup(5, 1), 'Status 1 bestätigt den Abbruch');
    expect_same('resend', vehicle_cancel_followup(40, 3), 'Status 3 bekommt den Abbruch noch einmal');
    expect_same('resend', vehicle_cancel_followup(VEHICLE_CANCEL_WINDOW_SECONDS, 3));
    expect_same('expired', vehicle_cancel_followup(VEHICLE_CANCEL_WINDOW_SECONDS + 1, 3), 'Ein später Alarm aus dem Spiel bleibt');
});

test_case('Nicht getrackte Einheiten bleiben alarmierbar', static function (): void {
    expect_true(vehicle_available_for_alarm(['game_vehicle_id' => 'ASF', 'type' => 'ASF', 'status' => 6]));
    expect_true(vehicle_available_for_alarm(['game_vehicle_id' => 'extern', 'type' => 'FUSTW', 'status' => 0]));
    expect_true(vehicle_available_for_alarm(['game_vehicle_id' => 'Kran', 'type' => '', 'status' => 6]), 'Der Stadtwerke-Kran meldet keinen Status');
});

test_case('Nur nicht getrackte Einheiten dürfen mehreren Einsätzen zugeordnet bleiben', static function (): void {
    expect_true(vehicle_supports_multiple_assignments(['game_vehicle_id' => 'FUSTW', 'type' => 'FUSTW']));
    expect_true(vehicle_supports_multiple_assignments(['game_vehicle_id' => 'extern', 'type' => 'TD']));
    expect_true(!vehicle_supports_multiple_assignments(['game_vehicle_id' => '1_HLF_1', 'type' => 'HLF']));
});

test_case('Fahrzeugstatus wird vor dem Speichern geprüft', static function (): void {
    expect_true(valid_vehicle_status(0));
    expect_true(valid_vehicle_status('9'));
    expect_true(!valid_vehicle_status(-1));
    expect_true(!valid_vehicle_status(10));
    expect_true(!valid_vehicle_status('C'));
});

test_case('Klinikzuweisung gilt nur für RTW und ITW', static function (): void {
    expect_true(is_hospital_transport_vehicle(['game_vehicle_id' => '4_RTW_B', 'name' => '4-RTW-B', 'type' => '24']));
    expect_true(is_hospital_transport_vehicle(['game_vehicle_id' => '2_ITW_R', 'name' => '2-ITW-R', 'type' => 'ITW']));
    expect_true(!is_hospital_transport_vehicle(['game_vehicle_id' => '4_NEF_A', 'name' => '4-NEF-A', 'type' => 'NEF']));
});

test_case('Klinikvormerkung folgt dem Statusablauf', static function (): void {
    foreach ([3, 4, 5, 7] as $status) {
        expect_true(hospital_reservation_can_be_created(['status' => $status], false));
    }
    expect_true(!hospital_reservation_can_be_created(['status' => 2], false));
    expect_true(hospital_reservation_can_be_created(['status' => 8], true));
    expect_true(!hospital_reservation_should_clear(8));
    expect_true(hospital_reservation_should_clear(1));
    expect_true(hospital_reservation_should_clear(2));
});

test_case('OrgL-Meldung braucht Fahrzeug, Klinik 0 bis 3 und Bettenart', static function (): void {
    expect_same(['game_vehicle_id' => '1_RTW_A', 'game_hospital_id' => 2, 'bed_type' => 'icu'],
        orgl_hospital_report(['entity_id' => '1_RTW_A', 'orgl_hospital' => 2, 'bed_type' => 'icu']));
    expect_same(null, orgl_hospital_report(['entity_id' => '1_RTW_A', 'message' => 'Sprechwunsch']));
    expect_same(null, orgl_hospital_report(['entity_id' => '', 'orgl_hospital' => 0, 'bed_type' => 'ward']));
    expect_same(null, orgl_hospital_report(['entity_id' => '1_RTW_A', 'orgl_hospital' => 4, 'bed_type' => 'ward']));
    expect_same(null, orgl_hospital_report(['entity_id' => '1_RTW_A', 'orgl_hospital' => '1', 'bed_type' => 'ward']));
    expect_same(null, orgl_hospital_report(['entity_id' => '1_RTW_A', 'orgl_hospital' => 1, 'bed_type' => 'bett']));
});

test_case('Bettenregel: Normal weicht wie im Spiel auf Intensiv aus, nie umgekehrt', static function (): void {
    expect_same('ward', hospital_bed_for('ward', 1, 0));
    expect_same('icu', hospital_bed_for('ward', 0, 2));
    expect_same('icu', hospital_bed_for('ward', -1, 1));
    expect_same(null, hospital_bed_for('ward', 0, 0));
    expect_same('icu', hospital_bed_for('icu', 0, 1));
    expect_same(null, hospital_bed_for('icu', 3, 0));
    expect_same(null, hospital_bed_for('bett', 3, 3));
});

test_case('Doppelte OrgL-Meldung ändert nichts', static function (): void {
    $row = ['hospital_id' => 5, 'bed_type' => 'ward', 'status' => 'reserved', 'assigned_by' => 'orgl'];
    expect_true(orgl_reservation_unchanged($row, 5, 'ward'));
    expect_true(!orgl_reservation_unchanged(['assigned_by' => 'dispatch'] + $row, 5, 'ward'));
    expect_true(!orgl_reservation_unchanged(['status' => 'arrived'] + $row, 5, 'ward'));
    expect_true(!orgl_reservation_unchanged($row, 6, 'ward'));
    expect_true(!orgl_reservation_unchanged($row, 5, 'icu'));
    expect_true(!orgl_reservation_unchanged(null, 5, 'ward'));
});

test_case('CORS erlaubt standardmäßig nur denselben Host', static function (): void {
    expect_true(cors_origin_allowed('https://aublst.hypax.wtf', '', 'aublst.hypax.wtf'));
    expect_true(!cors_origin_allowed('https://example.org', '', 'aublst.hypax.wtf'));
    expect_true(cors_origin_allowed('https://test.example.org', 'https://aublst.hypax.wtf, https://test.example.org', 'aublst.hypax.wtf'));
});

test_case('Migrationen haben eine feste Reihenfolge', static function (): void {
    $versions = array_keys(migration_definitions());
    $sorted = $versions;
    sort($sorted, SORT_STRING);
    expect_same($sorted, $versions);
    expect_same(count($versions), count(array_unique($versions)));
});

test_case('Monitor-Sitzungsdaten enthalten Kartengrenzen ohne interne Felder', static function (): void {
    $result = state_session_data([
        'token' => 'a1b2',
        'revision' => 0,
        'mod_id' => 'AUBMP',
        'monitor_show_hospital_capacity' => '1',
        'min_x' => '-100.5',
        'min_y' => '-200',
        'max_x' => '300',
        'max_y' => '400.5',
        'pin' => '1234',
    ]);
    expect_same([
        'token' => 'a1b2',
        'revision' => 0,
        'position_revision' => 0,
        'mod_id' => 'AUBMP',
        'routing_version' => routing_version_for_mod('AUBMP'),
        'map_image_version' => map_image_version_for_mod('AUBMP'),
        'monitor_show_hospital_capacity' => true,
        'map_content_rect' => [
            'x' => 104.0,
            'y' => 200.0,
            'width' => 4096.0,
            'height' => 4096.0,
        ],
        'map_styles' => [],
        'map_bounds' => [
            'min_x' => -100.5,
            'min_y' => -200.0,
            'max_x' => 300.0,
            'max_y' => 400.5,
        ],
    ], $result);
});

test_case('AUBMP verwendet das neue Kartenbild mit separater Spielarea', static function (): void {
    $map = local_map_definition('AUBMP');
    expect_true($map !== null);
    expect_same('AUBMP_2.webp', basename((string)$map['file']));
    expect_same(['x' => 104.0, 'y' => 200.0, 'width' => 4096.0, 'height' => 4096.0], $map['content_rect']);
});

test_case('Die Hypax-Submod hat eine eigene Karte und teilt das Straßennetz mit AUBMP', static function (): void {
    $map = local_map_definition('AUBMP_Hypax_Submod');
    expect_same('AUBMP_Hypax_Submod.webp', basename((string)$map['file']));
    expect_same(local_map_definition('AUBMP')['content_rect'], $map['content_rect']);
    expect_same(routing_file_for_mod('AUBMP'), routing_file_for_mod('AUBMP_Hypax_Submod'));
    expect_true(routing_file_for_mod('AUBMP') !== null);
    expect_same(null, map_base_mod('../AUBMP'));
    expect_same(null, local_map_definition('Unbekannt'));
});

test_case('Auenburg+ (AUBPlus) zeigt dieselbe Karte wie die Hypax-Submod, aus der sie hervorging', static function (): void {
    expect_same(local_map_definition('AUBMP_Hypax_Submod'), local_map_definition('AUBPlus'));
    expect_same(routing_file_for_mod('AUBMP'), routing_file_for_mod('AUBPlus'));
});

test_case('Auenburg+ bietet Stadtplan und Einsatzplan hell und dunkel, AUBMP keine Stile', static function (): void {
    expect_same(['stadtplan-light', 'stadtplan-dark', 'einsatzplan-light', 'einsatzplan-dark'], map_styles_for_mod('AUBPlus'));
    expect_same([], map_styles_for_mod('AUBMP'));
    expect_same([], map_styles_for_mod(null));
    foreach (local_map_definition('AUBPlus')['styles'] as $file) {
        expect_same(getimagesize((string)local_map_definition('AUBPlus')['file'])[0], getimagesize($file)[0]);
    }
});

test_case('Kartenstil: nur Name mit -light oder -dark gilt', static function (): void {
    expect_true(valid_map_style('stadtplan-dark'));
    expect_true(!valid_map_style('stadtplan'));
    expect_true(!valid_map_style('../x-dark'));
    expect_true(!valid_map_style(['stadtplan-dark']));
    $styles = map_style_files(['styles' => ['stadtplan-dark' => '../secret.webp', 'evil' => 'AUBMP_2.webp', 'kontrast-dark' => 'fehlt.webp']], __DIR__ . '/../maps/');
    expect_same([], $styles);
});

test_case('Klinikkapazitäten verwenden Rot, Gelb und Grün mit den neuen Grenzen', static function (): void {
    expect_same('full', state_hospital_capacity_level(0));
    expect_same('low', state_hospital_capacity_level(1));
    expect_same('low', state_hospital_capacity_level(2));
    expect_same('ok', state_hospital_capacity_level(3));
});

test_case('Nur echte Fahrzeugstatuswechsel stoßen die Einsatzleiterprüfung an', static function (): void {
    $saved = ['status' => 3];
    expect_true(!vehicle_update_requires_leader_reconcile($saved, ['status' => 3]));
    expect_true(vehicle_update_requires_leader_reconcile($saved, ['status' => 4]));
    expect_true(vehicle_update_requires_leader_reconcile(['status' => 4, 'type' => 'HLF'], ['type' => 'ELW']));
    expect_true(!vehicle_update_requires_leader_reconcile(false, ['status' => 4]));
    expect_true(!vehicle_update_requires_leader_reconcile($saved, ['name' => '1-HLF-1']));
});

test_case('Nur echte Einsatzstatuswechsel stoßen die Einsatzleiterprüfung an', static function (): void {
    $saved = ['status' => 'active'];
    expect_true(!event_update_requires_leader_reconcile($saved, ['status' => 'active']));
    expect_true(event_update_requires_leader_reconcile($saved, ['status' => 'completed']));
    expect_true(!event_update_requires_leader_reconcile(false, ['status' => 'active']));
});

test_case('Sprechwunschvarianten werden als Status 5 erkannt', static function (): void {
    expect_true(message_is_speech_request(['message' => 'S5']));
    expect_true(message_is_speech_request(['message' => 'FMS5']));
    expect_true(message_is_speech_request(['message' => 'Info', 'long_message' => 'Fahrzeug mit Sprechwunsch']));
    expect_true(!message_is_speech_request(['message' => 'S4', 'long_message' => 'Ankunft']));
});

test_case('Einsatzleiter RD wird ab drei RTW nach der ersten Ankunft bestimmt', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '1_RTW_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00'],
        ['id' => 2, 'game_vehicle_id' => '2_RTW_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:04:00'],
        ['id' => 3, 'game_vehicle_id' => '3_RTW_A', 'status' => 3, 'first_status_4_at' => null],
    ];
    expect_same(1, select_medical_incident_leader($vehicles));
    expect_same(null, select_medical_incident_leader(array_slice($vehicles, 0, 2)));
});

test_case('Das erste eingetroffene Notarztfahrzeug übernimmt den Einsatzleiter RD', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '1_RTW_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00'],
        ['id' => 2, 'game_vehicle_id' => '2_RTW_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:04:00'],
        ['id' => 3, 'game_vehicle_id' => '3_RTW_A', 'status' => 3, 'first_status_4_at' => null],
        ['id' => 4, 'game_vehicle_id' => '4_NEF_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:06:00'],
        ['id' => 5, 'game_vehicle_id' => '2_NEF_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:08:00'],
    ];
    expect_same(4, select_medical_incident_leader($vehicles));
    $vehicles[3]['status'] = 7;
    expect_same(5, select_medical_incident_leader($vehicles));
    $vehicles[4]['status'] = 1;
    expect_same(1, select_medical_incident_leader($vehicles));
});

test_case('Zwei Notarztfahrzeuge reichen für einen Einsatzleiter RD', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '4_NEF_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:04:00'],
        ['id' => 2, 'game_vehicle_id' => 'Christoph_82', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00'],
    ];
    expect_same(2, select_medical_incident_leader($vehicles));
    expect_same(null, select_medical_incident_leader(array_slice($vehicles, 0, 1)));
});

test_case('Status 0 bleibt stehen, wenn danach Status 5 kommt', static function (): void {
    $urgent = ['entity_id' => '1_RTW_A', 'message' => 'Sprechwunsch', 'priority' => 'urgent'];
    $normal = ['entity_id' => '1_RTW_A', 'message' => 'Sprechwunsch'];
    expect_same('urgent', keep_urgent_speech_priority($normal, ['meta' => json_encode($urgent)])['priority'] ?? null);
    expect_same('urgent', keep_urgent_speech_priority($urgent, ['meta' => json_encode($normal)])['priority'] ?? null);
    expect_same(null, keep_urgent_speech_priority($normal, ['meta' => json_encode($normal)])['priority'] ?? null);
    expect_same(null, keep_urgent_speech_priority($normal, [])['priority'] ?? null);
    expect_same(null, keep_urgent_speech_priority($normal, ['meta' => 'kaputt'])['priority'] ?? null);
});

test_case('Status 0 nach quittiertem Sprechwunsch braucht eine neue Quittung', static function (): void {
    $urgent = ['entity_id' => '1_RTW_A', 'message' => 'Sprechwunsch', 'priority' => 'urgent'];
    $normal = ['entity_id' => '1_RTW_A', 'message' => 'Sprechwunsch'];
    $acked = ['acknowledged' => 1, 'meta' => json_encode($normal)];
    expect_true(speech_request_reopens([$acked], $urgent));
    expect_true(!speech_request_reopens([['acknowledged' => 0, 'meta' => json_encode($normal)]], $urgent));
    expect_true(!speech_request_reopens([$acked], $normal));
    expect_true(!speech_request_reopens([['acknowledged' => 1, 'meta' => json_encode($urgent)]], $urgent));
    expect_true(!speech_request_reopens([], $urgent));
});

test_case('Der OrgL vor Ort ist immer Einsatzleiter RD', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '4_NEF_A', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00'],
        ['id' => 2, 'game_vehicle_id' => 'Christoph_82', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:03:00'],
        ['id' => 3, 'game_vehicle_id' => '4_ORGL_1', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:05:00'],
    ];
    expect_same(3, select_medical_incident_leader($vehicles));
    expect_same(3, select_medical_incident_leader([$vehicles[2]]));
    expect_true(is_rescue_incident_vehicle($vehicles[2]));
    $vehicles[2]['status'] = 3;
    $vehicles[2]['first_status_4_at'] = null;
    expect_same(1, select_medical_incident_leader($vehicles));
});

test_case('Notarzt- und Intensivtransportmittel gelten als notarztbesetzt', static function (): void {
    foreach (['NEF', 'NAW', 'ITW', 'RTH', 'ITH'] as $type) {
        expect_true(is_physician_staffed_incident_vehicle(['game_vehicle_id' => "4_{$type}_A"]));
    }
    expect_true(is_physician_staffed_incident_vehicle(['game_vehicle_id' => 'Christoph_82']));
    expect_true(is_rescue_incident_vehicle(['game_vehicle_id' => 'Christoph_82']));
    expect_true(!is_physician_staffed_incident_vehicle(['game_vehicle_id' => '4_RTW_A']));
});

test_case('Der ITW ohne Notarzt zählt wie ein RTW', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '42_ITW_1', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00', 'mode' => 'Ohne Notarzt'],
        ['id' => 2, 'game_vehicle_id' => '42_NEF_1', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:04:00', 'mode' => null],
        ['id' => 3, 'game_vehicle_id' => '41_RTW_1', 'status' => 3, 'first_status_4_at' => null, 'mode' => null],
        ['id' => 4, 'game_vehicle_id' => '41_RTW_2', 'status' => 3, 'first_status_4_at' => null, 'mode' => null],
    ];
    expect_same(null, select_medical_incident_leader(array_slice($vehicles, 0, 2)));
    expect_same(2, select_medical_incident_leader($vehicles));
    unset($vehicles[1]);
    expect_same(1, select_medical_incident_leader($vehicles));
    $vehicles[0]['mode'] = 'Mit Notarzt';
    expect_true(is_physician_staffed_incident_vehicle($vehicles[0]));
    expect_same(null, select_medical_incident_leader($vehicles));
});

test_case('Der vom Spiel gemeldete Modus bleibt bis zur nächsten Meldung', static function (): void {
    $saved = ['mode' => 'AB-Mulde [3]'];
    expect_same('AB-Mulde [3]', vehicle_mode($saved, ['status' => 2]));
    expect_same('AB-Wasser [4]', vehicle_mode($saved, ['mode' => ' AB-Wasser [4] ']));
    expect_same(null, vehicle_mode($saved, ['mode' => '']));
    expect_same('AB-Mulde [3]', vehicle_mode($saved, ['mode' => ['x']]));
    expect_same(null, vehicle_mode(false, []));
    $row = ['name' => 'WLF', 'type' => '7', 'modes' => 'a,b', 'mode' => 'a', 'lanes' => null, 'x' => 1.0, 'y' => 2.0, 'status' => 2];
    expect_true(vehicle_change_kinds($row, array_merge($row, ['mode' => 'b']))['data']);
});

test_case('Einsatzleiter FW folgt der Reihenfolge HLF, ELW und B-Dienst', static function (): void {
    $vehicles = [
        ['id' => 1, 'game_vehicle_id' => '2_HLF_1', 'type' => 'HLF', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:02:00'],
        ['id' => 2, 'game_vehicle_id' => '3_HLF_1', 'type' => 'HLF', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:04:00'],
    ];
    expect_same(1, select_fire_incident_leader($vehicles));

    $vehicles[] = ['id' => 3, 'game_vehicle_id' => '2_ELW_1', 'type' => 'ELW', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:06:00'];
    expect_same(3, select_fire_incident_leader($vehicles));

    // 4-ELW-1 ist ein C-Dienst wie die anderen ELW, der erste ELW vor Ort bleibt
    $vehicles[] = ['id' => 4, 'game_vehicle_id' => '4_ELW_1', 'type' => 'ELW', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:08:00'];
    expect_same(3, select_fire_incident_leader($vehicles));

    $vehicles[] = ['id' => 5, 'game_vehicle_id' => '1_KDOW_1', 'type' => 'KDOW', 'status' => 4, 'first_status_4_at' => '2026-08-18 10:10:00'];
    expect_same(5, select_fire_incident_leader($vehicles));

    $vehicles[4]['status'] = 7;
    expect_same(3, select_fire_incident_leader($vehicles));
    $vehicles[2]['status'] = 1;
    expect_same(4, select_fire_incident_leader($vehicles));
    $vehicles[3]['status'] = 1;
    expect_same(1, select_fire_incident_leader($vehicles));
});

test_case('Einsatzleiter FW wird erst nach Status 4 automatisch bestimmt', static function (): void {
    expect_same(null, select_fire_incident_leader([
        ['id' => 1, 'game_vehicle_id' => '2-HLF-1', 'type' => 'HLF', 'status' => 3, 'first_status_4_at' => null],
        ['id' => 2, 'game_vehicle_id' => '2-ELW-1', 'type' => 'ELW', 'status' => 3, 'first_status_4_at' => null],
        ['id' => 3, 'game_vehicle_id' => '4-ELW-1', 'type' => 'ELW', 'status' => 3, 'first_status_4_at' => null],
        ['id' => 4, 'game_vehicle_id' => '1-KDOW-1', 'type' => 'KDOW', 'status' => 3, 'first_status_4_at' => null],
    ]));
});

test_case('Einsatzleiterwechsel werden als Rückmeldung formuliert', static function (): void {
    expect_same(
        'Einsatzleiter FW bestimmt: 1-HLF-1',
        event_leader_feedback_text('fire', null, '1-HLF-1')
    );
    expect_same(
        'Einsatzleiter RD gewechselt: 1-RTW-1 → 4-NEF-A',
        event_leader_feedback_text('medical', '1-RTW-1', '4-NEF-A')
    );
    expect_same(
        'Einsatzleiter RD automatisch bestimmt: 1-RTW-1',
        event_leader_feedback_text('medical', null, '1-RTW-1', true)
    );
    expect_same(
        'Einsatzleiter FW aufgehoben: 1-HLF-1',
        event_leader_feedback_text('fire', '1-HLF-1', null)
    );
    expect_same(null, event_leader_feedback_text('fire', '1-HLF-1', '1-HLF-1'));
});

test_case('Straßennetz verwirft ungültige Kanten', static function (): void {
    $routing = normalize_routing_config([
        'meters_per_world_unit' => 0.1,
        'nodes' => [
            ['id' => 'a', 'x' => 10, 'y' => -20],
            ['id' => 'b', 'x' => 30, 'y' => -40],
        ],
        'edges' => [
            ['id' => 'valid', 'from' => 'a', 'to' => 'b', 'kind' => 'bridge', 'name' => ' Neustadtstraße '],
            ['id' => 'missing', 'from' => 'a', 'to' => 'c', 'kind' => 'road'],
        ],
    ]);
    expect_same(2, count($routing['nodes']));
    expect_same(1, count($routing['edges']));
    expect_same('bridge', $routing['edges'][0]['kind']);
    expect_same('Neustadtstraße', $routing['edges'][0]['name']);
});

test_case('Normalisierte Straßenpunkte werden auf Sitzungskoordinaten abgebildet', static function (): void {
    $routing = routing_for_session(normalize_routing_config([
        'coordinate_space' => 'normalized',
        'meters_per_world_unit' => 0.1,
        'map_width_px' => 8192,
        'map_height_px' => 8192,
        'pixels_per_meter' => 10.5,
        'grid_size_m' => 50,
        'nodes' => [['id' => 'mitte', 'x' => 0.5, 'y' => -0.25]],
        'edges' => [],
        'bma_zones' => [[
            'id' => 'schloss',
            'name' => 'Schloss',
            'points' => [
                ['x' => 0.4, 'y' => -0.2],
                ['x' => 0.6, 'y' => -0.2],
                ['x' => 0.5, 'y' => -0.4],
            ],
        ]],
    ]), [
        'min_x' => -100,
        'max_x' => 300,
        'min_y' => 0,
        'max_y' => 400,
    ]);
    expect_same('world', $routing['coordinate_space']);
    expect_same(100.0, $routing['nodes'][0]['x']);
    expect_same(-100.0, $routing['nodes'][0]['y']);
    expect_same(60.0, $routing['bma_zones'][0]['points'][0]['x']);
    expect_same(-80.0, $routing['bma_zones'][0]['points'][0]['y']);
    expect_same(140.0, $routing['bma_zones'][0]['points'][1]['x']);
    expect_same(-160.0, $routing['bma_zones'][0]['points'][2]['y']);
    $expected_scale = (8192 / 10.5) / 400;
    expect_true(abs($routing['meters_per_world_unit_x'] - $expected_scale) < 0.000001);
    expect_true(abs($routing['meters_per_world_unit_y'] - $expected_scale) < 0.000001);
});

test_case('Datenbankverbindung bekommt den Offset der App-Zeitzone', static function (): void {
    $berlin = new DateTimeZone('Europe/Berlin');
    expect_same('+02:00', db_session_time_zone($berlin, new DateTimeImmutable('2026-09-04 18:50:00', $berlin)));
    expect_same('+01:00', db_session_time_zone($berlin, new DateTimeImmutable('2026-01-15 18:50:00', $berlin)));
    expect_same('+00:00', db_session_time_zone(new DateTimeZone('UTC'), new DateTimeImmutable('2026-09-04 18:50:00')));
    $newYork = new DateTimeZone('America/New_York');
    expect_same('-04:00', db_session_time_zone($newYork, new DateTimeImmutable('2026-09-04 12:00:00', $newYork)));
    $kolkata = new DateTimeZone('Asia/Kolkata');
    expect_same('+05:30', db_session_time_zone($kolkata, new DateTimeImmutable('2026-09-04 12:00:00', $kolkata)));
});

test_case('Ohne APP_TIMEZONE gilt Europe/Berlin', static function (): void {
    expect_same('Europe/Berlin', app_time_zone()->getName());
});

test_case('Fahrzeugupdate: neues Fahrzeug zählt als Daten- und Positionsänderung', static function (): void {
    $kinds = vehicle_change_kinds(false, ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => null, 'x' => 1, 'y' => 2, 'status' => 2]);
    expect_same(['positions' => true, 'data' => true], $kinds);
});

test_case('Fahrzeugupdate: nur Koordinaten anders ist eine reine Positionsänderung', static function (): void {
    $saved = ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => 'Normal,Sonder', 'x' => 1.0, 'y' => 2.0, 'status' => 3];
    $kinds = vehicle_change_kinds($saved, ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => 'Normal,Sonder', 'x' => 1.5, 'y' => 2.0, 'status' => 3]);
    expect_same(['positions' => true, 'data' => false], $kinds);
});

test_case('Fahrzeugupdate: Statuswechsel ist eine Datenänderung ohne Positionsänderung', static function (): void {
    $saved = ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => null, 'x' => 1.0, 'y' => 2.0, 'status' => 3];
    $kinds = vehicle_change_kinds($saved, ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => null, 'x' => 1.0, 'y' => 2.0, 'status' => 4]);
    expect_same(['positions' => false, 'data' => true], $kinds);
});

test_case('Fahrzeugupdate: identische Werte ändern nichts', static function (): void {
    $saved = ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => null, 'x' => 1.0, 'y' => 2.0, 'status' => 3];
    $kinds = vehicle_change_kinds($saved, ['name' => '1-HLF-1', 'type' => 'HLF', 'modes' => null, 'x' => '1', 'y' => '2', 'status' => '3']);
    expect_same(['positions' => false, 'data' => false], $kinds);
});

test_case('Fahrzeugupdate: neuer Spurstand der Autobahn ist eine Datenänderung', static function (): void {
    $saved = ['name' => 'Autobahn', 'type' => 'None', 'modes' => null, 'lanes' => '00', 'x' => 1.0, 'y' => 2.0, 'status' => 2];
    $kinds = vehicle_change_kinds($saved, array_merge($saved, ['lanes' => '30']));
    expect_same(['positions' => false, 'data' => true], $kinds);
});

test_case('Spurstand: nur zwei Ziffern von 0 bis 3 gelten', static function (): void {
    foreach (['00', '30', '12', '33'] as $ok) expect_true(valid_vehicle_lanes($ok), $ok);
    foreach (['', '0', '000', '40', '3a', 30, null] as $bad) expect_true(!valid_vehicle_lanes($bad), var_export($bad, true));
});

test_case('Sync-Fingerabdruck ignoriert Positionen und Fahrzeugreihenfolge, nicht aber Status, Einsätze und Uhrzeit', static function (): void {
    $base = [
        'vehicles' => [
            ['game_vehicle_id' => '1_HLF_1', 'status' => 2, 'x' => 10, 'y' => 20],
            ['game_vehicle_id' => '2_RTW_1', 'status' => 1, 'x' => 30, 'y' => 40],
        ],
        'events' => [['game_event_id' => '7', 'name' => 'Brand', 'x' => 1, 'y' => 2]],
        'time' => ['h' => 18, 'm' => 50],
    ];
    $moved = $base;
    $moved['vehicles'][0]['x'] = 99;
    $reordered = $base;
    $reordered['vehicles'] = array_reverse($base['vehicles']);
    $status = $base;
    $status['vehicles'][0]['status'] = 3;
    $event = $base;
    $event['events'][0]['name'] = 'Brand 2';
    $clock = $base;
    $clock['time']['m'] = 51;

    $fingerprint = sync_fingerprint($base);
    expect_same(64, strlen($fingerprint));
    expect_same($fingerprint, sync_fingerprint($moved));
    expect_same($fingerprint, sync_fingerprint($reordered));
    expect_true($fingerprint !== sync_fingerprint($status), 'Statuswechsel muss den Fingerabdruck ändern');
    expect_true($fingerprint !== sync_fingerprint($event), 'Einsatzänderung muss den Fingerabdruck ändern');
    expect_true($fingerprint !== sync_fingerprint($clock), 'Uhrzeit muss den Fingerabdruck ändern');
});

test_case('Revisionscache: Schlüssel je Sitzung', static function (): void {
    expect_same('aublst:rev:42', revision_cache_key(42));
    expect_same('aublst:rev:42', revision_cache_key('42'));
});

test_case('Revisionscache: liefert gespeicherte Revisionen oder null', static function (): void {
    if (!revision_cache_available()) {
        // Ohne APCu bleibt der Datenbankpfad im Stream aktiv.
        revision_cache_store(7, 3, 9);
        expect_same(null, revision_cache_fetch(7));
        return;
    }
    if (!apcu_enabled()) {
        throw new RuntimeException('APCu ist geladen, aber apc.enable_cli fehlt; der Test kann den Cache nicht prüfen.');
    }
    expect_same(null, revision_cache_fetch(999999));
    revision_cache_store(7, 3, 9);
    expect_same([3, 9], revision_cache_fetch(7));
    revision_cache_store(7, 4, 9);
    expect_same([4, 9], revision_cache_fetch(7));
    // Der Stream darf einen vorhandenen Wert nicht überschreiben.
    revision_cache_store(7, 2, 1, true);
    expect_same([4, 9], revision_cache_fetch(7));
    revision_cache_store(8, 2, 1, true);
    expect_same([2, 1], revision_cache_fetch(8));
});

test_case('Wirkstatus: ohne Override gilt der Spielstatus', static function (): void {
    expect_same(['status' => 3, 'game_status' => 3, 'override' => false], vehicle_effective_status(['status' => 2, 'game_status' => 2, 'unavailable_override' => 0], 3));
    expect_same(['status' => 2, 'game_status' => 2, 'override' => false], vehicle_effective_status(false, 2));
    expect_same(['status' => 2, 'game_status' => 2, 'override' => false], vehicle_effective_status(false, null));
});

test_case('Wirkstatus: Override hält Status 6, bis das Spiel Status 2 meldet', static function (): void {
    $saved = ['status' => 6, 'game_status' => 4, 'unavailable_override' => 1];
    expect_same(['status' => 6, 'game_status' => 3, 'override' => true], vehicle_effective_status($saved, 3));
    expect_same(['status' => 6, 'game_status' => 4, 'override' => true], vehicle_effective_status($saved, null));
    expect_same(['status' => 2, 'game_status' => 2, 'override' => false], vehicle_effective_status($saved, 2));
});

test_case('Wirkstatus: Spielstatus 6 bleibt ohne Override ein Spielstatus', static function (): void {
    expect_same(['status' => 6, 'game_status' => 6, 'override' => false], vehicle_effective_status(['status' => 4, 'game_status' => 4, 'unavailable_override' => 0], 6));
});

test_case('Layout-Codes: sechs Zeichen ohne verwechselbare Buchstaben', static function (): void {
    for ($i = 0; $i < 50; $i++) {
        $code = layout_code();
        expect_same(6, strlen($code));
        expect_true(preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $code) === 1, "Unerwartetes Zeichen in $code");
    }
    expect_same('K7F2MX', normalize_layout_code(' k7f2mx '));
    expect_same(null, normalize_layout_code('K7F2M'));
    expect_same(null, normalize_layout_code('K7F2-X'));
});

test_case('Layout-Namen werden gekürzt und leere ersetzt', static function (): void {
    expect_same('Unbenannte Ansicht', normalize_layout_name('   '));
    expect_same('Wachraum Nord', normalize_layout_name("Wachraum \n Nord"));
    expect_same(60, mb_strlen(normalize_layout_name(str_repeat('ä', 80))));
});

test_case('Layout-Nutzdaten brauchen eine nicht leere Fensterliste in Größe', static function (): void {
    expect_true(validate_layout_payload(['panels' => [['key' => 'map', 'type' => 'map', 'x' => 0, 'y' => 0, 'w' => 24, 'h' => 16]]]) === null);
    expect_true(validate_layout_payload(['panels' => []]) !== null);
    expect_true(validate_layout_payload('nix') !== null);
    expect_true(validate_layout_payload(['panels' => [['note' => str_repeat('x', 70000)]]]) !== null);
});

test_case('Adapter fragt schnell nur, solange eine Leitstelle offen ist', static function (): void {
    expect_same(COMMAND_POLL_IDLE_MS, command_poll_interval(null, 1000));
    expect_same(COMMAND_POLL_ACTIVE_MS, command_poll_interval(990, 1000));
    expect_same(COMMAND_POLL_ACTIVE_MS, command_poll_interval(1000 - DISPATCHER_SEEN_SECONDS, 1000));
    expect_same(COMMAND_POLL_IDLE_MS, command_poll_interval(999 - DISPATCHER_SEEN_SECONDS, 1000));
});

// Braucht APCu im CLI (php -d apc.enable_cli=1), sonst gibt es keinen Cache zu prüfen.
test_case('Leer-Marke für Befehle verfällt mit jedem neuen Befehl, auch nach dem Commit', static function (): void {
    if (!revision_cache_available() || !apcu_enabled()) return;
    $sid = 990001;
    $token = 'zz01';
    apcu_delete(command_revision_key($sid));
    command_cache_mark_empty($token, $sid, command_cache_revision($sid));
    expect_same($sid, command_cache_known_empty($token), 'Leerer Abruf wird gemerkt');

    command_cache_bump($sid); // Insert in einer Transaktion
    command_cache_mark_empty($token, $sid, command_cache_revision($sid)); // Abruf vor dem Commit sieht nichts
    command_cache_bump($sid); // nach dem Commit
    expect_same(null, command_cache_known_empty($token), 'Nach dem Commit geht der Abruf wieder an die Datenbank');

    command_cache_mark_empty($token, $sid, command_cache_revision($sid));
    command_cache_forget_token($token);
    expect_same(null, command_cache_known_empty($token), 'Ein neu vergebener Code erbt keine Marke');
});

test_case('Adapter-API v1 löst Pfade auf und liest den Sitzungscode nur aus dem Header', static function (): void {
    expect_same(['sync', true, []], adapter_route('POST', '/v1/session/sync/'));
    expect_same(['session_create', false, []], adapter_route('post', 'v1/sessions'));
    expect_same([405, 'Methode nicht erlaubt'], adapter_route('GET', '/v1/session/sync'));
    expect_same(404, adapter_route('POST', '/v1/session/../sync')[0]);
    expect_same('ab12', bearer_token('Bearer AB12'));
    expect_same(null, bearer_token('Basic ab12'));
    expect_same(null, bearer_token('Bearer ab12 x'));
});

test_case('Adapter-API: Routentabelle und adapter-api.yaml stimmen überein', static function (): void {
    $yaml = (string)file_get_contents(__DIR__ . '/../adapter-api.yaml');
    preg_match_all('/^  (\/v[12]\/\S+):\R    (get|post|put):/m', $yaml, $m, PREG_SET_ORDER);
    $documented = array_map(static fn(array $r): string => strtoupper($r[2]) . ' ' . $r[1], $m);
    sort($documented);
    $routes = array_keys(ADAPTER_ROUTES);
    sort($routes);
    expect_same($routes, $documented);
});

test_case('Adapter-API v2: Takt-Route und Fehlerobjekt', static function (): void {
    expect_same(['session_tick', true, []], adapter_route('POST', '/v2/session/tick'));
    expect_same(['session_create', false, []], adapter_route('POST', '/v2/sessions'));
    expect_same([405, 'Methode nicht erlaubt'], adapter_route('GET', '/v2/session/tick'));
    expect_same(404, adapter_route('POST', '/v2/session/sync')[0], 'v2 hat keine Einzelrouten für den Sync');
    expect_same(['code' => 'invalid_payload', 'message' => 'x', 'retry' => false], adapter_error(422, 'x'));
    expect_true(adapter_error(503, 'x')['retry'], 'Eine weggebrochene Datenbank ist einen neuen Versuch wert');
    expect_true(!adapter_error(500, 'x')['retry'], 'Ein Fehler im Server verwirft die Daten nach einigen Versuchen');
    expect_same('server_error', adapter_error(500, 'x')['code']);
    expect_same(false, adapter_v2_errors(), 'Ohne adapter.php/v2 bleibt das Fehlerformat von v1');
});

test_case('Adapter-API v2: Takt wird vor dem Speichern geprüft', static function (): void {
    $ok = ['schema' => 2, 'mod_id' => 'AUBPlus'];
    expect_same(null, adapter_tick_problem($ok));
    expect_same(null, adapter_tick_problem($ok + [
        'sync' => [
            'vehicles' => [['game_vehicle_id' => '1']],
            'players' => ['0' => 'Name'],
            'time' => ['h' => 12, 'm' => '5'],
            'map_bounds' => ['min_x' => -1.5, 'max_x' => '100'],
        ],
        'ack' => [7, '8'],
        'status' => ['game' => true],
        'log' => [['level' => 'info', 'text' => 'x']],
        'want_commands' => true,
    ]));
    $field = static fn(array $extra): ?string => adapter_tick_problem($extra + $ok)[0] ?? null;
    expect_same('schema', adapter_tick_problem(['mod_id' => 'AUBPlus'])[0]);
    expect_same('mod_id', $field(['mod_id' => 'AUBMP']));
    expect_same('mod_id', adapter_tick_problem(['schema' => 2])[0]);
    expect_same('want_commands', $field(['want_commands' => 1]));
    expect_same('sync', $field(['sync' => [1, 2]]));
    expect_same('sync.vehicles', $field(['sync' => ['vehicles' => ['a' => []]]]));
    expect_same('sync.events.1', $field(['sync' => ['events' => [[], 'x']]]));
    expect_same('sync.players', $field(['sync' => ['players' => 'Name']]));
    expect_same('sync.time', $field(['sync' => ['time' => ['h' => 'zwölf', 'm' => 0]]]));
    expect_same('sync.time', $field(['sync' => ['time' => ['h' => 1]]]));
    expect_same('sync.map_bounds.max_y', $field(['sync' => ['map_bounds' => ['max_y' => 'weit']]]));
    expect_same('ack', $field(['ack' => '7']));
    expect_same('ack', $field(['ack' => range(1, ADAPTER_TICK_MAX_ACK + 1)]));
    expect_same('ack.0', $field(['ack' => [0]]));
    expect_same('ack.1', $field(['ack' => [1, '1 OR 1=1']]));
    expect_same('status', $field(['status' => 'läuft']));
    expect_same('log', $field(['log' => array_fill(0, SESSION_LOG_MAX_ENTRIES + 1, [])]));
});

test_case('Adapter-API v1: Mod-Routen lesen Platzhalter aus dem Pfad', static function (): void {
    expect_same(
        ['mod_manifest', false, ['mod_id' => 'AUBMP_Hypax_Submod', 'version' => '0.2.0']],
        adapter_route('POST', '/v1/mods/AUBMP_Hypax_Submod/versions/0.2.0/manifest')
    );
    $sha = str_repeat('a', 64);
    expect_same(['mod_upload_chunk', false, ['sha256' => $sha, 'chunk' => '3']], adapter_route('PUT', "/v1/uploads/$sha/3"));
    expect_same(['mod_upload_complete', false, ['sha256' => $sha]], adapter_route('POST', "/v1/uploads/$sha/complete"));
    expect_same(['mod_catalog', false, []], adapter_route('POST', '/v1/mods/catalog'));
    expect_same([405, 'Methode nicht erlaubt'], adapter_route('GET', "/v1/uploads/$sha/3"));
    expect_same(404, adapter_route('POST', '/v1/mods/x/versions/../manifest')[0]);
    expect_same(404, adapter_route('POST', '/v1/mods/a%2Fb/versions/1/manifest')[0]);
});

test_case('Mod-Download: Pfade aus dem Manifest bleiben im Mod-Ordner', static function (): void {
    foreach (['Save/a.sav', 'Units/Fahrzeuge/RTW.e4p', 'Ä Ö/ß.txt', '4_LST/AUBMP.cfg'] as $ok) {
        expect_true(mod_path_valid($ok), "$ok sollte gültig sein");
    }
    foreach (['', '/abs', 'C:/x', 'C:x', '../x', 'a/../b', 'a/./b', 'a//b', 'a\\b', 'a/b/', 'name.', 'name ', 'nul', 'Con.txt', "a\x01b"] as $bad) {
        expect_true(!mod_path_valid($bad), var_export($bad, true) . ' sollte ungültig sein');
    }
    expect_true(mod_pattern_valid('Save/**'));
    expect_true(mod_pattern_valid('4_LST/*.cfg'));
    expect_true(!mod_pattern_valid('../*'));
});

function mod_test_manifest(): array {
    $a = str_repeat('a', 64);
    $b = str_repeat('b', 64);
    return [
        'folder' => 'AUBMP Hypax Submod',
        'base' => ['folder' => 'AUBMP', 'label' => '2.1', 'files' => [['path' => 'Maps/alt.e4m', 'size' => 5, 'sha256' => $a]]],
        'files' => [
            ['path' => 'Maps/neu.e4m', 'size' => 5, 'sha256' => $a, 'origin' => 'base'],
            ['path' => 'Units/RTW.e4p', 'size' => 7, 'sha256' => $b, 'origin' => 'mod'],
            ['path' => 'Units/RTW2.e4p', 'size' => 7, 'sha256' => $b, 'origin' => 'mod'],
        ],
        'keep' => ['Save/**', '4_LST/*.cfg'],
    ];
}

function expect_manifest_error(array $manifest, string $part): void {
    try {
        mod_normalize_manifest($manifest);
    } catch (ModRequestError $e) {
        expect_same(422, $e->status);
        expect_true(str_contains($e->getMessage(), $part), "Fehlertext ohne \"$part\": {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Manifest hätte abgelehnt werden müssen ($part)");
}

test_case('Mod-Download: ein fehlerhafter Eintrag lehnt die ganze Version ab', static function (): void {
    $manifest = mod_normalize_manifest(mod_test_manifest());
    expect_same(3, count($manifest['files']));
    expect_same([str_repeat('b', 64) => 7], mod_manifest_mod_hashes($manifest), 'Gleiche Dateien zählen einmal');

    $bad = mod_test_manifest();
    $bad['files'][1]['path'] = '../../Em4.exe';
    expect_manifest_error($bad, 'Ungültiger Pfad');

    $bad = mod_test_manifest();
    $bad['files'][2]['path'] = 'units/rtw.E4P';
    expect_manifest_error($bad, 'Doppelter Pfad');

    $bad = mod_test_manifest();
    $bad['files'][0]['sha256'] = str_repeat('c', 64);
    expect_manifest_error($bad, 'aus der Basis');

    $bad = mod_test_manifest();
    $bad['folder'] = 'aubmp';
    expect_manifest_error($bad, 'nicht gleich');

    $bad = mod_test_manifest();
    $bad['files'][1]['size'] = '7';
    expect_manifest_error($bad, 'SHA-256 fehlt');
});

test_case('Mod-Download: signierte Links laufen ab und lassen sich nicht umschreiben', static function (): void {
    $sha = str_repeat('d', 64);
    $url = mod_link_url('https://dl.example', $sha, 2000, 'geheim');
    expect_true(str_starts_with($url, "https://dl.example/$sha?e=2000&s="));
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    expect_true(mod_link_valid($sha, $q['e'], $q['s'], 'geheim', 1999));
    expect_true(!mod_link_valid($sha, $q['e'], $q['s'], 'geheim', 2001), 'abgelaufen');
    expect_true(!mod_link_valid($sha, '3000', $q['s'], 'geheim', 1999), 'Ablauf verlängert');
    expect_true(!mod_link_valid(str_repeat('e', 64), $q['e'], $q['s'], 'geheim', 1999), 'andere Datei');
    expect_true(!mod_link_valid($sha, $q['e'], $q['s'], '', 1999), 'ohne Schlüssel nie gültig');

    $manifest = mod_manifest_with_links(mod_normalize_manifest(mod_test_manifest()), 'https://dl.example', 'geheim', 1000);
    expect_same(1000 + MOD_LINK_SECONDS, $manifest['links_expire_at']);
    expect_true(!isset($manifest['files'][0]['url']), 'Basisdateien kommen aus dem lokalen AUBMP');
    expect_true(str_contains($manifest['files'][1]['url'], str_repeat('b', 64)));
});

test_case('Mod-Download: Zugangscodes und Stücke', static function (): void {
    $code = mod_generate_code();
    expect_true((bool)preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code), $code);
    expect_same(mod_code_hash($code), mod_code_hash(strtolower(str_replace('-', ' ', $code))));
    expect_same(0, mod_chunk_count(0));
    expect_same(1, mod_chunk_count(MOD_CHUNK_BYTES));
    expect_same(2, mod_chunk_count(MOD_CHUNK_BYTES + 1));
    expect_same(1, mod_chunk_length(MOD_CHUNK_BYTES + 1, 1));
    expect_same([0, 2, 3], mod_received_list('3,,0,2,3'));
});

function mod_test_store(): string {
    $dir = sys_get_temp_dir() . '/aublst-mods-' . bin2hex(random_bytes(4));
    mkdir($dir);
    return $dir;
}

function mod_test_remove(string $dir): void {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    rmdir($dir);
}

test_case('Mod-Download: Stücke werden zusammengesetzt und gegen SHA-256 geprüft', static function (): void {
    $store = mod_test_store();
    try {
        $data = 'abcdefghij';
        $sha = hash('sha256', $data);
        mkdir(mod_upload_dir($store, $sha), 0775, true);
        foreach (str_split($data, 4) as $i => $part) file_put_contents(mod_upload_dir($store, $sha) . "/$i", $part);
        expect_true(mod_assemble_upload($store, $sha, 10, 4));
        expect_same($data, file_get_contents(mod_store_path($store, $sha)));

        $wrong = str_repeat('f', 64);
        mkdir(mod_upload_dir($store, $wrong), 0775, true);
        foreach (str_split($data, 4) as $i => $part) file_put_contents(mod_upload_dir($store, $wrong) . "/$i", $part);
        expect_true(!mod_assemble_upload($store, $wrong, 10, 4));
        expect_true(!is_file(mod_store_path($store, $wrong)), 'Eine falsche Datei kommt nicht in den Speicher');
        expect_same([], glob(dirname(mod_store_path($store, $wrong)) . '/*.tmp'));
    } finally {
        mod_test_remove($store);
    }
});

function mod_test_db(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE mods (mod_id TEXT PRIMARY KEY, name TEXT)');
    $pdo->exec('CREATE TABLE mod_channels (id INTEGER PRIMARY KEY, mod_id TEXT, name TEXT, is_public INT DEFAULT 0, discord_role_id TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE mod_channel_codes (id INTEGER PRIMARY KEY, channel_id INT, label TEXT, code_hash TEXT UNIQUE,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, last_used_at TEXT)');
    $pdo->exec('CREATE TABLE mod_versions (id INTEGER PRIMARY KEY, channel_id INT, mod_id TEXT, version TEXT, folder TEXT, base_folder TEXT, base_label TEXT,
        notes TEXT, manifest BLOB, mod_hashes TEXT, file_count INT, total_bytes INT, download_bytes INT, status TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
        published_at TEXT, discord_error TEXT, UNIQUE (channel_id, version))');
    $pdo->exec('CREATE TABLE mod_files (sha256 TEXT PRIMARY KEY, size INT, created_at TEXT)');
    $pdo->exec('CREATE TABLE mod_uploads (sha256 TEXT PRIMARY KEY, size INT, chunk_size INT, received TEXT, created_at TEXT, updated_at TEXT)');
    $pdo->exec("INSERT INTO mods VALUES ('SUB', 'Hypax Submod')");
    $pdo->exec("INSERT INTO mod_channels (id, mod_id, name, is_public, discord_role_id) VALUES (1, 'SUB', 'Stabil', 1, NULL), (2, 'SUB', 'Test', 0, '777'), (3, 'SUB', 'Leer', 0, NULL)");
    $pdo->prepare("INSERT INTO mod_channel_codes (channel_id, label, code_hash) VALUES (2, 'Anna', ?)")->execute([mod_code_hash('ABCD-EFGH-JKLM')]);
    $version = $pdo->prepare("INSERT INTO mod_versions (channel_id, mod_id, version, folder, base_folder, base_label, notes, manifest, mod_hashes, file_count, total_bytes, download_bytes, status, published_at)
        VALUES (?, 'SUB', ?, 'Sub', 'AUBMP', '2.1', ?, '', ?, 1, 10, 5, ?, ?)");
    $version->execute([1, '1.0', 'alt', str_repeat('1', 64), 'published', '2026-11-01 10:00:00']);
    $version->execute([1, '1.1', 'neu', str_repeat('2', 64), 'published', '2026-11-20 10:00:00']);
    $version->execute([1, '1.2', 'Entwurf', str_repeat('3', 64), 'draft', null]);
    $version->execute([2, '1.3-test', 'Test', str_repeat('4', 64), 'published', '2026-11-25 10:00:00']);
    $version->execute([2, '1.4-test', 'zurückgezogen', '', 'withdrawn', '2026-11-26 10:00:00']);
    return $pdo;
}

test_case('Mod-Download: Katalog zeigt private Kanäle nur mit Code', static function (): void {
    $pdo = mod_test_db();
    $public = mod_catalog($pdo, []);
    expect_same(1, count($public['mods']));
    expect_same('Hypax Submod', $public['mods'][0]['name']);
    expect_same(['Stabil'], array_column($public['mods'][0]['channels'], 'name'));
    expect_same('1.1', $public['mods'][0]['channels'][0]['version']['version'], 'Neueste veröffentlichte, kein Entwurf');
    expect_same('AUBMP', $public['mods'][0]['channels'][0]['version']['base_folder']);
    expect_same(['1.1', '1.0'], $public['mods'][0]['channels'][0]['versions'], 'Alle veröffentlichten, neueste zuerst');
    expect_same([
        ['version' => '1.1', 'notes' => 'neu', 'published_at' => '2026-11-20 10:00:00', 'channel' => 'Stabil'],
        ['version' => '1.0', 'notes' => 'alt', 'published_at' => '2026-11-01 10:00:00', 'channel' => 'Stabil'],
    ], $public['mods'][0]['channels'][0]['history'], 'Hinweise je Version, neueste zuerst, ohne die neuere aus Test');

    $with_code = mod_catalog($pdo, ['abcd efgh jklm', 'FALSCH']);
    expect_same(['Stabil', 'Test'], array_column($with_code['mods'][0]['channels'], 'name'));
    expect_same('1.3-test', $with_code['mods'][0]['channels'][1]['version']['version'], 'Zurückgezogenes bleibt weg');
    expect_same(['FALSCH'], $with_code['unknown_codes']);

    expect_true(mod_published_version($pdo, 'SUB', '1.1', []) !== null);
    expect_same(null, mod_published_version($pdo, 'SUB', '1.2', []), 'Entwurf');
    expect_same(null, mod_published_version($pdo, 'SUB', '1.3-test', []), 'privat ohne Code');
    expect_same(null, mod_published_version($pdo, 'SUB', '1.3-test', ['FALSCH']));
    expect_true(mod_published_version($pdo, 'SUB', '1.3-test', ['FALSCH', 'ABCD-EFGH-JKLM']) !== null);
});

test_case('Mod-Download: Verlauf nimmt ältere Versionen anderer Kanäle mit', static function (): void {
    $pdo = mod_test_db();
    $add = $pdo->prepare("INSERT INTO mod_versions (channel_id, mod_id, version, notes, mod_hashes, status, published_at) VALUES (?, 'SUB', ?, ?, '', ?, ?)");
    $add->execute([2, '1.0.5', 'Testing dazwischen', 'published', '2026-11-10 10:00:00']);
    $add->execute([2, '1.0.6', 'nur Entwurf', 'draft', null]);
    $add->execute([2, '1.1', 'Kopie aus Test', 'published', '2026-11-19 10:00:00']);
    $add->execute([3, '1.0.5', 'doppelt in Leer', 'published', '2026-11-09 10:00:00']);
    $pdo->exec("INSERT INTO mod_versions (channel_id, mod_id, version, notes, mod_hashes, status, published_at) VALUES (9, 'ANDERE', '1.0.1', 'fremde Mod', '', 'published', '2026-11-05 10:00:00')");
    $pdo->exec("INSERT INTO mod_channels (id, mod_id, name, is_public) VALUES (9, 'ANDERE', 'Stabil', 0)");

    $history = mod_catalog($pdo, [])['mods'][0]['channels'][0]['history'];
    expect_same([['1.1', 'Stabil', 'neu'], ['1.0.5', 'Test', 'Testing dazwischen'], ['1.0', 'Stabil', 'alt']],
        array_map(static fn(array $h): array => [$h['version'], $h['channel'], $h['notes']], $history),
        'Eigene Fassung vor der Kopie, keine neuere, kein Entwurf, keine fremde Mod, jede Nummer einmal');

    $test = mod_catalog($pdo, ['ABCD-EFGH-JKLM'])['mods'][0]['channels'][1];
    expect_same(['1.3-test', '1.1', '1.0.5', '1.0'], array_column($test['history'], 'version'), 'Test sieht die älteren aus Stabil');
    expect_same('Stabil', $test['history'][3]['channel']);
    expect_same(['1.3-test', '1.1', '1.0.5'], $test['versions'], 'Herunterladbar bleibt nur der eigene Kanal');

    $many = array_map(static fn(int $n): array => ['version' => "0.$n", 'notes' => '', 'published_at' => '', 'channel' => 'Test'], range(1, 80));
    expect_same(MOD_HISTORY_LIMIT, count(mod_channel_history('Stabil', '9.0', $many)));
});

test_case('Mod-Download: privater Kanal über die Rolle', static function (): void {
    $pdo = mod_test_db();
    expect_same(['Stabil', 'Test'], array_column(mod_catalog($pdo, [], ['777'])['mods'][0]['channels'], 'name'));
    expect_same(['Stabil'], array_column(mod_catalog($pdo, [], ['778'])['mods'][0]['channels'], 'name'));
    expect_true(mod_published_version($pdo, 'SUB', '1.3-test', [], ['777']) !== null);
    expect_same(null, mod_published_version($pdo, 'SUB', '1.3-test', [], []));
    expect_same(null, mod_published_version($pdo, 'SUB', '1.3-test', [], ['778']));
    foreach ([777, "777' OR 1=1", '7 7 7', ''] as $bad) {
        expect_same(['Stabil'], array_column(mod_catalog($pdo, [], [$bad])['mods'][0]['channels'], 'name'), 'Rolle ' . json_encode($bad));
        expect_same(null, mod_published_version($pdo, 'SUB', '1.3-test', [], [$bad]));
    }
});

test_case('Mod-Download: cleanup löscht nur Dateien ohne Version und alte Uploads', static function (): void {
    $pdo = mod_test_db();
    $store = mod_test_store();
    try {
        $now = new DateTimeImmutable('2026-11-29 12:00:00', app_time_zone());
        $old = $now->modify('-2 days')->format('Y-m-d H:i:s');
        $fresh = $now->modify('-1 hour')->format('Y-m-d H:i:s');
        $files = ['1' => $old, '4' => $old, '9' => $old, '8' => $fresh];
        foreach ($files as $digit => $created) {
            $sha = str_repeat((string)$digit, 64);
            mkdir(dirname(mod_store_path($store, $sha)), 0775, true);
            file_put_contents(mod_store_path($store, $sha), 'x');
            $pdo->prepare('INSERT INTO mod_files VALUES (?, 1, ?)')->execute([$sha, $created]);
        }
        $stale = str_repeat('7', 64);
        mkdir(mod_upload_dir($store, $stale), 0775, true);
        file_put_contents(mod_upload_dir($store, $stale) . '/0', 'x');
        $pdo->prepare("INSERT INTO mod_uploads VALUES (?, 1, 4, '0', ?, ?)")->execute([$stale, $old, $now->modify('-8 days')->format('Y-m-d H:i:s')]);

        expect_same(1, cleanup_mod_store($pdo, $store, $now), 'Nur 999… hat keine Version und ist alt genug');
        expect_true(!is_file(mod_store_path($store, str_repeat('9', 64))));
        expect_true(is_file(mod_store_path($store, str_repeat('1', 64))));
        expect_true(is_file(mod_store_path($store, str_repeat('8', 64))), 'Frisch hochgeladen, Version kommt noch');
        expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM mod_uploads')->fetchColumn());
        expect_true(!is_dir(mod_upload_dir($store, $stale)));
    } finally {
        mod_test_remove($store);
    }
});

function expect_mod_error(int $status, callable $call, string $part = ''): void {
    try {
        $call();
    } catch (ModRequestError $e) {
        expect_same($status, $e->status, $e->getMessage());
        expect_true(str_contains($e->getMessage(), $part), "Fehlertext ohne \"$part\": {$e->getMessage()}");
        return;
    }
    throw new RuntimeException("Erwartet: Fehler $status");
}

test_case('Mod-Verwaltung: mehrere benannte Codes, einzeln gesperrt', static function (): void {
    $pdo = mod_test_db();
    $ben = mod_code_create($pdo, 2, ' Ben ');
    expect_true((bool)preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $ben));
    expect_same(['Anna', 'Ben'], $pdo->query('SELECT label FROM mod_channel_codes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    expect_true(!str_contains(json_encode($pdo->query('SELECT * FROM mod_channel_codes')->fetchAll()), $ben), 'Nur der Hash liegt in der Datenbank');

    $catalog = mod_catalog($pdo, [strtolower($ben)]);
    expect_same(['Stabil', 'Test'], array_column($catalog['mods'][0]['channels'], 'name'));
    $used = $pdo->query('SELECT label, last_used_at FROM mod_channel_codes ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
    expect_true($used['Ben'] !== null && $used['Anna'] === null, 'Nur der benutzte Code bekommt einen Zeitstempel');

    $pdo->exec("DELETE FROM mod_channel_codes WHERE label = 'Anna'");
    $catalog = mod_catalog($pdo, ['ABCD-EFGH-JKLM', $ben]);
    expect_same(['ABCD-EFGH-JKLM'], $catalog['unknown_codes'], 'Gesperrt heißt unbekannt');
    expect_true(mod_published_version($pdo, 'SUB', '1.3-test', ['ABCD-EFGH-JKLM']) === null);
    expect_true(mod_published_version($pdo, 'SUB', '1.3-test', [$ben]) !== null);

    expect_mod_error(400, static fn() => mod_code_create($pdo, 2, '   '), 'Namen');
    expect_mod_error(404, static fn() => mod_code_create($pdo, 99, 'Tim'));
});

test_case('Mod-Verwaltung: Befördern veröffentlicht dieselbe Version in einem zweiten Kanal', static function (): void {
    $pdo = mod_test_db();
    $sent = [];
    $post = static function (array $message) use (&$sent): ?string {
        $sent[] = $message;
        return null;
    };
    expect_same(null, mod_version_copy($pdo, 4, 1, $post));
    expect_same(1, count($sent), 'Stabil meldet sich bei Discord');
    $copy = $pdo->query("SELECT * FROM mod_versions WHERE channel_id = 1 AND version = '1.3-test'")->fetch();
    expect_same('published', $copy['status']);
    expect_same(str_repeat('4', 64), $copy['mod_hashes'], 'Dieselben Dateien, nichts neu hochgeladen');

    $public = mod_catalog($pdo, []);
    expect_same('1.3-test', $public['mods'][0]['channels'][0]['version']['version']);
    expect_true(mod_published_version($pdo, 'SUB', '1.3-test', []) !== null, 'Ohne Code über die öffentliche Kopie');
    $tester = mod_catalog($pdo, ['ABCD-EFGH-JKLM']);
    expect_same(['1.3-test', '1.3-test'], array_map(static fn(array $c): string => $c['version']['version'], $tester['mods'][0]['channels']), 'Tester sind schon aktuell');

    expect_mod_error(409, static fn() => mod_version_copy($pdo, 4, 1, $post), 'schon');
    expect_mod_error(409, static fn() => mod_version_copy($pdo, 3, 2, $post), 'veröffentlichte');
    expect_mod_error(400, static fn() => mod_version_copy($pdo, 4, 2, $post), 'anderen Kanal');
    $pdo->exec("INSERT INTO mod_channels (id, mod_id, name, is_public) VALUES (9, 'ANDERE', 'Stabil', 1)");
    expect_mod_error(400, static fn() => mod_version_copy($pdo, 4, 9, $post), 'derselben Mod');

    // Eine ältere Version würde im Katalog die neuere ablösen.
    $pdo->exec("INSERT INTO mod_versions (id, channel_id, mod_id, version, notes, mod_hashes, status, published_at) VALUES (7, 3, 'SUB', '1.0.5', 'alt', '', 'published', '2026-11-30 10:00:00')");
    expect_mod_error(409, static fn() => mod_version_copy($pdo, 7, 1, $post), 'neuer als 1.0.5');
    expect_same(0, (int)$pdo->query("SELECT COUNT(*) FROM mod_versions WHERE version = '1.0.5' AND channel_id = 1")->fetchColumn());

    // Hinweise gelten für die Version in beiden Kanälen.
    mod_version_set_notes($pdo, 4, 'Neu');
    expect_same(['Neu', 'Neu'], $pdo->query("SELECT notes FROM mod_versions WHERE version = '1.3-test' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
});

test_case('Mod-Verwaltung: Hinweise nachträglich ändern', static function (): void {
    $pdo = mod_test_db();
    mod_version_set_notes($pdo, 4, "  # Neu\n- Busbahnhof  ");
    $catalog = mod_catalog($pdo, ['ABCD-EFGH-JKLM']);
    expect_same("# Neu\n- Busbahnhof", $catalog['mods'][0]['channels'][1]['version']['notes']);
    expect_mod_error(400, static fn() => mod_version_set_notes($pdo, 4, str_repeat('x', 20001)), 'zu lang');
    expect_mod_error(404, static fn() => mod_version_set_notes($pdo, 99, 'x'));
});

test_case('Mod-Verwaltung: Kanäle anlegen und umbenennen', static function (): void {
    $pdo = mod_test_db();
    $id = mod_channel_create($pdo, 'SUB', ' Beta ');
    $row = $pdo->query("SELECT name, is_public FROM mod_channels WHERE id = $id")->fetch();
    expect_same(['name' => 'Beta', 'is_public' => 0], ['name' => $row['name'], 'is_public' => (int)$row['is_public']]);
    expect_mod_error(409, static fn() => mod_channel_create($pdo, 'SUB', 'beta'), 'gibt es schon');
    expect_mod_error(400, static fn() => mod_channel_create($pdo, 'SUB', '-x'));
    expect_mod_error(400, static fn() => mod_channel_create($pdo, '../x', 'Neu'));

    expect_mod_error(409, static fn() => mod_channel_update($pdo, ['channel_id' => 3, 'name' => 'Stabil']));
    mod_channel_update($pdo, ['channel_id' => 3, 'name' => 'Nightly', 'public' => true]);
    expect_same(['name' => 'Nightly', 'is_public' => 1], array_map(static fn($v) => is_numeric($v) ? (int)$v : $v,
        $pdo->query('SELECT name, is_public FROM mod_channels WHERE id = 3')->fetch()));
    mod_channel_update($pdo, ['channel_id' => 2, 'name' => 'Test']);
    expect_mod_error(400, static fn() => mod_channel_update($pdo, ['channel_id' => 2, 'discord_role_id' => '12']), '17 bis 20');
    expect_mod_error(404, static fn() => mod_channel_update($pdo, ['channel_id' => 99]));
});

test_case('Mod-Download: Discord meldet eine stabile Version nur beim ersten Veröffentlichen', static function (): void {
    $pdo = mod_test_db();
    $sent = [];
    $post = static function (array $message) use (&$sent): ?string {
        $sent[] = $message;
        return null;
    };
    $row = static fn(int $id): array => $pdo->query("SELECT status, discord_error FROM mod_versions WHERE id = $id")->fetch();

    expect_same(null, mod_publish_version($pdo, 3, $post), 'Entwurf 1.2 im Kanal Stabil');
    expect_same(1, count($sent));
    expect_same(['title' => 'Hypax Submod 1.2', 'description' => "**Changelog**\nEntwurf", 'color' => 13111342], $sent[0]['embeds'][0]);
    expect_same(['status' => 'published', 'discord_error' => null], $row(3));

    $pdo->exec("UPDATE mod_versions SET status = 'withdrawn' WHERE id = 3");
    expect_same(null, mod_publish_version($pdo, 3, $post));
    expect_same('published', $row(3)['status']);
    expect_same(1, count($sent), 'Nach Zurückziehen wieder veröffentlicht: keine zweite Meldung');

    $pdo->exec("INSERT INTO mod_versions (id, channel_id, mod_id, version, notes, status) VALUES (6, 2, 'SUB', '1.5-test', 'x', 'draft')");
    mod_publish_version($pdo, 6, $post);
    expect_same('published', $row(6)['status']);
    expect_same(1, count($sent), 'Der Testkanal geht nicht nach Discord');

    $pdo->exec("INSERT INTO mod_versions (id, channel_id, mod_id, version, notes, status) VALUES (7, 1, 'SUB', '1.6', 'y', 'draft')");
    $down = static fn(array $message): ?string => 'Discord antwortet 503';
    $log = tempnam(sys_get_temp_dir(), 'log');
    $previous = ini_set('error_log', $log);
    try {
        expect_same('Discord antwortet 503', mod_publish_version($pdo, 7, $down));
        expect_true(str_contains((string)file_get_contents($log), 'Discord-Meldung zu SUB 1.6 fehlgeschlagen: Discord antwortet 503'));
    } finally {
        ini_set('error_log', (string)$previous);
        unlink($log);
    }
    expect_same(['status' => 'published', 'discord_error' => 'Discord antwortet 503'], $row(7), 'Veröffentlicht trotz Fehler');
    expect_same(null, mod_announce_version($pdo, 7, $post), 'Erneut senden');
    expect_same(2, count($sent));
    expect_same(null, $row(7)['discord_error']);
    // Ohne Webhook kein stilles Nichts: der Fehler bleibt an der Version stehen.
    if (!defined('DISCORD_RELEASE_WEBHOOK')) define('DISCORD_RELEASE_WEBHOOK', '');
    if (DISCORD_RELEASE_WEBHOOK === '') expect_same('Auf dem Server ist kein DISCORD_RELEASE_WEBHOOK eingerichtet.', mod_discord_post([]));

    $long = mod_announcement('A', '1', str_repeat('ä', 5000));
    expect_true(mb_strlen($long['embeds'][0]['description']) <= 4096, 'Discord nimmt höchstens 4096 Zeichen');
});

test_case('Mod-Download: Abschnitte der Versionshinweise werden Felder im Discord-Embed', static function (): void {
    $notes = "Kurz vorweg.\n\n**Wache 2 neu gebaut**\nDurchfahrtswache mit **Hof**.\n\n## Fahrzeuge\n- 1-HLF-2 neu\n* GW-L 1:2\n## Leer";
    $embed = mod_announcement('Auenburg+', '0.3.0', $notes)['embeds'][0];
    expect_same('Kurz vorweg.', $embed['description']);
    expect_same([
        ['name' => 'Wache 2 neu gebaut', 'value' => 'Durchfahrtswache mit **Hof**.'],
        ['name' => 'Fahrzeuge', 'value' => "• 1-HLF-2 neu\n• GW-L 1:2"],
        ['name' => 'Leer', 'value' => "\u{200B}"],
    ], $embed['fields']);

    $plain = mod_announcement('A', '1', "Neuer AB-AS\n#5 behoben")['embeds'][0];
    expect_same("**Changelog**\nNeuer AB-AS\n#5 behoben", $plain['description'], 'Ohne Abschnitte wie bisher');
    expect_true(!isset($plain['fields']));

    $long = "# Viel\n" . str_repeat("- " . str_repeat('x', 60) . "\n", 40);
    $fields = mod_announcement('A', '1', $long)['embeds'][0]['fields'];
    expect_same(['Viel', "\u{200B}", "\u{200B}"], array_column($fields, 'name'), 'Lange Abschnitte laufen in weiteren Feldern weiter');
    foreach ($fields as $f) expect_true(mb_strlen($f['value']) <= 1024);

    $huge = mod_announcement('A', '1', str_repeat("# T\n" . str_repeat("- " . str_repeat('y', 300) . "\n", 10), 20))['embeds'][0];
    $total = mb_strlen($huge['title']) + array_sum(array_map(static fn($f) => mb_strlen($f['name']) + mb_strlen($f['value']), $huge['fields']));
    expect_true($total <= 6000 && count($huge['fields']) <= 25, 'Discord nimmt höchstens 6000 Zeichen und 25 Felder');
});

test_case('Mod-Download: Bekannte Abschnitte bekommen ihr Server-Emoji', static function (): void {
    $fields = mod_announcement('Auenburg+', '0.2.4', "## Neu\n- A\n**Behoben:**\n- B\n# Neue Wachen\n- C\n## Fahrzeuge\n- D\n## Hinweise\n- E")['embeds'][0]['fields'];
    $names = array_column($fields, 'name');
    expect_true((bool)preg_match('/^<:aub_neu:\w+> Neu$/', $names[0]));
    expect_true((bool)preg_match('/^<:aub_behoben:\w+> Behoben:$/', $names[1]), 'Satzzeichen hinter dem Wort stören nicht');
    expect_true(str_starts_with($names[2], '<:aub_neu:'), 'Das erste Wort zählt');
    expect_same('Fahrzeuge', $names[3], 'Unbekannte Abschnitte bleiben ohne Emoji');
    expect_true(str_starts_with($names[4], '<:aub_hinweis:'));
});

test_case('Monitor-Weiterleitung schickt nur den Pfad ohne Schrägstrich', static function (): void {
    expect_same('/monitor?wache=1', monitor_redirect_target('/monitor/?wache=1'));
    expect_same('/sub/monitor', monitor_redirect_target('/sub/monitor/'));
    // Zwei Schrägstriche am Anfang wären für den Browser ein fremder Host.
    expect_same('/monitor', monitor_redirect_target('//monitor/'));
    expect_same('/evil.com/monitor', monitor_redirect_target('/\\evil.com/monitor/'));
    expect_same(null, monitor_redirect_target('/backend/monitor.php'));
});

$failed = 0;
test_case('Alarmierung erbt den Spieler des Einsatzes', static function (): void {
    expect_same(['player_id' => 7, 'adopt' => false], assign_player_choice(null, 7));
    expect_same(['player_id' => 7, 'adopt' => false], assign_player_choice('', '7'));
    expect_same(['player_id' => 3, 'adopt' => false], assign_player_choice(3, 7));
    expect_same(['player_id' => 3, 'adopt' => true], assign_player_choice(3, null));
    expect_same(['player_id' => null, 'adopt' => false], assign_player_choice(null, null));
    expect_same(['player_id' => null, 'adopt' => false], assign_player_choice(0, 0));
});

$discord_cfg = ['client_id' => '111', 'client_secret' => 'GEHEIM', 'bot_token' => 'BOTGEHEIM', 'guild_id' => '222',
    'hub_role_id' => '333', 'redirect_uri' => 'https://x.test/backend/discord.php/callback', 'admin_role_id' => '', 'admin_user_ids' => []];
$discord_fake = static fn(array $replies, ?array &$calls = null) => function (string $m, string $u, array $h, ?string $b) use (&$replies, &$calls) {
    $calls[] = [$m, $u, $h, $b];
    return array_shift($replies);
};

test_case('Discord: Scopes je nach Beitritt', static function () use ($discord_cfg): void {
    $cfg = $discord_cfg;
    $plain = discord_authorize_url($cfg, str_repeat('a', 64), false);
    expect_true(str_contains($plain, 'scope=identify&') || str_ends_with($plain, 'scope=identify'));
    expect_true(!str_contains($plain, 'guilds.join'));
    expect_true(str_contains(discord_authorize_url($cfg, str_repeat('a', 64), true), 'scope=identify+guilds.join'));
    expect_true(str_contains($plain, 'redirect_uri=' . rawurlencode($cfg['redirect_uri'])));
    expect_true(!str_contains($plain, 'GEHEIM'));
    expect_true(!str_contains($plain, 'prompt='));
});

test_case('Discord: Rollen per Bot', static function () use ($discord_cfg, $discord_fake): void {
    $cfg = $discord_cfg;
    $fake = $discord_fake;
    expect_same(['9', '8'], discord_member_roles($cfg, '5', $fake([['status' => 200, 'body' => ['roles' => ['9', '8']], 'error' => null]])));
    expect_same([], discord_member_roles($cfg, '5', $fake([['status' => 404, 'body' => ['code' => 10007], 'error' => null]])), 'Kein Mitglied');
    expect_same(null, discord_member_roles($cfg, '5', $fake([['status' => 0, 'body' => null, 'error' => 'timeout']])));
});

test_case('Discord: Beitritt nimmt die Hub-Rolle mit, Fehler ohne Geheimnis', static function () use ($discord_cfg): void {
    $cfg = $discord_cfg;
    $calls = [];
    $http = function (string $m, string $u, array $h, ?string $b) use (&$calls) { $calls[] = [$m, $u, $h, $b]; return ['status' => 500, 'body' => ['message' => 'x'], 'error' => null]; };
    $error = discord_join_guild($cfg, '5', 'USERTOKEN', $http);
    expect_same('PUT', $calls[0][0]);
    expect_same(['access_token' => 'USERTOKEN', 'roles' => ['333']], json_decode($calls[0][3], true));
    expect_true(in_array('Authorization: Bot BOTGEHEIM', $calls[0][2], true));
    expect_true($error !== null && !str_contains($error, 'BOTGEHEIM') && !str_contains($error, 'USERTOKEN'));
});

test_case('Discord: Ohne Hub-Rolle kein roles, Rolle setzen toleriert 404', static function () use ($discord_cfg): void {
    $cfg = $discord_cfg;
    $calls = [];
    $http = function (string $m, string $u, array $h, ?string $b) use (&$calls) { $calls[] = [$m, $u, $h, $b]; return ['status' => 204, 'body' => null, 'error' => null]; };
    $none = ['hub_role_id' => ''] + $cfg;
    expect_same(null, discord_join_guild($none, '5', 'T', $http));
    expect_same(['access_token' => 'T'], json_decode($calls[0][3], true));
    $calls = [];
    expect_same(null, discord_set_hub_role($none, '5', true, $http));
    expect_same([], $calls, 'Ohne Rolle kein Aufruf');
    expect_same(null, discord_set_hub_role($cfg, '5', false, $http));
    expect_same('DELETE', $calls[0][0]);
    expect_true(str_ends_with($calls[0][1], '/guilds/222/members/5/roles/333'));
    $missing = fn() => ['status' => 404, 'body' => ['code' => 10007], 'error' => null];
    expect_same(null, discord_set_hub_role($cfg, '5', true, $missing));
});

test_case('Discord: Rollen-PUT schickt einen leeren Body statt null', static function () use ($discord_cfg): void {
    $calls = [];
    $http = function (string $m, string $u, array $h, ?string $b) use (&$calls) { $calls[] = [$m, $u, $h, $b]; return ['status' => 204, 'body' => null, 'error' => null]; };
    discord_set_hub_role($discord_cfg, '5', true, $http);
    expect_same('PUT', $calls[0][0]);
    expect_same('', $calls[0][3]);
});

test_case('Discord: Code-Tausch und Nutzer', static function () use ($discord_cfg, $discord_fake): void {
    $cfg = $discord_cfg;
    $calls = [];
    $token = discord_exchange_code($cfg, 'CODE', $discord_fake([['status' => 200, 'body' => ['access_token' => 'AT'], 'error' => null]], $calls));
    expect_same('AT', $token);
    parse_str((string)$calls[0][3], $form);
    expect_same('authorization_code', $form['grant_type']);
    expect_same('CODE', $form['code']);
    expect_same(null, discord_exchange_code($cfg, 'X', $discord_fake([['status' => 400, 'body' => null, 'error' => null]])));
    expect_same(['id' => '7', 'name' => 'Anna'], discord_current_user('AT', $discord_fake([['status' => 200, 'body' => ['id' => '7', 'username' => 'u', 'global_name' => 'Anna'], 'error' => null]])));
    expect_same(['id' => '7', 'name' => 'u'], discord_current_user('AT', $discord_fake([['status' => 200, 'body' => ['id' => '7', 'username' => 'u', 'global_name' => null], 'error' => null]])));
    expect_same(null, discord_current_user('AT', $discord_fake([['status' => 401, 'body' => null, 'error' => null]])));
});

function hub_test_db(): PDO {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE hub_login_requests (state TEXT PRIMARY KEY, port INT, hub_state TEXT, join_guild INT, code_hash TEXT UNIQUE, discord_id TEXT, expires_at TEXT)');
    $pdo->exec('CREATE TABLE hub_logins (token_hash TEXT PRIMARY KEY, discord_id TEXT, created_at TEXT, expires_at TEXT, last_used_at TEXT)');
    $pdo->exec('CREATE TABLE discord_users (discord_id TEXT PRIMARY KEY, name TEXT, roles TEXT, roles_checked_at TEXT)');
    $pdo->exec('CREATE TABLE admin_sessions (token_hash TEXT PRIMARY KEY, discord_id TEXT, created_at TEXT, expires_at TEXT)');
    return $pdo;
}

function hub_test_reply(int $status, ?array $body = null): array {
    return ['status' => $status, 'body' => $body, 'error' => null];
}

// Legt eine Anfrage an und gibt den state zurück.
function hub_test_request(PDO $pdo, array $cfg, int $now, string $join = '0'): string {
    $result = hub_login_start($pdo, $cfg, ['port' => '51234', 'hub_state' => str_repeat('ab', 16), 'join' => $join], $now);
    parse_str((string)parse_url($result['redirect'], PHP_URL_QUERY), $query);
    return $query['state'];
}

test_case('Hub-Login: Start prüft Port und hub_state', static function () use ($discord_cfg): void {
    $pdo = hub_test_db();
    $hub_state = str_repeat('ab', 16);
    foreach ([['port' => '80'], ['port' => '70000'], ['port' => 'abc'], ['hub_state' => str_repeat('zz', 16)], ['hub_state' => 'abab']] as $bad) {
        $result = hub_login_start($pdo, $discord_cfg, $bad + ['port' => '51234', 'hub_state' => $hub_state], 1000);
        expect_same(400, $result['status'], json_encode($bad));
    }
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM hub_login_requests')->fetchColumn());
    $result = hub_login_start($pdo, $discord_cfg, ['port' => '51234', 'hub_state' => $hub_state, 'join' => '1'], 1000);
    expect_true(str_starts_with($result['redirect'], 'https://discord.com/oauth2/authorize?'));
    expect_true(str_contains($result['redirect'], 'guilds.join'));
    $rows = $pdo->query('SELECT * FROM hub_login_requests')->fetchAll();
    expect_same(1, count($rows));
    expect_same(gmdate('Y-m-d H:i:s', 1600), $rows[0]['expires_at']);
    expect_same(1, (int)$rows[0]['join_guild']);
    $none = hub_login_start($pdo, ['client_id' => ''] + $discord_cfg, ['port' => '51234', 'hub_state' => $hub_state], 1000);
    expect_same(['status' => 503, 'error' => 'Die Discord-Anmeldung ist auf diesem Server nicht eingerichtet.'], $none);
});

test_case('Hub-Login: Callback mit Abbruch', static function () use ($discord_cfg): void {
    $pdo = hub_test_db();
    $state = hub_test_request($pdo, $discord_cfg, 1000);
    $result = hub_login_callback($pdo, $discord_cfg, ['error' => 'access_denied', 'state' => $state], 1010);
    expect_same(['redirect' => 'http://127.0.0.1:51234/callback?hub_state=' . str_repeat('ab', 16) . '&error=denied'], $result);
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM hub_login_requests')->fetchColumn());
    $other = hub_test_request($pdo, $discord_cfg, 1000);
    expect_same(['redirect' => 'http://127.0.0.1:51234/callback?hub_state=' . str_repeat('ab', 16) . '&error=failed'], hub_login_callback($pdo, $discord_cfg, ['error' => 'invalid_scope', 'state' => $other], 1010));
    $expired = 'Diese Anmeldung ist abgelaufen. Bitte im Hub oder in der Zentrale neu starten.';
    expect_same(['status' => 400, 'error' => $expired], hub_login_callback($pdo, $discord_cfg, ['error' => 'access_denied', 'state' => $state], 1010));
    expect_same(['status' => 400, 'error' => $expired], hub_login_callback($pdo, $discord_cfg, ['code' => 'x', 'state' => 'unbekannt'], 1010));
    $late = hub_test_request($pdo, $discord_cfg, 1000);
    expect_same(['status' => 400, 'error' => $expired], hub_login_callback($pdo, $discord_cfg, ['code' => 'x', 'state' => $late], 1601));
});

test_case('Hub-Login: Callback mit Beitritt', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $state = hub_test_request($pdo, $discord_cfg, 1000, '1');
    $calls = [];
    $http = $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '42', 'username' => 'u', 'global_name' => 'Anna']),
        hub_test_reply(201),
        hub_test_reply(204),
        hub_test_reply(200, ['roles' => ['777']]),
    ], $calls);
    $result = hub_login_callback($pdo, $discord_cfg, ['code' => 'DC', 'state' => $state], 1010, $http);
    expect_same('PUT', $calls[2][0], 'Beitritt');
    expect_same('PUT', $calls[3][0], 'Hub-Rolle auch nach dem Beitritt');
    expect_same('GET', $calls[4][0], 'Rollen');
    expect_true((bool)preg_match('#^http://127\.0\.0\.1:51234/callback\?hub_state=' . str_repeat('ab', 16) . '&code=([0-9a-f]{64})$#', $result['redirect'], $m), $result['redirect'] ?? '');
    $user = $pdo->query('SELECT * FROM discord_users')->fetch();
    expect_same('Anna', $user['name']);
    expect_same(['777'], json_decode($user['roles'], true));
    expect_same(gmdate('Y-m-d H:i:s', 1010), $user['roles_checked_at']);
    $row = $pdo->query('SELECT * FROM hub_login_requests')->fetch();
    expect_same(hash('sha256', $m[1]), $row['code_hash']);
    expect_same('42', $row['discord_id']);
    expect_same(gmdate('Y-m-d H:i:s', 1130), $row['expires_at']);
    expect_true(!str_contains(json_encode($pdo->query('SELECT * FROM hub_login_requests')->fetchAll()), $m[1]), 'Kein Klartext-Code');
    $again = hub_login_callback($pdo, $discord_cfg, ['code' => 'DC', 'state' => $state], 1011, $http);
    expect_same(400, $again['status'], 'state nur einmal');
});

test_case('Hub-Login: schon Mitglied, Beitritt bekommt die Hub-Rolle trotzdem', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $state = hub_test_request($pdo, $discord_cfg, 1000, '1');
    $calls = [];
    $http = $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '42', 'username' => 'u']),
        hub_test_reply(204),
        hub_test_reply(204),
        hub_test_reply(200, ['roles' => ['333']]),
    ], $calls);
    hub_login_callback($pdo, $discord_cfg, ['code' => 'DC', 'state' => $state], 1010, $http);
    expect_same('PUT', $calls[3][0]);
    expect_true(str_ends_with($calls[3][1], '/members/42/roles/333'));
});

test_case('Hub-Login: ohne Beitritt, nicht auf dem Server', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $state = hub_test_request($pdo, $discord_cfg, 1000);
    $calls = [];
    $http = $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '42', 'username' => 'u']),
        hub_test_reply(404, ['code' => 10007]),
        hub_test_reply(404, ['code' => 10007]),
    ], $calls);
    $result = hub_login_callback($pdo, $discord_cfg, ['code' => 'DC', 'state' => $state], 1010, $http);
    expect_true(isset($result['redirect']) && str_contains($result['redirect'], '&code='));
    expect_same('PUT', $calls[2][0]);
    expect_true(str_ends_with($calls[2][1], '/roles/333'));
    expect_same([], json_decode($pdo->query('SELECT roles FROM discord_users')->fetchColumn(), true));
});

test_case('Hub-Login: Discord-Fehler beim Token-Tausch', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $state = hub_test_request($pdo, $discord_cfg, 1000);
    $http = $discord_fake([hub_test_reply(400)]);
    $result = hub_login_callback($pdo, $discord_cfg, ['code' => 'DC', 'state' => $state], 1010, $http);
    expect_same(['redirect' => 'http://127.0.0.1:51234/callback?hub_state=' . str_repeat('ab', 16) . '&error=failed'], $result);
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM hub_login_requests')->fetchColumn());
});

// Gibt einen Code zurück, der zu discord_id $id gehört.
function hub_test_code(PDO $pdo, array $cfg, callable $fake, int $now, string $id = '42'): string {
    $state = hub_test_request($pdo, $cfg, $now);
    $http = $fake([hub_test_reply(200, ['access_token' => 'AT']), hub_test_reply(200, ['id' => $id, 'username' => 'u', 'global_name' => 'Anna']),
        hub_test_reply(204), hub_test_reply(200, ['roles' => []])]);
    $result = hub_login_callback($pdo, $cfg, ['code' => 'DC', 'state' => $state], $now, $http);
    preg_match('/code=([0-9a-f]{64})/', $result['redirect'], $m);
    return $m[1];
}

test_case('Hub-Login: Code nur einmal und nur 2 Minuten', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $code = hub_test_code($pdo, $discord_cfg, $discord_fake, 1000);
    $login = hub_login_redeem($pdo, $code, 1050);
    expect_same('Anna', $login['name']);
    expect_true((bool)preg_match('/^[0-9a-f]{64}$/', $login['token']));
    expect_same(null, hub_login_redeem($pdo, $code, 1051), 'zweites Mal');
    expect_same(hash('sha256', $login['token']), $pdo->query('SELECT token_hash FROM hub_logins')->fetchColumn());
    expect_same(gmdate('Y-m-d H:i:s', 1050 + HUB_LOGIN_TOKEN_SECONDS), $pdo->query('SELECT expires_at FROM hub_logins')->fetchColumn());
    expect_same(['discord_id' => '42', 'name' => 'Anna'], hub_login_user($pdo, $login['token'], 2000));
    expect_same(gmdate('Y-m-d H:i:s', 2000), $pdo->query('SELECT last_used_at FROM hub_logins')->fetchColumn());
    expect_same(null, hub_login_user($pdo, $login['token'], 1050 + HUB_LOGIN_TOKEN_SECONDS + 1));
    expect_same(null, hub_login_user($pdo, 'unbekannt', 2000));
    $late = hub_test_code($pdo, $discord_cfg, $discord_fake, 3000);
    expect_same(null, hub_login_redeem($pdo, $late, 3000 + 121));
});

test_case('Hub-Login: Abmelden nimmt die Rolle erst mit dem letzten Token', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $first = hub_login_redeem($pdo, hub_test_code($pdo, $discord_cfg, $discord_fake, 1000), 1001);
    $second = hub_login_redeem($pdo, hub_test_code($pdo, $discord_cfg, $discord_fake, 1002), 1003);
    $calls = [];
    $http = $discord_fake([hub_test_reply(204), hub_test_reply(204)], $calls);
    hub_login_logout($pdo, $discord_cfg, $first['token'], $http);
    expect_same([], $calls, 'Zweites Token ist noch da');
    hub_login_logout($pdo, $discord_cfg, $second['token'], $http);
    expect_same(1, count($calls));
    expect_same('DELETE', $calls[0][0]);
    expect_true(str_ends_with($calls[0][1], '/members/42/roles/333'));
    hub_login_logout($pdo, $discord_cfg, 'unbekannt', $http);
    expect_same(1, count($calls), 'Unbekanntes Token ruft Discord nicht an');
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM hub_logins')->fetchColumn());
});

test_case('Hub-Login: cleanup', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $at = static fn(int $t): string => gmdate('Y-m-d H:i:s', $t);
    $pdo->exec("INSERT INTO hub_login_requests (state, port, hub_state, join_guild, expires_at) VALUES ('alt', 1, 'x', 0, '" . $at(900) . "'), ('neu', 1, 'x', 0, '" . $at(1100) . "')");
    $pdo->exec("INSERT INTO hub_login_requests (state, port, hub_state, join_guild, discord_id, expires_at) VALUES ('wartet', 1, 'x', 0, '3', '" . $at(1100) . "')");
    $pdo->exec("INSERT INTO hub_logins VALUES ('t1', '1', '" . $at(0) . "', '" . $at(900) . "', NULL), ('t2', '2', '" . $at(0) . "', '" . $at(1100) . "', NULL)");
    $pdo->exec("INSERT INTO admin_sessions VALUES ('s4', '4', '" . $at(0) . "', '" . $at(1100) . "'), ('s5', '5', '" . $at(0) . "', '" . $at(900) . "')");
    foreach (['1', '2', '3', '4', '5'] as $id) $pdo->exec("INSERT INTO discord_users VALUES ('$id', 'n$id', '[]', NULL)");
    $removed = delete_expired_hub_logins($pdo, 1000);
    expect_same(['neu', 'wartet'], $pdo->query('SELECT state FROM hub_login_requests ORDER BY state')->fetchAll(PDO::FETCH_COLUMN));
    expect_same(['t2'], $pdo->query('SELECT token_hash FROM hub_logins')->fetchAll(PDO::FETCH_COLUMN));
    expect_same(['s4'], $pdo->query('SELECT token_hash FROM admin_sessions')->fetchAll(PDO::FETCH_COLUMN));
    expect_same(['2', '3', '4'], $pdo->query('SELECT discord_id FROM discord_users ORDER BY discord_id')->fetchAll(PDO::FETCH_COLUMN), '3 wartet noch auf den Code, 4 ist in der Zentrale');
    expect_same(['requests' => 1, 'logins' => 1, 'admin_sessions' => 1, 'users' => 2], $removed);
});

// ---------------------------------------------------------------- Zentrale mit Discord

function admin_test_login(PDO $pdo, array $cfg, callable $http, int $now = 1000): array {
    $start = admin_login_start($pdo, $cfg, $now);
    return hub_login_callback($pdo, $cfg, ['code' => 'DC', 'state' => $start['state']], $now + 10, $http, $start['state']);
}

test_case('Zentrale-Login: Start nur, wenn Betreiber eingerichtet sind', static function () use ($discord_cfg): void {
    $pdo = hub_test_db();
    expect_same(503, admin_login_start($pdo, $discord_cfg, 1000)['status'] ?? null);
    $result = admin_login_start($pdo, ['admin_role_id' => '999'] + $discord_cfg, 1000);
    expect_true(str_contains($result['redirect'], 'scope=identify&'), 'Nur identify, kein Beitritt');
    $row = $pdo->query('SELECT * FROM hub_login_requests')->fetch();
    expect_same(0, (int)$row['port']);
});

test_case('Zentrale-Login: feste ID bekommt eine Sitzung, keine Hub-Rolle', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $cfg = ['admin_user_ids' => ['42']] + $discord_cfg;
    $calls = [];
    $result = admin_test_login($pdo, $cfg, $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '42', 'global_name' => 'Anna']),
        hub_test_reply(404),
    ], $calls));
    expect_same('', $result['admin']);
    expect_true(hub_login_hex_valid($result['session'] ?? null, 64));
    expect_same(3, count($calls), 'Kein Beitritt und keine Hub-Rolle');
    $row = $pdo->query('SELECT * FROM admin_sessions')->fetch();
    expect_same(hash('sha256', $result['session']), $row['token_hash']);
    expect_same(gmdate('Y-m-d H:i:s', 1010 + ADMIN_SESSION_SECONDS), $row['expires_at']);
    expect_same(['discord_id' => '42', 'name' => 'Anna'], admin_session_user($pdo, $result['session'], 1020));
    expect_same(null, admin_session_user($pdo, $result['session'], 1011 + ADMIN_SESSION_SECONDS), 'abgelaufen');
});

test_case('Zentrale-Login: ohne Rolle kein Zugang, Abbruch ohne Fehler', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $cfg = ['admin_role_id' => '999'] + $discord_cfg;
    $result = admin_test_login($pdo, $cfg, $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '42', 'username' => 'mirco']),
        hub_test_reply(200, ['roles' => ['777']]),
    ]));
    expect_same(['admin' => 'denied'], $result);
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM admin_sessions')->fetchColumn());

    $with_role = admin_test_login($pdo, $cfg, $discord_fake([
        hub_test_reply(200, ['access_token' => 'AT']),
        hub_test_reply(200, ['id' => '43', 'username' => 'hypax']),
        hub_test_reply(200, ['roles' => ['777', '999']]),
    ]));
    expect_same('', $with_role['admin']);

    $start = admin_login_start($pdo, $cfg, 1000);
    expect_true(str_contains($start['redirect'], 'state=' . $start['state']));
    expect_same(['admin' => ''], hub_login_callback($pdo, $cfg, ['error' => 'access_denied', 'state' => $start['state']], 1010, 'discord_request', $start['state']));
    $start = admin_login_start($pdo, $cfg, 1000);
    expect_same(['admin' => 'failed'], hub_login_callback($pdo, $cfg, ['code' => 'DC', 'state' => $start['state']], 1010, $discord_fake([hub_test_reply(500)]), $start['state']));
});

test_case('Zentrale-Login: fremder Browser bekommt keine Sitzung', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $cfg = ['admin_user_ids' => ['42']] + $discord_cfg;
    admin_login_start($pdo, $cfg, 1000);
    $calls = [];
    foreach ([null, str_repeat('f', 64)] as $cookie) {
        $again = admin_login_start($pdo, $cfg, 1000);
        expect_same(['admin' => 'failed'], hub_login_callback($pdo, $cfg, ['code' => 'DC', 'state' => $again['state']], 1010, $discord_fake([], $calls), $cookie));
    }
    expect_same(0, count($calls), 'Ohne passendes Cookie fragt der Server Discord gar nicht');
    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM admin_sessions')->fetchColumn());
    expect_same(1, (int)$pdo->query('SELECT COUNT(*) FROM hub_login_requests')->fetchColumn(), 'Nur die erste Anfrage ist noch offen');
});

test_case('Betreiber per Discord: Cookie oder Hub-Token, Rolle wird nachgeprüft', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $cfg = ['admin_role_id' => '999'] + $discord_cfg;
    $now = 100000;
    $at = static fn(int $t): string => gmdate('Y-m-d H:i:s', $t);
    $pdo->prepare("INSERT INTO discord_users VALUES ('42', 'Anna', '[\"999\"]', ?)")->execute([$at($now - 60)]);
    $session = str_repeat('a', 64);
    $hub = str_repeat('b', 64);
    $pdo->prepare('INSERT INTO admin_sessions VALUES (?, ?, ?, ?)')->execute([hash('sha256', $session), '42', $at($now), $at($now + 3600)]);
    $pdo->prepare('INSERT INTO hub_logins VALUES (?, ?, ?, ?, NULL)')->execute([hash('sha256', $hub), '42', $at($now), $at($now + 3600)]);
    $none = $discord_fake([]);

    expect_same(['user' => null, 'sent' => false], operator_discord_user($pdo, $cfg, [], [], $now, $none));
    expect_same('Anna', operator_discord_user($pdo, $cfg, [], [ADMIN_COOKIE => $session], $now, $none)['user']['name'] ?? null);
    expect_same('Anna', operator_discord_user($pdo, $cfg, ['HTTP_X_HUB_LOGIN' => $hub], [], $now, $none)['user']['name'] ?? null);
    expect_same(['user' => null, 'sent' => true], operator_discord_user($pdo, $cfg, [], [ADMIN_COOKIE => str_repeat('c', 64)], $now, $none));
    expect_same(['user' => null, 'sent' => true], operator_discord_user($pdo, $discord_cfg, [], [ADMIN_COOKIE => $session], $now, $none), 'Ohne Betreiber-Einstellung zählt Discord nicht');

    // Nach 11 Minuten fragt der Server neu; ohne die Rolle ist der Zugang weg.
    $later = $now + 660;
    $calls = [];
    expect_same(null, operator_discord_user($pdo, $cfg, [], [ADMIN_COOKIE => $session], $later, $discord_fake([hub_test_reply(200, ['roles' => ['777']])], $calls))['user']);
    expect_same(1, count($calls));
    expect_same('Anna', operator_discord_user($pdo, ['admin_user_ids' => ['42']] + $cfg, [], [ADMIN_COOKIE => $session], $later, $none)['user']['name'] ?? null, 'Feste ID ohne Rolle');

    // Das Hub-Token zählt nur, wo die Aktion es erlaubt.
    $pdo->prepare('UPDATE discord_users SET roles = ?, roles_checked_at = ?')->execute(['["999"]', $at($now - 60)]);
    expect_same(['user' => null, 'sent' => false], operator_discord_user($pdo, $cfg, operator_request_server(['HTTP_X_HUB_LOGIN' => $hub], false), [], $now, $none));
    expect_same('Anna', operator_discord_user($pdo, $cfg, operator_request_server(['HTTP_X_HUB_LOGIN' => $hub], true), [], $now, $none)['user']['name'] ?? null);

    // Antwortet Discord nicht, hält die Betreiber-Rolle eine Stunde, nicht einen Tag.
    $down = $discord_fake([hub_test_reply(500), hub_test_reply(500)]);
    $pdo->prepare('UPDATE discord_users SET roles_checked_at = ?')->execute([$at($now - 3000)]);
    expect_same('Anna', operator_discord_user($pdo, $cfg, [], [ADMIN_COOKIE => $session], $now, $down)['user']['name'] ?? null);
    $pdo->prepare('UPDATE discord_users SET roles_checked_at = ?')->execute([$at($now - 4000)]);
    expect_same(null, operator_discord_user($pdo, $cfg, [], [ADMIN_COOKIE => $session], $now, $down)['user']);
});

test_case('Hub-Login: Rollen-Zwischenstand', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $now = 100000;
    $set = static function (int $age) use ($pdo, $now): void {
        $pdo->exec('DELETE FROM discord_users');
        $pdo->prepare("INSERT INTO discord_users VALUES ('42', 'Anna', '[\"111\"]', ?)")->execute([gmdate('Y-m-d H:i:s', $now - $age)]);
    };
    $set(300);
    $calls = [];
    expect_same(['111'], hub_login_roles($pdo, $discord_cfg, '42', $now, $discord_fake([], $calls)));
    expect_same(0, count($calls), '5 Minuten alt, keine Abfrage');
    $set(660);
    expect_same(['777'], hub_login_roles($pdo, $discord_cfg, '42', $now, $discord_fake([hub_test_reply(200, ['roles' => ['777']])])));
    $row = $pdo->query('SELECT * FROM discord_users')->fetch();
    expect_same(['777'], json_decode($row['roles'], true));
    expect_same(gmdate('Y-m-d H:i:s', $now), $row['roles_checked_at']);
    $set(7200);
    expect_same(['111'], hub_login_roles($pdo, $discord_cfg, '42', $now, $discord_fake([hub_test_reply(500)])), '2 Stunden, alter Stand');
    $set(90000);
    expect_same([], hub_login_roles($pdo, $discord_cfg, '42', $now, $discord_fake([hub_test_reply(500)])), '25 Stunden, leer');
    $set(660);
    expect_same([], hub_login_roles($pdo, $discord_cfg, '42', $now, $discord_fake([hub_test_reply(404)])), 'Nicht mehr auf dem Server');
});

test_case('Mod-Download: Login im Katalog', static function () use ($discord_cfg, $discord_fake): void {
    $pdo = hub_test_db();
    $none = ['name' => null, 'roles' => [], 'sent' => false];
    expect_same($none, mod_login_lookup($pdo, $discord_cfg, null, 1000));
    expect_same(['name' => null, 'roles' => [], 'sent' => true], mod_login_lookup($pdo, $discord_cfg, str_repeat('a', 64), 1000), 'unbekanntes Token');
    expect_same(['name' => null, 'roles' => [], 'sent' => true], mod_login_lookup($pdo, $discord_cfg, 'kein-hex', 1000));
    $token = str_repeat('b', 64);
    $pdo->exec("INSERT INTO hub_logins VALUES ('" . hash('sha256', $token) . "', '42', '" . gmdate('Y-m-d H:i:s', 0) . "', '" . gmdate('Y-m-d H:i:s', 5000) . "', NULL)");
    $pdo->exec("INSERT INTO discord_users VALUES ('42', 'Anna', '[\"777\"]', '" . gmdate('Y-m-d H:i:s', 900) . "')");
    expect_same(['name' => 'Anna', 'roles' => ['777'], 'sent' => true], mod_login_lookup($pdo, $discord_cfg, $token, 1000));
});

test_case('Statistik übernimmt Sitzungen, Einsätze und Alarme vor dem Aufräumen', static function (): void {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    foreach ([
        'CREATE TABLE mods (mod_id TEXT PRIMARY KEY, name TEXT)',
        'CREATE TABLE sessions (id INTEGER PRIMARY KEY, mod_id TEXT, created_at TEXT, last_activity_at TEXT)',
        'CREATE TABLE players (id INTEGER PRIMARY KEY, session_id INT, player_uid TEXT, name TEXT)',
        'CREATE TABLE events (id INTEGER PRIMARY KEY, session_id INT, name TEXT, status TEXT, created_by TEXT, created_at TEXT, updated_at TEXT)',
        'CREATE TABLE alarm_history (id INTEGER PRIMARY KEY, session_id INT, event_id INT, game_vehicle_id TEXT, created_at TEXT)',
        'CREATE TABLE stat_sessions (session_id INTEGER PRIMARY KEY, mod_id TEXT, started_at TEXT, last_activity_at TEXT, players INT NOT NULL DEFAULT 0)',
        'CREATE TABLE stat_events (event_id INTEGER PRIMARY KEY, session_id INT, name TEXT, created_at TEXT, duration_s INT)',
        'CREATE TABLE stat_alarms (alarm_id INTEGER PRIMARY KEY, session_id INT, event_id INT, game_vehicle_id TEXT, created_at TEXT)',
        "INSERT INTO mods VALUES ('AUBMP', 'Auenburg'), ('AUBPlus', 'Auenburg+'), ('AUBMP_Hypax_Submod', 'Alter Submod')",
        "INSERT INTO sessions VALUES (1, 'AUBMP', '2026-12-07 10:00:00', '2026-12-07 11:30:00'),
            (2, 'AUBMP_Hypax_Submod', '2026-12-06 20:00:00', '2026-12-06 21:00:00'),
            (3, 'AUBMP', '2026-11-28 18:00:00', '2026-11-28 19:00:00')",
        "INSERT INTO players VALUES (1, 1, 'a', 'Anna'), (2, 1, 'b', 'Ben')",
        "INSERT INTO events VALUES (1000, 1, 'Wohnungsbrand', 'completed', 'game', '2026-12-07 10:05:00', '2026-12-07 10:35:00'),
            (1001, 1, 'Grillfest bei Anna', 'active', 'frontend', '2026-12-07 10:10:00', '2026-12-07 10:10:00'),
            (1002, 2, 'Ölspur', 'active', 'game', '2026-12-06 20:15:00', '2026-12-06 20:15:00'),
            (1003, 3, 'Kleinbrand', 'active', 'game', '2026-11-28 18:10:00', '2026-11-28 18:10:00')",
        "INSERT INTO alarm_history VALUES (1, 1, 1000, '1_HLF_1', '2026-12-07 10:06:00'), (2, 1, 1000, '72_RTW_A', '2026-12-07 10:07:00'),
            (3, 3, 1003, '1_HLF_1', '2026-11-28 18:11:00')",
        "INSERT INTO stat_alarms VALUES (99, 9, NULL, 'alt', '2025-11-01 10:00:00')",
    ] as $sql) $pdo->exec($sql);
    $now = new DateTimeImmutable('2026-12-07 12:00:00', app_time_zone());

    snapshot_statistics($pdo, $now);
    $pdo->exec('DELETE FROM players WHERE id = 2');
    $pdo->exec("UPDATE sessions SET last_activity_at = '2026-12-07 11:30:00' WHERE id = 1");
    snapshot_statistics($pdo, $now);
    $pdo->exec('DELETE FROM sessions WHERE id IN (2, 3)');
    $pdo->exec('DELETE FROM events WHERE session_id IN (2, 3)');

    expect_same(0, (int)$pdo->query('SELECT COUNT(*) FROM stat_alarms WHERE alarm_id = 99')->fetchColumn(), 'Nach 13 Monaten gelöscht');
    expect_same(null, $pdo->query('SELECT name FROM stat_events WHERE event_id = 1001')->fetchColumn(), 'Freitext aus dem Browser bleibt draußen');

    $summary = statistics_summary($pdo, 7, $now);
    expect_same(['2026-12-01', '2026-12-07'], [$summary['start'], $summary['end']]);
    expect_same([['id' => 'AUBMP', 'name' => 'Auenburg'], ['id' => 'AUBPlus', 'name' => 'Auenburg+']], $summary['mods']);
    expect_same([
        ['mod' => 'AUBPlus', 'started_at' => '2026-12-06 20:00:00', 'minutes' => 60, 'players' => 0, 'events' => 1],
        ['mod' => 'AUBMP', 'started_at' => '2026-12-07 10:00:00', 'minutes' => 90, 'players' => 2, 'events' => 2],
    ], $summary['sessions'], 'Alte Kennung zählt beim Submod, Spieler mit Höchststand');
    expect_same([['mod' => 'AUBMP', 'day' => '2026-12-07', 'hour' => 10, 'count' => 2], ['mod' => 'AUBPlus', 'day' => '2026-12-06', 'hour' => 20, 'count' => 1]], $summary['events']);
    expect_same([['mod' => 'AUBMP', 'day' => '2026-12-07', 'count' => 2]], $summary['alarms']);
    $fire = array_values(array_filter($summary['keywords'], static fn(array $row): bool => $row['name'] === 'Wohnungsbrand'))[0];
    expect_same(['mod' => 'AUBMP', 'name' => 'Wohnungsbrand', 'count' => 1, 'duration_sum' => 1800, 'duration_count' => 1, 'alarms' => 2], $fire);
    expect_same(3, count($summary['keywords']));
    expect_same([['mod' => 'AUBMP', 'vehicle' => '1_HLF_1', 'count' => 1], ['mod' => 'AUBMP', 'vehicle' => '72_RTW_A', 'count' => 1]], $summary['vehicles']);
    expect_same([['mod' => 'AUBMP', 'sessions' => 1, 'minutes' => 60, 'players' => 0, 'events' => 1, 'alarms' => 1]], $summary['previous']);
    expect_same('2026-11-28 18:00:00', $summary['since']);
});

test_case('Mod-Verwaltung: Rollenliste vom Discord-Server', static function () use ($discord_cfg, $discord_fake): void {
    $calls = [];
    $roles = mod_discord_roles($discord_cfg, $discord_fake([hub_test_reply(200, [
        ['id' => '222', 'name' => '@everyone', 'position' => 0],
        ['id' => '501', 'name' => 'Tester', 'position' => 3],
        ['id' => '502', 'name' => 'AUBLst Hub Bot', 'position' => 5, 'managed' => true],
        ['id' => '503', 'name' => 'Betreiber', 'position' => 7],
    ])], $calls));
    expect_same([['id' => '503', 'name' => 'Betreiber'], ['id' => '501', 'name' => 'Tester']], $roles);
    expect_same('https://discord.com/api/v10/guilds/222/roles', $calls[0][1]);
    expect_same([], mod_discord_roles($discord_cfg, $discord_fake([hub_test_reply(500)])));
    expect_same([], mod_discord_roles(['bot_token' => ''] + $discord_cfg, $discord_fake([])), 'Ohne Bot keine Abfrage');
});

foreach ($tests as $name => $test) {
    try {
        $test();
        echo "OK  $name\n";
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDERR, "FEHLER  $name\n  {$error->getMessage()}\n");
    }
}

echo "\n" . count($tests) . ' Tests, ' . $failed . " Fehler\n";
exit($failed === 0 ? 0 : 1);
