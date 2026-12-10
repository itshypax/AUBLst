<?php
declare(strict_types=1);

// Takt der Adapter-API v2: Sync, Ack der geschriebenen Befehle, Adapterstatus und
// Fenster-Log in einer Anfrage, die Antwort bringt die neuen Befehle. Das Ack läuft
// vor dem Abruf, damit bestätigte Befehle nicht noch einmal kommen.
function action_session_tick(PDO $pdo): void {
    $data = get_json_input();
    $problem = adapter_tick_problem($data);
    if ($problem !== null) {
        respond_json(422, ['error' => adapter_error(422, $problem[1]) + ['field' => $problem[0]]]);
    }
    $token = (string)($data['session_token'] ?? '');
    $sync = $data['sync'] ?? [];
    if ($sync) {
        sync_session($pdo, ['session_token' => $token, 'mod_id' => $data['mod_id']] + $sync);
    }
    $session = require_session($pdo, $token);
    $sid = (int)$session['id'];
    $acked = empty($data['ack']) ? 0 : acknowledge_commands($pdo, $sid, $data['ack']);
    $stored = store_adapter_log($pdo, $session, $data['log'] ?? [], $data['status'] ?? null);
    $commands = ($data['want_commands'] ?? false) ? pending_commands($pdo, $session, $token, 0) : [];
    respond_json(200, [
        'ok' => true,
        'session_id' => $sid,
        'synced' => (bool)$sync,
        'acked' => $acked,
        'log_stored' => $stored,
        'commands' => $commands,
        'poll_ms' => command_poll_ms($sid),
    ]);
}
