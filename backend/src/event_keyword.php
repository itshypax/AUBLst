<?php
declare(strict_types=1);

// Stichwort, Einsatztext und Sondersignal eines Einsatzes. Das Spiel bekommt sie als 507.
const KEYWORD_MAX_BYTES = 40;
const KEYWORD_TEXT_MAX_BYTES = 60;
const KEYWORD_CATEGORIES = ['fire', 'hazard', 'water', 'thl', 'medical', 'info', 'other'];

// Gemessen wird nach em4_safe_text, denn nur diese Form geht in den 507.
function event_keyword_parse(array $data): array {
    $fields = ['keyword' => null, 'keyword_text' => null, 'keyword_signal' => 1, 'keyword_category' => null];
    // Zeichenzahl gegen die Spalte, denn em4_safe_text verwirft z. B. Kombinationszeichen, die VARCHAR trotzdem zählt.
    $limits = ['keyword' => [KEYWORD_MAX_BYTES, 64, 'Das Stichwort ist zu lang.'], 'keyword_text' => [KEYWORD_TEXT_MAX_BYTES, 255, 'Der Einsatztext ist zu lang.']];
    foreach ($limits as $key => [$max, $max_chars, $too_long]) {
        $value = $data[$key] ?? null;
        if ($value === null) continue;
        if (!is_string($value) || preg_match('/[|\r\n]/', $value)) return ['error' => 'Ungültiges Stichwortfeld.', 'fields' => $fields];
        $value = preg_replace('/ {2,}/', ' ', trim($value));
        if ($value === '') continue;
        if (strlen(em4_safe_text($value)) > $max || mb_strlen($value) > $max_chars) return ['error' => $too_long, 'fields' => $fields];
        $fields[$key] = $value;
    }
    $category = $data['keyword_category'] ?? null;
    if ($category !== null && $category !== '') {
        if (!is_string($category) || !in_array($category, KEYWORD_CATEGORIES, true)) return ['error' => 'Unbekannte Kategorie.', 'fields' => $fields];
        $fields['keyword_category'] = $category;
    }
    if (array_key_exists('keyword_signal', $data)) {
        $fields['keyword_signal'] = in_array($data['keyword_signal'], [false, 0, '0'], true) ? 0 : 1;
    }
    return ['error' => null, 'fields' => $fields];
}

function keyword_game_fields(string $game_event_id, ?string $keyword, ?string $text, int $signal): array {
    $plain = static fn(?string $value): string => ($value === null || ($value = em4_safe_text($value)) === '') ? '-' : $value;
    return [$game_event_id, (string)$signal, $plain($keyword), $plain($text)];
}

// Ein entferntes Stichwort und ein abgeschaltetes Signal müssen die Mod auch ohne neues Stichwort erreichen.
function keyword_command_needed(?string $saved_keyword, array $fields, ?string $saved_text = null): bool {
    return $fields['keyword'] !== null || $saved_keyword !== null || $fields['keyword_text'] !== null || $saved_text !== null
        || (int)$fields['keyword_signal'] === 0;
}

// Läuft in der Transaktion des Aufrufers.
function apply_event_keyword(PDO $pdo, array $session, array $event, array $fields, bool $send_command = true): void {
    $sid = (int)$session['id'];
    $event_id = (int)$event['id'];
    $stmt = $pdo->prepare('UPDATE events SET keyword = ?, keyword_text = ?, keyword_signal = ?, keyword_category = ?
        WHERE id = ? AND session_id = ?');
    $stmt->execute([$fields['keyword'], $fields['keyword_text'], $fields['keyword_signal'], $fields['keyword_category'], $event_id, $sid]);

    if ($fields['keyword'] !== ($event['keyword'] ?? null)) {
        if ($fields['keyword'] === null) {
            record_event_journal($pdo, $sid, $event_id, 'dispatcher', 'keyword_cleared', 'Stichwort entfernt');
        } else {
            record_event_journal($pdo, $sid, $event_id, 'dispatcher', 'keyword_set', 'Stichwort: ' . $fields['keyword']);
        }
    } elseif ($fields['keyword_text'] !== ($event['keyword_text'] ?? null)) {
        $text = $fields['keyword_text'];
        record_event_journal($pdo, $sid, $event_id, 'dispatcher', 'keyword_text_set', $text === null ? 'Einsatztext entfernt' : 'Einsatztext: ' . $text);
    }

    $game_event_id = trim((string)($event['game_event_id'] ?? ''));
    // Ohne Spiel-ID hat der Einsatz im Spiel noch keine Gegenseite, der Abgleich liefert sie später nicht nach.
    if (!$send_command || $game_event_id === '' || !keyword_command_needed($event['keyword'] ?? null, $fields, $event['keyword_text'] ?? null)) return;
    if (!game_command_enabled($session, 507, new DateTimeImmutable('now', app_time_zone()))) return;
    insert_game_command($pdo, $sid, 507, keyword_game_fields($game_event_id, $fields['keyword'], $fields['keyword_text'], (int)$fields['keyword_signal']));
}
