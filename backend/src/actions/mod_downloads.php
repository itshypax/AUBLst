<?php
declare(strict_types=1);

require_once __DIR__ . '/../mod_link.php';
require_once __DIR__ . '/hub_login.php';

// Mod-Download für den AUBLst Hub. Eine Version besteht aus dem Zielmanifest
// (alle Dateien des Mod-Ordners mit Herkunft "base" oder "mod"), der Hashliste
// des AUBMP, gegen das gebaut wurde, und den Versionshinweisen. Auf dem Server
// liegen nur die Dateien mit Herkunft "mod", inhaltsadressiert unter ihrem
// SHA-256. Hochgeladen wird mit AUBLstHub.exe --publish und Betreiberschlüssel.

const MOD_CHUNK_BYTES = 50 * 1024 * 1024;
const MOD_LINK_SECONDS = 2 * 3600;
const MOD_MAX_FILES = 50000;
const MOD_MAX_FILE_BYTES = 4 * 1024 * 1024 * 1024;
const MOD_MAX_CODES = 20;
// Schutz für den Katalog, alle Hinweise eines Kanals passen sonst in jede Antwort.
const MOD_HISTORY_LIMIT = 50;
const MOD_UPLOAD_KEEP_SECONDS = 7 * 86400;
// Frisch hochgeladene Dateien gehören erst mit dem Anlegen der Version zu ihr.
const MOD_FILE_GRACE_SECONDS = 86400;

final class ModRequestError extends RuntimeException {
    public function __construct(public readonly int $status, string $message) {
        parent::__construct($message);
    }
}

// ---------------------------------------------------------------- Prüfungen

// Nur relative Pfade mit "/", ohne "..", ohne Laufwerk und ohne Namen, die
// Windows anders anlegt als verlangt (Punkt oder Leerzeichen am Ende, CON, NUL).
function mod_path_valid(string $path): bool {
    if ($path === '' || strlen($path) > 400 || !preg_match('//u', $path)) return false;
    if (preg_match('#[\\\\:*?"<>|\x00-\x1f]#', $path)) return false;
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.' || $part === '..' || rtrim($part, ' .') !== $part) return false;
        if (preg_match('/^(con|prn|aux|nul|com\d|lpt\d)(\.|$)/i', $part)) return false;
    }
    return true;
}

// Muster wie Save/** oder 4_LST/*.cfg: Pfadregeln wie oben, "*" erlaubt.
function mod_pattern_valid(string $pattern): bool {
    return mod_path_valid(str_replace('*', 'x', $pattern));
}

function mod_id_valid(string $mod_id): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/', $mod_id);
}

function mod_version_valid(string $version): bool {
    return (bool)preg_match('/^[0-9A-Za-z][0-9A-Za-z._-]{0,31}$/', $version);
}

function mod_channel_name_valid(string $name): bool {
    return (bool)preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,39}$/u', $name);
}

function mod_sha_valid(mixed $sha): bool {
    return is_string($sha) && (bool)preg_match('/^[0-9a-f]{64}$/', $sha);
}

function mod_size_valid(mixed $size): bool {
    return is_int($size) && $size >= 0 && $size <= MOD_MAX_FILE_BYTES;
}

// Prüft das Manifest aus --publish und gibt es in fester Form zurück. Wirft
// ModRequestError mit dem ersten Fehler, die Version wird dann ganz abgelehnt.
function mod_normalize_manifest(array $input): array {
    $fail = static function (string $message): never {
        throw new ModRequestError(422, $message);
    };
    $folder = (string)($input['folder'] ?? '');
    if (!mod_path_valid($folder) || str_contains($folder, '/')) $fail('Der Mod-Ordner ist kein gültiger Ordnername.');
    $base = is_array($input['base'] ?? null) ? $input['base'] : [];
    $base_folder = (string)($base['folder'] ?? '');
    if (!mod_path_valid($base_folder) || str_contains($base_folder, '/')) $fail('Der Basis-Ordner ist kein gültiger Ordnername.');
    if (mb_strtolower($base_folder) === mb_strtolower($folder)) $fail('Mod-Ordner und Basis-Ordner dürfen nicht gleich sein.');
    $base_label = trim((string)($base['label'] ?? ''));
    if ($base_label === '' || mb_strlen($base_label) > 60) $fail('Die AUBMP-Version fehlt oder ist zu lang.');

    $base_files = mod_normalize_file_list($base['files'] ?? null, false, 'Basis');
    $base_hashes = array_fill_keys(array_column($base_files, 'sha256'), true);
    $files = mod_normalize_file_list($input['files'] ?? null, true, 'Mod');
    foreach ($files as $file) {
        if ($file['origin'] === 'base' && !isset($base_hashes[$file['sha256']])) {
            $fail("{$file['path']} soll aus der Basis kommen, die Basis hat diese Datei aber nicht.");
        }
    }

    $keep = [];
    foreach ((array)($input['keep'] ?? []) as $pattern) {
        if (!is_string($pattern) || !mod_pattern_valid($pattern)) $fail('Ein Eintrag in keep ist kein gültiges Muster.');
        $keep[] = $pattern;
    }

    return [
        'folder' => $folder,
        'base' => ['folder' => $base_folder, 'label' => $base_label, 'files' => $base_files],
        'files' => $files,
        'keep' => array_values(array_unique($keep)),
    ];
}

function mod_normalize_file_list(mixed $list, bool $with_origin, string $label): array {
    if (!is_array($list) || !array_is_list($list)) throw new ModRequestError(422, "Die Dateiliste ($label) fehlt.");
    if (count($list) > MOD_MAX_FILES) throw new ModRequestError(422, "Die Dateiliste ($label) ist zu lang.");
    $seen = [];
    $files = [];
    foreach ($list as $entry) {
        $path = is_array($entry) ? (string)($entry['path'] ?? '') : '';
        if (!mod_path_valid($path)) throw new ModRequestError(422, "Ungültiger Pfad in der Dateiliste ($label): " . mb_substr($path, 0, 120));
        // Windows unterscheidet Groß- und Kleinschreibung nicht.
        $folded = mb_strtolower($path);
        if (isset($seen[$folded])) throw new ModRequestError(422, "Doppelter Pfad in der Dateiliste ($label): $path");
        $seen[$folded] = true;
        if (!mod_sha_valid($entry['sha256'] ?? null) || !mod_size_valid($entry['size'] ?? null)) {
            throw new ModRequestError(422, "Größe oder SHA-256 fehlt bei $path.");
        }
        $file = ['path' => $path, 'size' => $entry['size'], 'sha256' => $entry['sha256']];
        if ($with_origin) {
            $origin = $entry['origin'] ?? '';
            if ($origin !== 'base' && $origin !== 'mod') throw new ModRequestError(422, "Unbekannte Herkunft bei $path.");
            $file['origin'] = $origin;
        }
        $files[] = $file;
    }
    return $files;
}

// Hashes der Dateien, die vom Server kommen, je einmal.
function mod_manifest_mod_hashes(array $manifest): array {
    $hashes = [];
    foreach ($manifest['files'] as $file) {
        if ($file['origin'] === 'mod') $hashes[$file['sha256']] = $file['size'];
    }
    return $hashes;
}

// Das Manifest für den Hub: jede Mod-Datei mit signiertem Link.
function mod_manifest_with_links(array $manifest, string $base_url, string $key, int $now): array {
    $expires = $now + MOD_LINK_SECONDS;
    foreach ($manifest['files'] as &$file) {
        if ($file['origin'] === 'mod') $file['url'] = mod_link_url($base_url, $file['sha256'], $expires, $key);
    }
    unset($file);
    $manifest['links_expire_at'] = $expires;
    return $manifest;
}

// Zugangscodes sind zufällig und lang genug, dass ein schneller Hash reicht.
// Groß- und Kleinschreibung, Leerzeichen und Bindestriche zählen nicht.
function mod_code_hash(string $code): string {
    return hash('sha256', strtoupper(preg_replace('/[\s-]+/', '', $code)));
}

function mod_generate_code(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 12; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return implode('-', str_split($code, 4));
}

function mod_chunk_count(int $size, int $chunk_bytes = MOD_CHUNK_BYTES): int {
    return intdiv($size + $chunk_bytes - 1, $chunk_bytes);
}

function mod_chunk_length(int $size, int $index, int $chunk_bytes = MOD_CHUNK_BYTES): int {
    return min($chunk_bytes, $size - $index * $chunk_bytes);
}

function mod_received_list(string $received): array {
    $list = array_map('intval', array_filter(explode(',', $received), 'strlen'));
    sort($list);
    return array_values(array_unique($list));
}

// ---------------------------------------------------------------- Speicher

function mod_store_dir(): string {
    if (MOD_STORE_DIR === '') throw new ModRequestError(503, 'Der Mod-Download ist auf diesem Server nicht eingerichtet (MOD_STORE_DIR fehlt).');
    return MOD_STORE_DIR;
}

function mod_upload_dir(string $store, string $sha256): string {
    return $store . '/.uploads/' . $sha256;
}

function mod_ensure_dir(string $dir): void {
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException("Ordner $dir lässt sich nicht anlegen");
    }
}

function mod_remove_dir(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') @unlink($dir . '/' . $entry);
    }
    @rmdir($dir);
}

// Setzt die Stücke zusammen und prüft Größe und SHA-256, bevor die Datei in
// den Speicher kommt. Liefert false, wenn etwas nicht passt.
function mod_assemble_upload(string $store, string $sha256, int $size, int $chunk_bytes = MOD_CHUNK_BYTES): bool {
    $target = mod_store_path($store, $sha256);
    mod_ensure_dir(dirname($target));
    $temp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $out = fopen($temp, 'wb');
    $hash = hash_init('sha256');
    $written = 0;
    try {
        for ($i = 0, $n = mod_chunk_count($size, $chunk_bytes); $i < $n; $i++) {
            $in = @fopen(mod_upload_dir($store, $sha256) . '/' . $i, 'rb');
            if ($in === false) return false;
            while (!feof($in)) {
                $data = (string)fread($in, 1024 * 1024);
                hash_update($hash, $data);
                $written += fwrite($out, $data);
            }
            fclose($in);
        }
        fclose($out);
        $out = null;
        if ($written !== $size || !hash_equals($sha256, hash_final($hash))) return false;
        return rename($temp, $target);
    } finally {
        if ($out) fclose($out);
        if (is_file($temp)) @unlink($temp);
    }
}

// ---------------------------------------------------------------- Datenbank

function mod_file_known(PDO $pdo, string $store, string $sha256): bool {
    $stmt = $pdo->prepare('SELECT 1 FROM mod_files WHERE sha256 = ?');
    $stmt->execute([$sha256]);
    return (bool)$stmt->fetchColumn() && is_file(mod_store_path($store, $sha256));
}

function mod_missing_files(PDO $pdo, array $hashes): array {
    $missing = [];
    foreach (array_chunk(array_keys($hashes), 500) as $chunk) {
        $stmt = $pdo->prepare('SELECT sha256 FROM mod_files WHERE sha256 IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $stmt->execute($chunk);
        $known = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
        foreach ($chunk as $sha) {
            if (!isset($known[$sha])) $missing[] = $sha;
        }
    }
    return $missing;
}

function mod_channel_for(PDO $pdo, string $mod_id, string $name): array {
    $stmt = $pdo->prepare('SELECT * FROM mod_channels WHERE mod_id = ? AND name = ?');
    $stmt->execute([$mod_id, $name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;
    // Neue Kanäle sind privat und ohne Code, bis die Zentrale sie freigibt.
    $pdo->prepare('INSERT INTO mod_channels (mod_id, name, is_public) VALUES (?, ?, 0)')->execute([$mod_id, $name]);
    $stmt->execute([$mod_id, $name]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Nur Rollen-IDs aus Ziffern kommen in die Abfrage, alles andere öffnet nichts.
function mod_role_ids(array $roles): array {
    return array_values(array_unique(array_filter($roles, static fn($r): bool => is_string($r) && ctype_digit($r))));
}

// Hinweise zum Nachlesen im Hub, neueste zuerst: die Versionen des Kanals und dazu
// die anderer Kanäle derselben Mod, die älter als seine aktuelle sind. So sieht Stabil
// nach einem Sprung von 0.3.3 auf 0.5.5 auch die Testing-Versionen dazwischen, ohne
// dass dafür etwas bei Discord landet. Neuere bleiben weg, sonst sähe man private
// Testing-Stände vorab. `$of_mod` sind alle veröffentlichten der Mod, neueste zuerst.
function mod_channel_history(string $channel, string $current, array $of_mod): array {
    $seen = [];
    foreach ($of_mod as $v) if ($v['channel'] === $channel) $seen[(string)$v['version']] = true;
    $history = [];
    foreach ($of_mod as $v) {
        $number = (string)$v['version'];
        if ($v['channel'] !== $channel) {
            if (isset($seen[$number]) || version_compare($number, $current, '>=')) continue;
            $seen[$number] = true;
        }
        $history[] = ['version' => $number, 'notes' => (string)$v['notes'], 'published_at' => (string)$v['published_at'], 'channel' => (string)$v['channel']];
        if (count($history) === MOD_HISTORY_LIMIT) break;
    }
    return $history;
}

// Kanäle, die ein Hub sehen darf: alle öffentlichen und die privaten mit
// passendem Code oder passender Discord-Rolle, jeweils mit der neuesten veröffentlichten Version. `versions`
// listet alle veröffentlichten, damit der Hub zählen kann, wie viele er verpasst hat.
function mod_catalog(PDO $pdo, array $codes, array $roles = []): array {
    $hashes = array_values(array_unique(array_map('mod_code_hash', $codes)));
    $roles = mod_role_ids($roles);
    $matched = [];
    $code_channels = [];
    if ($hashes) {
        $in = implode(',', array_fill(0, count($hashes), '?'));
        $known = $pdo->prepare("SELECT channel_id, code_hash FROM mod_channel_codes WHERE code_hash IN ($in)");
        $known->execute($hashes);
        foreach ($known->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $matched[(string)$row['code_hash']] = true;
            $code_channels[] = (int)$row['channel_id'];
        }
        // Die Zentrale zeigt, welcher Tester-Code zuletzt benutzt wurde.
        if ($matched) $pdo->prepare("UPDATE mod_channel_codes SET last_used_at = CURRENT_TIMESTAMP WHERE code_hash IN ($in)")->execute($hashes);
    }
    $where = 'c.is_public = 1';
    if ($code_channels) $where .= ' OR c.id IN (' . implode(',', array_fill(0, count($code_channels), '?')) . ')';
    if ($roles) $where .= ' OR c.discord_role_id IN (' . implode(',', array_fill(0, count($roles), '?')) . ')';
    $stmt = $pdo->prepare("SELECT c.id, c.mod_id, c.name, c.is_public, m.name AS mod_name
        FROM mod_channels c LEFT JOIN mods m ON m.mod_id = c.mod_id
        WHERE $where ORDER BY c.mod_id, c.is_public DESC, c.name");
    $stmt->execute([...$code_channels, ...$roles]);
    $latest = $pdo->prepare("SELECT version, folder, base_folder, base_label, notes, published_at, file_count, total_bytes, download_bytes
        FROM mod_versions WHERE channel_id = ? AND status = 'published'
        ORDER BY published_at DESC, id DESC");
    $of_mod = $pdo->prepare("SELECT v.version, v.notes, v.published_at, c.name AS channel
        FROM mod_versions v JOIN mod_channels c ON c.id = v.channel_id
        WHERE v.mod_id = ? AND v.status = 'published'
        ORDER BY v.published_at DESC, v.id DESC");

    $mods = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $channel) {
        $latest->execute([$channel['id']]);
        $published = $latest->fetchAll(PDO::FETCH_ASSOC);
        if (!$published) continue;
        $version = $published[0];
        $mod_id = (string)$channel['mod_id'];
        $of_mod->execute([$mod_id]);
        $mods[$mod_id] ??= ['mod_id' => $mod_id, 'name' => (string)($channel['mod_name'] ?: $mod_id), 'channels' => []];
        $mods[$mod_id]['channels'][] = [
            'name' => (string)$channel['name'],
            'public' => (bool)$channel['is_public'],
            'version' => [
                'version' => (string)$version['version'],
                'folder' => (string)$version['folder'],
                'base_folder' => (string)$version['base_folder'],
                'base_label' => (string)$version['base_label'],
                'notes' => (string)$version['notes'],
                'published_at' => (string)$version['published_at'],
                'file_count' => (int)$version['file_count'],
                'total_bytes' => (int)$version['total_bytes'],
                'download_bytes' => (int)$version['download_bytes'],
            ],
            'versions' => array_map('strval', array_column($published, 'version')),
            'history' => mod_channel_history((string)$channel['name'], (string)$version['version'], $of_mod->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }
    $unknown = array_values(array_filter($codes, static fn(string $code): bool => !isset($matched[mod_code_hash($code)])));
    return ['mods' => array_values($mods), 'unknown_codes' => $unknown];
}

function mod_published_version(PDO $pdo, string $mod_id, string $version, array $codes, array $roles = []): ?array {
    // Eine beförderte Version steht in mehreren Kanälen; es reicht, einen davon sehen zu dürfen.
    $stmt = $pdo->prepare("SELECT v.*, c.name AS channel_name, c.is_public, c.discord_role_id
        FROM mod_versions v JOIN mod_channels c ON c.id = v.channel_id
        WHERE v.mod_id = ? AND v.version = ? AND v.status = 'published'
        ORDER BY c.is_public DESC, v.id");
    $stmt->execute([$mod_id, $version]);
    $hashes = array_values(array_unique(array_map('mod_code_hash', $codes)));
    $has_code = $pdo->prepare('SELECT 1 FROM mod_channel_codes WHERE channel_id = ? AND code_hash = ?');
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['is_public']) return $row;
        if ($row['discord_role_id'] !== null && in_array((string)$row['discord_role_id'], mod_role_ids($roles), true)) return $row;
        foreach ($hashes as $hash) {
            $has_code->execute([$row['channel_id'], $hash]);
            if ($has_code->fetchColumn()) return $row;
        }
    }
    return null;
}

// Löscht abgebrochene Uploads nach sieben Tagen und Dateien, auf die keine
// Version mehr zeigt. Zurückgezogene Versionen behalten ihre Dateien.
function cleanup_mod_store(PDO $pdo, string $store, DateTimeImmutable $now): int {
    $now = $now->setTimezone(app_time_zone());
    $upload_cutoff = $now->modify('-' . MOD_UPLOAD_KEEP_SECONDS . ' seconds')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare('SELECT sha256 FROM mod_uploads WHERE updated_at < ?');
    $stmt->execute([$upload_cutoff]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sha) {
        mod_remove_dir(mod_upload_dir($store, (string)$sha));
        $pdo->prepare('DELETE FROM mod_uploads WHERE sha256 = ?')->execute([$sha]);
    }

    $referenced = [];
    foreach ($pdo->query('SELECT mod_hashes FROM mod_versions')->fetchAll(PDO::FETCH_COLUMN) as $list) {
        foreach (explode(',', (string)$list) as $sha) $referenced[$sha] = true;
    }
    $file_cutoff = $now->modify('-' . MOD_FILE_GRACE_SECONDS . ' seconds')->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare('SELECT sha256 FROM mod_files WHERE created_at < ?');
    $stmt->execute([$file_cutoff]);
    $removed = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $sha) {
        if (isset($referenced[$sha])) continue;
        @unlink(mod_store_path($store, (string)$sha));
        $pdo->prepare('DELETE FROM mod_files WHERE sha256 = ?')->execute([$sha]);
        $removed++;
    }
    return $removed;
}

// ---------------------------------------------------------------- Actions

function mod_respond(callable $handler): void {
    try {
        $handler();
    } catch (ModRequestError $e) {
        respond_json($e->status, ['error' => $e->getMessage()]);
    }
}

function mod_path_param(string $name): string {
    return trim((string)($_GET[$name] ?? ''));
}

// Der Hub schickt jedes Mal alle Codes mit, die er kennt.
function mod_request_codes(): array {
    $codes = get_json_input()['codes'] ?? [];
    return is_array($codes) ? array_map('trim', array_slice(array_values(array_filter($codes, 'is_string')), 0, MOD_MAX_CODES)) : [];
}

// Das Feld `login` ist optional; ohne es verhält sich alles wie ohne Anmeldung.
function mod_login_lookup(PDO $pdo, array $cfg, mixed $login, int $now): array {
    $result = ['name' => null, 'roles' => [], 'sent' => $login !== null];
    $user = is_string($login) ? hub_login_user($pdo, $login, $now) : null;
    if ($user === null) return $result;
    return ['name' => $user['name'], 'roles' => hub_login_roles($pdo, $cfg, $user['discord_id'], $now)] + $result;
}

function mod_request_login(PDO $pdo): array {
    return mod_login_lookup($pdo, discord_config(), get_json_input()['login'] ?? null, time());
}

function action_mod_catalog(PDO $pdo): void {
    $login = mod_request_login($pdo);
    $answer = mod_catalog($pdo, mod_request_codes(), $login['roles']);
    if ($login['sent']) $answer['login_name'] = $login['name'];
    respond_json(200, $answer);
}

function action_mod_manifest(PDO $pdo): void {
    mod_respond(static function () use ($pdo): void {
        if (DL_SIGNING_KEY === '') throw new ModRequestError(503, 'Der Mod-Download ist auf diesem Server nicht eingerichtet (DL_SIGNING_KEY fehlt).');
        $row = mod_published_version($pdo, mod_path_param('mod_id'), mod_path_param('version'), mod_request_codes(), mod_request_login($pdo)['roles']);
        if (!$row) throw new ModRequestError(404, 'Diese Version gibt es nicht oder der Zugangscode fehlt.');
        $manifest = json_decode((string)gzdecode((string)$row['manifest']), true);
        $manifest = mod_manifest_with_links($manifest, DL_BASE_URL, DL_SIGNING_KEY, time());
        respond_json(200, [
            'mod_id' => (string)$row['mod_id'],
            'version' => (string)$row['version'],
            'channel' => (string)$row['channel_name'],
            'notes' => (string)$row['notes'],
            'published_at' => (string)$row['published_at'],
        ] + $manifest);
    });
}

// Nimmt die Hashliste von --publish und sagt, welche Dateien fehlen und
// welche Stücke davon schon da sind.
function action_mod_upload_start(PDO $pdo): void {
    require_operator_key($pdo, true);
    mod_respond(static function () use ($pdo): void {
        $store = mod_store_dir();
        $files = get_json_input()['files'] ?? null;
        if (!is_array($files) || count($files) > MOD_MAX_FILES) throw new ModRequestError(400, 'files fehlt oder ist zu lang.');
        $wanted = [];
        foreach ($files as $file) {
            if (!is_array($file) || !mod_sha_valid($file['sha256'] ?? null) || !mod_size_valid($file['size'] ?? null)) {
                throw new ModRequestError(400, 'Jede Datei braucht sha256 und size.');
            }
            $wanted[$file['sha256']] = $file['size'];
        }
        $select = $pdo->prepare('SELECT size, chunk_size, received FROM mod_uploads WHERE sha256 = ?');
        $missing = [];
        foreach (mod_missing_files($pdo, $wanted) as $sha) {
            $size = $wanted[$sha];
            $select->execute([$sha]);
            $upload = $select->fetch(PDO::FETCH_ASSOC);
            if ($upload && ((int)$upload['size'] !== $size || (int)$upload['chunk_size'] !== MOD_CHUNK_BYTES)) {
                mod_remove_dir(mod_upload_dir($store, $sha));
                $pdo->prepare('DELETE FROM mod_uploads WHERE sha256 = ?')->execute([$sha]);
                $upload = null;
            }
            if (!$upload) {
                $pdo->prepare("INSERT INTO mod_uploads (sha256, size, chunk_size, received) VALUES (?, ?, ?, '')")
                    ->execute([$sha, $size, MOD_CHUNK_BYTES]);
            }
            $missing[] = ['sha256' => $sha, 'size' => $size, 'received' => mod_received_list((string)($upload['received'] ?? ''))];
        }
        respond_json(200, ['chunk_size' => MOD_CHUNK_BYTES, 'missing' => $missing]);
    });
}

function mod_upload_row(PDO $pdo, string $sha256): array {
    if (!mod_sha_valid($sha256)) throw new ModRequestError(400, 'Ungültiger SHA-256.');
    $stmt = $pdo->prepare('SELECT * FROM mod_uploads WHERE sha256 = ?');
    $stmt->execute([$sha256]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new ModRequestError(404, 'Zu diesem Hash läuft kein Upload. Erst POST /v1/uploads.');
    return $row;
}

// Ein Stück als rohe Bytes. Es landet erst unter seinem Platz, wenn die Länge stimmt.
function action_mod_upload_chunk(PDO $pdo): void {
    require_operator_key($pdo, true);
    mod_respond(static function () use ($pdo): void {
        $store = mod_store_dir();
        $sha = mod_path_param('sha256');
        $upload = mod_upload_row($pdo, $sha);
        $index = mod_path_param('chunk');
        $size = (int)$upload['size'];
        $chunk_bytes = (int)$upload['chunk_size'];
        if (!ctype_digit($index) || (int)$index >= mod_chunk_count($size, $chunk_bytes)) throw new ModRequestError(400, 'Ungültige Stücknummer.');
        $index = (int)$index;
        $expected = mod_chunk_length($size, $index, $chunk_bytes);
        if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] !== $expected) {
            throw new ModRequestError(400, "Stück $index muss $expected Bytes lang sein.");
        }

        $dir = mod_upload_dir($store, $sha);
        mod_ensure_dir($dir);
        $temp = "$dir/$index." . bin2hex(random_bytes(4)) . '.tmp';
        $in = fopen('php://input', 'rb');
        $out = fopen($temp, 'wb');
        $written = stream_copy_to_stream($in, $out, $expected + 1);
        fclose($in);
        fclose($out);
        if ($written !== $expected) {
            @unlink($temp);
            throw new ModRequestError(400, "Stück $index muss $expected Bytes lang sein.");
        }
        rename($temp, "$dir/$index");

        $received = mod_received_list((string)$upload['received'] . ',' . $index);
        $pdo->prepare('UPDATE mod_uploads SET received = ?, updated_at = CURRENT_TIMESTAMP WHERE sha256 = ?')
            ->execute([implode(',', $received), $sha]);
        respond_json(200, ['received' => $received]);
    });
}

function action_mod_upload_complete(PDO $pdo): void {
    require_operator_key($pdo, true);
    mod_respond(static function () use ($pdo): void {
        $store = mod_store_dir();
        $sha = mod_path_param('sha256');
        $upload = mod_upload_row($pdo, $sha);
        $size = (int)$upload['size'];
        $missing = array_diff(range(0, max(0, mod_chunk_count($size, (int)$upload['chunk_size']) - 1)), mod_received_list((string)$upload['received']));
        if ($size > 0 && $missing) throw new ModRequestError(409, 'Es fehlen noch Stücke: ' . implode(', ', $missing));

        $ok = mod_assemble_upload($store, $sha, $size, (int)$upload['chunk_size']);
        mod_remove_dir(mod_upload_dir($store, $sha));
        $pdo->prepare('DELETE FROM mod_uploads WHERE sha256 = ?')->execute([$sha]);
        if (!$ok) throw new ModRequestError(422, 'Größe oder SHA-256 der zusammengesetzten Datei stimmen nicht. Bitte neu hochladen.');
        if (!mod_missing_files($pdo, [$sha => $size])) respond_json(200, ['ok' => true, 'sha256' => $sha]);
        $pdo->prepare('INSERT INTO mod_files (sha256, size) VALUES (?, ?)')->execute([$sha, $size]);
        respond_json(200, ['ok' => true, 'sha256' => $sha]);
    });
}

// Legt eine Version als Entwurf an. Ein Entwurf derselben Nummer wird ersetzt,
// eine veröffentlichte oder zurückgezogene Version nicht.
function action_mod_version_create(PDO $pdo): void {
    require_operator_key($pdo, true);
    mod_respond(static function () use ($pdo): void {
        $data = get_json_input();
        $mod_id = mod_path_param('mod_id');
        $version = trim((string)($data['version'] ?? ''));
        $channel = trim((string)($data['channel'] ?? ''));
        $notes = trim((string)($data['notes'] ?? ''));
        if (!mod_id_valid($mod_id)) throw new ModRequestError(400, 'Ungültige mod_id.');
        if (!mod_version_valid($version)) throw new ModRequestError(400, 'Die Versionsnummer darf nur Buchstaben, Ziffern, Punkt, Minus und Unterstrich enthalten.');
        if (!mod_channel_name_valid($channel)) throw new ModRequestError(400, 'Ungültiger Kanalname.');
        if (mb_strlen($notes) > 20000) throw new ModRequestError(400, 'Die Versionshinweise sind zu lang.');
        $manifest = mod_normalize_manifest(is_array($data['manifest'] ?? null) ? $data['manifest'] : []);

        $hashes = mod_manifest_mod_hashes($manifest);
        $missing = mod_missing_files($pdo, $hashes);
        if ($missing) throw new ModRequestError(409, count($missing) . ' Dateien fehlen noch auf dem Server.');

        $pdo->beginTransaction();
        // Die Nummer gilt je Mod über alle Kanäle. Steht sie mehrfach da (befördert),
        // kommt eine veröffentlichte oder zurückgezogene vor dem Entwurf und sperrt sie.
        $existing = $pdo->prepare("SELECT id, status FROM mod_versions WHERE mod_id = ? AND version = ? ORDER BY status = 'draft', id");
        $existing->execute([$mod_id, $version]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['status'] !== 'draft') {
            $pdo->rollBack();
            throw new ModRequestError(409, "Version $version gibt es schon.");
        }
        if ($row) $pdo->prepare('DELETE FROM mod_versions WHERE id = ?')->execute([$row['id']]);
        $channel_row = mod_channel_for($pdo, $mod_id, $channel);
        $pdo->prepare("INSERT INTO mod_versions
            (channel_id, mod_id, version, folder, base_folder, base_label, notes, manifest, mod_hashes, file_count, total_bytes, download_bytes, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'draft')")
            ->execute([
                $channel_row['id'], $mod_id, $version, $manifest['folder'], $manifest['base']['folder'], $manifest['base']['label'], $notes,
                gzencode(json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 6),
                implode(',', array_keys($hashes)),
                count($manifest['files']),
                array_sum(array_column($manifest['files'], 'size')),
                array_sum($hashes),
            ]);
        $pdo->commit();
        respond_json(200, ['ok' => true, 'mod_id' => $mod_id, 'version' => $version, 'channel' => $channel, 'status' => 'draft']);
    });
}

function action_mod_version_publish(PDO $pdo): void {
    require_operator_key($pdo, true);
    mod_respond(static function () use ($pdo): void {
        // Der Hub veröffentlicht den Entwurf, den er gerade angelegt hat.
        $stmt = $pdo->prepare("SELECT id FROM mod_versions WHERE mod_id = ? AND version = ? ORDER BY status = 'draft' DESC, id DESC LIMIT 1");
        $stmt->execute([mod_path_param('mod_id'), mod_path_param('version')]);
        $id = $stmt->fetchColumn();
        if ($id === false) throw new ModRequestError(404, 'Diese Version gibt es nicht.');
        respond_json(200, ['ok' => true, 'status' => 'published', 'discord_error' => mod_publish_version($pdo, (int)$id)]);
    });
}

// ---------------------------------------------------------------- Discord

// Nur Stabil geht in den News-Kanal, Testversionen sind für Tester mit Code.
const MOD_ANNOUNCED_CHANNEL = 'Stabil';

// Hinweise als kleines Markdown wie im Hub (src/notes.rs im Adapter): "# Titel" oder eine
// Zeile ganz in **...** beginnt einen Abschnitt, "- ", "* " oder "• " einen Punkt.
function mod_notes_blocks(string $notes): array {
    $blocks = [];
    foreach (preg_split('/\R/u', $notes) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^#{1,3} +(.+)$/u', $line, $m)) $blocks[] = ['heading', trim($m[1])];
        elseif (preg_match('/^\*\*(.+)\*\*$/u', $line, $m) && !str_contains($m[1], '**')) $blocks[] = ['heading', trim($m[1])];
        elseif (preg_match('/^[-*•] +(.+)$/u', $line, $m)) $blocks[] = ['point', trim($m[1])];
        else $blocks[] = ['text', $line];
    }
    return $blocks;
}

// Emoji vor Abschnitten, deren Überschrift mit einem dieser Wörter beginnt. Die Emojis liegen
// auf dem AUBPlus-Server; ein Webhook in einem anderen Server zeigt nur ihren Namen.
const MOD_SECTION_EMOJIS = [
    '<:aub_neu:1578766641192247417>' => ['neu', 'neue', 'neues', 'hinzugefügt'],
    '<:aub_geaendert:1578766593511526451>' => ['geändert', 'änderungen', 'angepasst'],
    '<:aub_behoben:1578766585773039708>' => ['behoben', 'fixes', 'bugfixes', 'fehlerbehebungen'],
    '<:aub_entfernt:1578766590902796411>' => ['entfernt'],
    '<:aub_hinweis:1578766582727966931>' => ['hinweis', 'hinweise', 'wichtig', 'achtung'],
];

function mod_section_title(string $title): string {
    $first = mb_strtolower(preg_split('/[^\p{L}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY)[0] ?? '');
    foreach (MOD_SECTION_EMOJIS as $emoji => $words) {
        if (in_array($first, $words, true)) return "$emoji $title";
    }
    return $title;
}

// Jeder Abschnitt wird ein Feld im Embed. Hinweise ohne Abschnitt bleiben eine Beschreibung.
function mod_announcement(string $name, string $version, string $notes): array {
    $embed = ['title' => "$name $version"];
    $intro = [];
    $sections = [];
    foreach (mod_notes_blocks($notes) as [$kind, $text]) {
        if ($kind === 'heading') {
            $sections[] = [$text, []];
            continue;
        }
        $line = $kind === 'point' ? "• $text" : $text;
        if ($sections) $sections[count($sections) - 1][1][] = $line;
        else $intro[] = $line;
    }
    if (!$sections) {
        // Eine Embed-Beschreibung fasst 4096 Zeichen.
        $embed['description'] = "**Changelog**\n" . mb_substr($notes, 0, 3900);
        $embed['color'] = 0xC8102E;
        return ['embeds' => [$embed]];
    }
    if ($intro) $embed['description'] = mb_substr(implode("\n", $intro), 0, 3900);
    $embed['color'] = 0xC8102E;
    // Discord: höchstens 25 Felder, Name 256 und Wert 1024 Zeichen, das Embed zusammen 6000.
    // Was darüber hinausgeht, fehlt im Post; im Hub steht der ganze Text.
    $budget = 6000 - mb_strlen($embed['title']) - mb_strlen($embed['description'] ?? '');
    $fields = [];
    foreach ($sections as [$title, $lines]) {
        $field_name = mb_substr(mod_section_title($title), 0, 256);
        foreach (mod_field_chunks($lines) as $value) {
            $cost = mb_strlen($field_name) + mb_strlen($value);
            if (count($fields) === 25 || $cost > $budget) break 2;
            $fields[] = ['name' => $field_name, 'value' => $value];
            $budget -= $cost;
            // Fortsetzung eines langen Abschnitts ohne zweite Überschrift.
            $field_name = "\u{200B}";
        }
    }
    $embed['fields'] = $fields;
    return ['embeds' => [$embed]];
}

// Feldwerte bis 1024 Zeichen, geteilt an Zeilengrenzen.
function mod_field_chunks(array $lines): array {
    if (!$lines) return ["\u{200B}"];
    $chunks = [];
    $current = '';
    foreach ($lines as $line) {
        $line = mb_substr($line, 0, 1024);
        $next = $current === '' ? $line : "$current\n$line";
        if (mb_strlen($next) > 1024) {
            $chunks[] = $current;
            $current = $line;
        } else {
            $current = $next;
        }
    }
    $chunks[] = $current;
    return $chunks;
}

// Null heißt gesendet. Ohne Webhook ist das ein Fehler: sonst meldet der Hub die Version
// als veröffentlicht, und niemand merkt, dass der Post fehlt. Die Fehlermeldung nennt
// nie die Webhook-Adresse, sie enthält den Token.
function mod_discord_post(array $message): ?string {
    $url = DISCORD_RELEASE_WEBHOOK;
    if ($url === '') return 'Auf dem Server ist kein DISCORD_RELEASE_WEBHOOK eingerichtet.';
    if (!function_exists('curl_init')) return 'PHP hat kein curl.';
    $curl = curl_init($url . (str_contains($url, '?') ? '&' : '?') . 'wait=true');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($message, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $body = curl_exec($curl);
    if ($body === false) return 'Discord nicht erreicht: ' . curl_error($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($status >= 200 && $status < 300) return null;
    return mb_substr("Discord antwortet $status " . trim((string)$body), 0, 500);
}

// Hub und Zentrale veröffentlichen beide hierüber. Gemeldet wird nur beim ersten
// Veröffentlichen, nicht nach Zurückziehen. Ein Discord-Fehler hält die
// Veröffentlichung nicht auf, er kommt zurück und bleibt an der Version stehen.
function mod_publish_version(PDO $pdo, int $id, ?callable $post = null): ?string {
    $first = $pdo->prepare("UPDATE mod_versions SET status = 'published', published_at = CURRENT_TIMESTAMP
        WHERE id = ? AND published_at IS NULL");
    $first->execute([$id]);
    if ($first->rowCount() === 0) {
        $pdo->prepare("UPDATE mod_versions SET status = 'published' WHERE id = ?")->execute([$id]);
        return null;
    }
    return mod_announce_version($pdo, $id, $post);
}

function mod_announce_version(PDO $pdo, int $id, ?callable $post = null): ?string {
    $stmt = $pdo->prepare('SELECT v.mod_id, v.version, v.notes, c.name AS channel, m.name AS mod_name
        FROM mod_versions v JOIN mod_channels c ON c.id = v.channel_id LEFT JOIN mods m ON m.mod_id = v.mod_id
        WHERE v.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['channel'] !== MOD_ANNOUNCED_CHANNEL) return null;
    $message = mod_announcement((string)($row['mod_name'] ?: $row['mod_id']), (string)$row['version'], (string)$row['notes']);
    $error = ($post ?? 'mod_discord_post')($message);
    if ($error !== null) error_log("Discord-Meldung zu {$row['mod_id']} {$row['version']} fehlgeschlagen: $error");
    $pdo->prepare('UPDATE mod_versions SET discord_error = ? WHERE id = ?')->execute([$error, $id]);
    return $error;
}

// ---------------------------------------------------------------- Zentrale

function mod_admin_releases(PDO $pdo): array {
    $channels = $pdo->query('SELECT id, mod_id, name, is_public, discord_role_id, created_at
        FROM mod_channels ORDER BY mod_id, is_public DESC, name')->fetchAll(PDO::FETCH_ASSOC);
    $versions = $pdo->query('SELECT id, channel_id, version, base_label, notes, status, file_count, total_bytes, download_bytes, created_at, published_at, discord_error
        FROM mod_versions ORDER BY created_at DESC, id DESC')->fetchAll(PDO::FETCH_ASSOC);
    $by_channel = [];
    foreach ($versions as $v) {
        $by_channel[(int)$v['channel_id']][] = [
            'id' => (int)$v['id'],
            'version' => (string)$v['version'],
            'base_label' => (string)$v['base_label'],
            'notes' => (string)$v['notes'],
            'status' => (string)$v['status'],
            'file_count' => (int)$v['file_count'],
            'total_bytes' => (int)$v['total_bytes'],
            'download_bytes' => (int)$v['download_bytes'],
            'created_at' => (string)$v['created_at'],
            'published_at' => $v['published_at'] !== null ? (string)$v['published_at'] : null,
            'discord_error' => $v['discord_error'] !== null ? (string)$v['discord_error'] : null,
        ];
    }
    $codes = [];
    foreach ($pdo->query('SELECT id, channel_id, label, created_at, last_used_at FROM mod_channel_codes ORDER BY created_at, id')->fetchAll(PDO::FETCH_ASSOC) as $c) {
        $codes[(int)$c['channel_id']][] = [
            'id' => (int)$c['id'],
            'label' => (string)$c['label'],
            'created_at' => (string)$c['created_at'],
            'last_used_at' => $c['last_used_at'] !== null ? (string)$c['last_used_at'] : null,
        ];
    }
    $names = [];
    foreach ($pdo->query('SELECT mod_id, name FROM mods WHERE name IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $m) $names[(string)$m['mod_id']] = (string)$m['name'];
    $store = $pdo->query('SELECT COUNT(*) AS files, COALESCE(SUM(size), 0) AS bytes FROM mod_files')->fetch(PDO::FETCH_ASSOC);
    return [
        'enabled' => MOD_STORE_DIR !== '' && DL_SIGNING_KEY !== '',
        'store' => ['files' => (int)$store['files'], 'bytes' => (int)$store['bytes']],
        'uploads' => (int)$pdo->query('SELECT COUNT(*) FROM mod_uploads')->fetchColumn(),
        'mod_names' => $names,
        'channels' => array_map(static fn(array $c): array => [
            'id' => (int)$c['id'],
            'mod_id' => (string)$c['mod_id'],
            'name' => (string)$c['name'],
            'public' => (bool)$c['is_public'],
            // Ältere Hubs lesen has_code.
            'has_code' => isset($codes[(int)$c['id']]),
            'codes' => $codes[(int)$c['id']] ?? [],
            'discord_role_id' => $c['discord_role_id'] !== null ? (string)$c['discord_role_id'] : null,
            'versions' => $by_channel[(int)$c['id']] ?? [],
        ], $channels),
    ];
}

function action_admin_mod_releases(PDO $pdo): void {
    require_operator_key($pdo, true);
    respond_json(200, mod_admin_releases($pdo));
}

function mod_channel_row(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare('SELECT * FROM mod_channels WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new ModRequestError(404, 'Den Kanal gibt es nicht.');
    return $row;
}

function mod_channel_name_free(PDO $pdo, string $mod_id, string $name, int $except = 0): void {
    if (!mod_channel_name_valid($name)) throw new ModRequestError(400, 'Der Kanalname darf Buchstaben, Ziffern, Leerzeichen, Punkt und Strich enthalten, höchstens 40 Zeichen.');
    $stmt = $pdo->prepare('SELECT id FROM mod_channels WHERE mod_id = ? AND LOWER(name) = LOWER(?) AND id <> ?');
    $stmt->execute([$mod_id, $name, $except]);
    if ($stmt->fetchColumn() !== false) throw new ModRequestError(409, "Den Kanal $name gibt es schon.");
}

// Öffentlich schalten, umbenennen oder die Discord-Rolle setzen.
function mod_channel_update(PDO $pdo, array $data): void {
    $id = (int)($data['channel_id'] ?? 0);
    $channel = mod_channel_row($pdo, $id);
    if (array_key_exists('public', $data)) {
        $pdo->prepare('UPDATE mod_channels SET is_public = ? WHERE id = ?')->execute([(bool)$data['public'] ? 1 : 0, $id]);
    }
    if (array_key_exists('name', $data)) {
        $name = trim((string)$data['name']);
        mod_channel_name_free($pdo, (string)$channel['mod_id'], $name, $id);
        $pdo->prepare('UPDATE mod_channels SET name = ? WHERE id = ?')->execute([$name, $id]);
    }
    if (array_key_exists('discord_role_id', $data)) {
        $role = trim((string)$data['discord_role_id']);
        if ($role !== '' && !preg_match('/^[0-9]{17,20}$/', $role)) throw new ModRequestError(400, 'Die Rollen-ID besteht aus 17 bis 20 Ziffern.');
        $pdo->prepare('UPDATE mod_channels SET discord_role_id = ? WHERE id = ?')->execute([$role === '' ? null : $role, $id]);
    }
}

function action_admin_mod_channel_update(PDO $pdo): void {
    require_operator_key($pdo);
    mod_respond(static function () use ($pdo): void {
        mod_channel_update($pdo, get_json_input());
        respond_json(200, ['ok' => true]);
    });
}

// Neue Kanäle sind privat, wie die, die ein Upload anlegt.
function mod_channel_create(PDO $pdo, string $mod_id, string $name): int {
    $mod_id = trim($mod_id);
    $name = trim($name);
    if (!mod_id_valid($mod_id)) throw new ModRequestError(400, 'Ungültige mod_id.');
    mod_channel_name_free($pdo, $mod_id, $name);
    $pdo->prepare('INSERT INTO mod_channels (mod_id, name, is_public) VALUES (?, ?, 0)')->execute([$mod_id, $name]);
    return (int)$pdo->lastInsertId();
}

function action_admin_mod_channel_create(PDO $pdo): void {
    require_operator_key($pdo);
    mod_respond(static function () use ($pdo): void {
        $data = get_json_input();
        respond_json(200, ['ok' => true, 'channel_id' => mod_channel_create($pdo, (string)($data['mod_id'] ?? ''), (string)($data['name'] ?? ''))]);
    });
}

// Der Code steht nur in dieser Antwort, gespeichert wird sein Hash.
function mod_code_create(PDO $pdo, int $channel_id, string $label): string {
    mod_channel_row($pdo, $channel_id);
    $label = trim($label);
    if ($label === '' || mb_strlen($label) > 60) throw new ModRequestError(400, 'Gib dem Code einen Namen, höchstens 60 Zeichen, z. B. den des Testers.');
    $code = mod_generate_code();
    $pdo->prepare('INSERT INTO mod_channel_codes (channel_id, label, code_hash) VALUES (?, ?, ?)')->execute([$channel_id, $label, mod_code_hash($code)]);
    return $code;
}

function action_admin_mod_code_create(PDO $pdo): void {
    require_operator_key($pdo);
    mod_respond(static function () use ($pdo): void {
        $data = get_json_input();
        respond_json(200, ['ok' => true, 'code' => mod_code_create($pdo, (int)($data['channel_id'] ?? 0), (string)($data['label'] ?? ''))]);
    });
}

function action_admin_mod_code_delete(PDO $pdo): void {
    require_operator_key($pdo);
    $stmt = $pdo->prepare('DELETE FROM mod_channel_codes WHERE id = ?');
    $stmt->execute([(int)(get_json_input()['code_id'] ?? 0)]);
    if ($stmt->rowCount() === 0) respond_json(404, ['error' => 'Den Code gibt es nicht mehr.']);
    respond_json(200, ['ok' => true]);
}

// Gilt für die Version in jedem Kanal, in den sie befördert wurde; eine schon
// gesendete Discord-Meldung bleibt, wie sie ist.
function mod_version_set_notes(PDO $pdo, int $id, string $notes): void {
    $notes = trim($notes);
    if (mb_strlen($notes) > 20000) throw new ModRequestError(400, 'Die Versionshinweise sind zu lang.');
    $row = $pdo->prepare('SELECT mod_id, version FROM mod_versions WHERE id = ?');
    $row->execute([$id]);
    $version = $row->fetch(PDO::FETCH_ASSOC);
    if (!$version) throw new ModRequestError(404, 'Die Version gibt es nicht mehr.');
    $pdo->prepare('UPDATE mod_versions SET notes = ? WHERE mod_id = ? AND version = ?')->execute([$notes, $version['mod_id'], $version['version']]);
}

function action_admin_mod_version_notes(PDO $pdo): void {
    require_operator_key($pdo);
    mod_respond(static function () use ($pdo): void {
        $data = get_json_input();
        mod_version_set_notes($pdo, (int)($data['version_id'] ?? 0), (string)($data['notes'] ?? ''));
        respond_json(200, ['ok' => true]);
    });
}

// Befördern: dieselbe Version mit denselben Dateien zusätzlich in einem anderen Kanal
// derselben Mod veröffentlichen. Nichts wird neu hochgeladen; Stabil meldet sich bei Discord.
function mod_version_copy(PDO $pdo, int $version_id, int $channel_id, ?callable $post = null): ?string {
    $stmt = $pdo->prepare('SELECT * FROM mod_versions WHERE id = ?');
    $stmt->execute([$version_id]);
    $source = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$source) throw new ModRequestError(404, 'Die Version gibt es nicht mehr.');
    if ($source['status'] !== 'published') throw new ModRequestError(409, 'Nur veröffentlichte Versionen lassen sich befördern.');
    $target = mod_channel_row($pdo, $channel_id);
    if ($target['mod_id'] !== $source['mod_id'] || (int)$target['id'] === (int)$source['channel_id']) {
        throw new ModRequestError(400, 'Befördern geht nur in einen anderen Kanal derselben Mod.');
    }
    $present = $pdo->prepare("SELECT version FROM mod_versions WHERE channel_id = ? AND status = 'published'");
    $present->execute([$channel_id]);
    foreach ($present->fetchAll(PDO::FETCH_COLUMN) as $other) {
        if ($other === $source['version']) throw new ModRequestError(409, "Version {$source['version']} steht schon in {$target['name']}.");
        // Der Katalog nimmt die zuletzt veröffentlichte; eine ältere würde neuere Hubs zurückstufen.
        if (version_compare((string)$other, (string)$source['version'], '>')) {
            throw new ModRequestError(409, "In {$target['name']} steht schon {$other}, neuer als {$source['version']}.");
        }
    }
    $pdo->prepare('DELETE FROM mod_versions WHERE channel_id = ? AND version = ?')->execute([$channel_id, $source['version']]);
    // Gleich veröffentlicht, damit kein halber Entwurf liegen bleibt, wenn die Discord-Meldung hängt.
    $pdo->prepare("INSERT INTO mod_versions
        (channel_id, mod_id, version, folder, base_folder, base_label, notes, manifest, mod_hashes, file_count, total_bytes, download_bytes, status, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'published', CURRENT_TIMESTAMP)")
        ->execute([
            $channel_id, $source['mod_id'], $source['version'], $source['folder'], $source['base_folder'], $source['base_label'],
            $source['notes'], $source['manifest'], $source['mod_hashes'], $source['file_count'], $source['total_bytes'], $source['download_bytes'],
        ]);
    return mod_announce_version($pdo, (int)$pdo->lastInsertId(), $post);
}

function action_admin_mod_version_copy(PDO $pdo): void {
    require_operator_key($pdo);
    mod_respond(static function () use ($pdo): void {
        $data = get_json_input();
        $error = mod_version_copy($pdo, (int)($data['version_id'] ?? 0), (int)($data['channel_id'] ?? 0));
        respond_json(200, ['ok' => true, 'discord_error' => $error]);
    });
}

// Rollen des Discord-Servers für die Auswahl am Kanal; ohne Bot eine leere Liste.
function mod_discord_roles(array $cfg, callable|string $http = 'discord_request'): array {
    if (!discord_login_ready($cfg)) return [];
    $reply = discord_bot_call($cfg, 'GET', '/guilds/' . rawurlencode($cfg['guild_id']) . '/roles', null, $http);
    if ($reply['status'] !== 200 || !is_array($reply['body'])) return [];
    $roles = array_filter($reply['body'], static fn($r): bool => is_array($r) && is_string($r['id'] ?? null)
        && $r['id'] !== $cfg['guild_id'] && empty($r['managed']));
    usort($roles, static fn(array $a, array $b): int => ((int)($b['position'] ?? 0)) <=> ((int)($a['position'] ?? 0)));
    return array_values(array_map(static fn(array $r): array => ['id' => $r['id'], 'name' => (string)($r['name'] ?? $r['id'])], $roles));
}

function action_admin_discord_roles(PDO $pdo): void {
    require_operator_key($pdo);
    respond_json(200, ['roles' => mod_discord_roles(discord_config())]);
}

function action_admin_mod_version_status(PDO $pdo): void {
    require_operator_key($pdo);
    $data = get_json_input();
    $status = (string)($data['status'] ?? '');
    if (!in_array($status, ['published', 'withdrawn'], true)) respond_json(400, ['error' => 'status muss published oder withdrawn sein.']);
    $id = (int)($data['version_id'] ?? 0);
    $error = null;
    if ($status === 'published') $error = mod_publish_version($pdo, $id);
    else $pdo->prepare("UPDATE mod_versions SET status = 'withdrawn' WHERE id = ?")->execute([$id]);
    respond_json(200, ['ok' => true, 'status' => $status, 'discord_error' => $error]);
}

function action_admin_mod_version_announce(PDO $pdo): void {
    require_operator_key($pdo);
    $stmt = $pdo->prepare("SELECT id FROM mod_versions WHERE id = ? AND status = 'published' AND discord_error IS NOT NULL");
    $stmt->execute([(int)(get_json_input()['version_id'] ?? 0)]);
    $id = $stmt->fetchColumn();
    if ($id === false) respond_json(409, ['error' => 'Für diese Version steht keine Discord-Meldung aus.']);
    $error = mod_announce_version($pdo, (int)$id);
    if ($error !== null) respond_json(502, ['error' => "Discord-Meldung fehlgeschlagen: $error"]);
    respond_json(200, ['ok' => true]);
}

// Die Dateien räumt der nächste cleanup-Lauf weg, sobald keine Version mehr auf sie zeigt.
function action_admin_mod_version_delete(PDO $pdo): void {
    require_operator_key($pdo);
    $stmt = $pdo->prepare('DELETE FROM mod_versions WHERE id = ?');
    $stmt->execute([(int)(get_json_input()['version_id'] ?? 0)]);
    if ($stmt->rowCount() === 0) respond_json(404, ['error' => 'Die Version gibt es nicht mehr.']);
    respond_json(200, ['ok' => true]);
}
