<?php
declare(strict_types=1);

// Geteilte AAOs, gleiche Regeln wie geteilte Layouts: Wer den Code hat, kann
// laden, überschreiben und löschen. Code, Alphabet und Name kommen aus layouts.php.

const AAO_MAX_BYTES = 262144;
const AAO_MAX_KEYWORDS = 500;

// Liefert eine Fehlermeldung oder null. Die Feinprüfung macht das Frontend beim Laden.
function validate_aao_payload($aao): ?string {
    if (!is_array($aao) || ($aao['version'] ?? null) !== 1) {
        return 'Die AAO hat eine unbekannte Version.';
    }
    if (!isset($aao['keywords']) || !is_array($aao['keywords']) || !array_is_list($aao['keywords'])) {
        return 'Die AAO muss eine Stichwortliste (keywords) enthalten.';
    }
    if (count($aao['keywords']) > AAO_MAX_KEYWORDS) return 'Die AAO enthält zu viele Stichworte.';
    $encoded = json_encode($aao);
    if ($encoded === false) return 'Die AAO lässt sich nicht speichern.';
    if (strlen($encoded) > AAO_MAX_BYTES) return 'Die AAO ist zu groß.';
    return null;
}

function action_aao_get(PDO $pdo): void {
    require_session($pdo, request_value('session_token'));
    $code = normalize_layout_code(request_value('code'));
    if ($code === null) respond_json(400, ['error' => 'Ungültiger AAO-Code.']);
    $stmt = $pdo->prepare('SELECT code, name, mod_id, aao, updated_at FROM aao_library WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) respond_json(404, ['error' => 'Keine AAO mit diesem Code.']);
    $aao = json_decode((string)$row['aao'], true);
    respond_json(200, layout_row_to_summary($row) + ['aao' => is_array($aao) ? $aao : null]);
}

function action_aao_put(PDO $pdo): void {
    $data = get_json_input();
    $session = require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $name = normalize_layout_name($data['name'] ?? '');
    $aao = $data['aao'] ?? null;
    $error = validate_aao_payload($aao);
    if ($error !== null) respond_json(400, ['error' => $error]);
    $encoded = json_encode($aao, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $mod_id = $session['mod_id'] ?? null;

    $code = normalize_layout_code($data['code'] ?? '');
    if ($code !== null) {
        $update = $pdo->prepare('UPDATE aao_library SET name = ?, mod_id = ?, aao = ?, updated_at = CURRENT_TIMESTAMP WHERE code = ?');
        $update->execute([$name, $mod_id, $encoded, $code]);
        if ($update->rowCount() > 0 || aao_exists($pdo, $code)) {
            respond_json(200, ['ok' => true, 'code' => $code, 'name' => $name, 'created' => false]);
        }
    }

    // Neuer Code; bei der seltenen Kollision einfach noch einmal würfeln.
    $insert = $pdo->prepare('INSERT INTO aao_library (code, name, mod_id, aao) VALUES (?, ?, ?, ?)');
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $code = layout_code();
        try {
            $insert->execute([$code, $name, $mod_id, $encoded]);
            respond_json(200, ['ok' => true, 'code' => $code, 'name' => $name, 'created' => true]);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
        }
    }
    respond_json(500, ['error' => 'Kein freier AAO-Code gefunden.']);
}

function aao_exists(PDO $pdo, string $code): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM aao_library WHERE code = ?');
    $stmt->execute([$code]);
    return (bool)$stmt->fetchColumn();
}

function action_aao_delete(PDO $pdo): void {
    $data = get_json_input();
    require_session($pdo, $data['session_token'] ?? null, $data['pin'] ?? null, true);
    $code = normalize_layout_code($data['code'] ?? '');
    if ($code === null) respond_json(400, ['error' => 'Ungültiger AAO-Code.']);
    $stmt = $pdo->prepare('DELETE FROM aao_library WHERE code = ?');
    $stmt->execute([$code]);
    if ($stmt->rowCount() === 0) respond_json(404, ['error' => 'Keine AAO mit diesem Code.']);
    respond_json(200, ['ok' => true]);
}
