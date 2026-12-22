import { app } from './state.svelte';

// Zentrale unter /admin/: Messwerte, Adapter-Log, Mods und Sitzungen, alles
// geschützt über OPERATOR_KEY. Der Schlüssel bleibt im sessionStorage des Tabs.

export const OPERATOR_KEY_STORAGE = 'operatorKey';

export const METRIC_LABELS = {
  events_created: 'Angelegte Einsätze',
  active_events: 'Sichtbare Einsätze',
  state_load_ms: 'Ladezeit des Zustands',
} as const;

export type MetricName = keyof typeof METRIC_LABELS;

export interface MetricAggregate {
  count: number;
  sum: number;
  average: number;
  max: number;
}

export interface MetricsDay {
  day: string;
  metrics: Partial<Record<MetricName, MetricAggregate>>;
}

export interface MetricsSummary {
  enabled: boolean;
  daysBack: number;
  days: MetricsDay[];
}

export class OperatorKeyError extends Error {}

export function loadOperatorKey(): string {
  try {
    return sessionStorage.getItem(OPERATOR_KEY_STORAGE) ?? '';
  } catch {
    return '';
  }
}

export function saveOperatorKey(key: string): void {
  try {
    if (key) sessionStorage.setItem(OPERATOR_KEY_STORAGE, key);
    else sessionStorage.removeItem(OPERATOR_KEY_STORAGE);
  } catch {
    // Ohne Speicher fragt die Seite den Schlüssel beim nächsten Laden erneut ab.
  }
}

let sessionExpired: (() => void) | null = null;

// Ohne Schlüssel kommt ein 403 nur von einer abgelaufenen oder entzogenen Discord-Anmeldung.
export function onSessionExpired(callback: (() => void) | null): void {
  sessionExpired = callback;
}

export async function operatorPost<T>(action: string, key: string, body: Record<string, unknown> = {}): Promise<T> {
  const res = await fetch(`${app.apiBase}?action=${action}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ operator_key: key, ...body }),
    cache: 'no-store',
  });
  const data = (await res.json().catch(() => null)) as (T & { error?: string }) | null;
  if (!res.ok) {
    const message = data?.error ?? `Serverfehler ${res.status}`;
    if (res.status === 403 && key === '') sessionExpired?.();
    throw res.status === 403 ? new OperatorKeyError(message) : new Error(message);
  }
  return (data ?? {}) as T;
}

export interface AdminWhoami {
  user: { name: string } | null;
  discord: boolean;
}

// Fragt nach der Discord-Sitzung (Cookie). Ein älterer Server kennt die Aktion nicht,
// dann bleibt es beim Schlüssel.
export async function fetchAdminWhoami(): Promise<AdminWhoami> {
  try {
    const data = await operatorPost<{ user?: { name?: string } | null; discord?: boolean }>('admin_whoami', '');
    return { user: data.user?.name ? { name: data.user.name } : null, discord: Boolean(data.discord) };
  } catch {
    return { user: null, discord: false };
  }
}

export async function adminLogout(): Promise<void> {
  await operatorPost('admin_logout', '');
}

export function discordLoginUrl(): string {
  return app.apiBase.replace(/api\.php$/, 'discord.php/admin');
}

export async function fetchMetricsSummary(key: string): Promise<MetricsSummary> {
  const data = await operatorPost<{ enabled?: boolean; days_back?: number; days?: MetricsDay[] }>('metrics_summary', key);
  return {
    enabled: Boolean(data?.enabled),
    daysBack: Number(data?.days_back ?? 30),
    days: Array.isArray(data?.days) ? data.days : [],
  };
}

// Adapter-Log aus session_log, gleicher Schlüssel: 24 Stunden, nach einem Absturz länger.
export const LOG_LEVEL_LABELS = { info: 'Info', good: 'OK', warn: 'Warnung', bad: 'Fehler' } as const;

export type LogLevel = keyof typeof LOG_LEVEL_LABELS;

export interface SessionLogEntry {
  id: number;
  session_id: number;
  created_at: string;
  level: LogLevel;
  text: string;
}

export interface SessionCrash {
  id: number;
  session_id: number;
  created_at: string;
  size: number;
}

export interface SessionLog {
  entries: SessionLogEntry[];
  limit: number;
  limited: boolean;
  crashes: SessionCrash[];
  crashKeepDays: number;
}

export interface SessionLogGroup {
  sessionId: number;
  entries: SessionLogEntry[];
  crashes: SessionCrash[];
  problems: number;
}

export async function fetchSessionLog(key: string): Promise<SessionLog> {
  const data = await operatorPost<{
    entries?: SessionLogEntry[];
    limit?: number;
    limited?: boolean;
    crashes?: SessionCrash[];
    crash_keep_days?: number;
  }>('session_log_list', key);
  return {
    entries: Array.isArray(data.entries) ? data.entries : [],
    limit: Number(data.limit ?? 0),
    limited: Boolean(data.limited),
    crashes: Array.isArray(data.crashes) ? data.crashes : [],
    crashKeepDays: Number(data.crash_keep_days ?? 0),
  };
}

export async function fetchSessionCrash(key: string, id: number): Promise<string> {
  return (await operatorPost<{ log: string }>('session_crash_get', key, { id })).log;
}

// Neueste Sitzung zuerst, Einträge darin in zeitlicher Folge. Sitzungen ohne
// Treffer für das gewählte Level fallen weg.
export function groupSessionLog(entries: SessionLogEntry[], level: LogLevel | '', crashes: SessionCrash[] = []): SessionLogGroup[] {
  const groups = new Map<number, SessionLogGroup>();
  for (const entry of [...entries].sort((a, b) => a.id - b.id)) {
    if (level && entry.level !== level) continue;
    let group = groups.get(entry.session_id);
    if (!group) groups.set(entry.session_id, (group = {
      sessionId: entry.session_id,
      entries: [],
      crashes: crashes.filter((crash) => crash.session_id === entry.session_id),
      problems: 0,
    }));
    group.entries.push(entry);
    if (entry.level === 'warn' || entry.level === 'bad') group.problems++;
  }
  return [...groups.values()].sort((a, b) => b.entries[b.entries.length - 1].id - a.entries[a.entries.length - 1].id);
}

// 2026-11-14 09:05:03 -> 14.11. 09:05:03
export function formatLogTime(value: string): string {
  const match = /^\d{4}-(\d{2})-(\d{2})[ T](\d{2}:\d{2}:\d{2})/.exec(value);
  return match ? `${match[2]}.${match[1]}. ${match[3]}` : value;
}

// Werte in Tagesreihenfolge (alt nach neu) für die Balken; fehlende Tage zählen 0.
export function metricSeries(days: MetricsDay[], name: MetricName, field: 'sum' | 'average' | 'max'): { day: string; value: number }[] {
  return [...days]
    .sort((a, b) => a.day.localeCompare(b.day))
    .map((entry) => ({ day: entry.day, value: entry.metrics[name]?.[field] ?? 0 }));
}

export function formatMetric(name: MetricName, value: number | undefined): string {
  if (value === undefined) return '–';
  if (name === 'state_load_ms') return `${Math.round(value)} ms`;
  return Number.isInteger(value) ? String(value) : value.toFixed(1);
}

// 2026-09-05 -> 05.09.
export function formatDay(day: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(day);
  return match ? `${match[3]}.${match[2]}.` : day;
}

// Mods: eine Zeile je Eintrag in der mods-Tabelle. Sitzungen legen fehlende
// Mods beim Verbinden selbst an, Name und Kartenbild kommen aus der Zentrale.
export type ModAssetSource = 'file' | 'database' | 'none';

export interface AdminMod {
  mod_id: string;
  name: string | null;
  sessions: number;
  updated_at: string;
  meters_per_world_unit: number;
  map_source: ModAssetSource;
  map_file: string | null;
  map_image_bytes: number;
  map_mime_type: string | null;
  routing_source: ModAssetSource;
  routing_nodes: number;
  routing_edges: number;
  routing_bma_zones: number;
}

export const MOD_ASSET_SOURCE_LABELS: Record<ModAssetSource, string> = {
  file: 'Datei',
  database: 'Datenbank',
  none: 'fehlt',
};

export const MOD_IMAGE_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];
export const MOD_IMAGE_MAX_BYTES = 16 * 1024 * 1024;

export async function fetchMods(key: string): Promise<AdminMod[]> {
  const data = await operatorPost<{ mods?: AdminMod[] }>('admin_mods', key);
  return Array.isArray(data.mods) ? data.mods : [];
}

export async function saveMod(
  key: string,
  mod: { mod_id: string; name: string; image?: { base64: string; mime: string } | null },
): Promise<void> {
  await operatorPost('mods_put', key, {
    mod_id: mod.mod_id,
    name: mod.name,
    ...(mod.image ? { image_base64: mod.image.base64, mime_type: mod.image.mime } : {}),
  });
}

export function readImageFile(file: File): Promise<{ base64: string; mime: string }> {
  if (!MOD_IMAGE_MIME_TYPES.includes(file.type)) {
    return Promise.reject(new Error('Erlaubt sind JPEG, PNG und WebP.'));
  }
  if (file.size > MOD_IMAGE_MAX_BYTES) {
    return Promise.reject(new Error(`Das Kartenbild ist größer als ${MOD_IMAGE_MAX_BYTES / 1024 / 1024} MB.`));
  }
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onerror = () => reject(new Error('Das Kartenbild ließ sich nicht lesen.'));
    reader.onload = () => {
      const result = String(reader.result ?? '');
      const comma = result.indexOf(',');
      resolve({ base64: comma === -1 ? result : result.slice(comma + 1), mime: file.type });
    };
    reader.readAsDataURL(file);
  });
}

export function formatBytes(bytes: number): string {
  if (bytes <= 0) return '–';
  if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} kB`;
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

// Der Routing-Editor liegt auf der Hauptseite und läuft nur lokal gegen die
// Dateien in backend/maps.
export function routingEditorUrl(modId: string): string {
  return `../?routing_editor=1&mod_id=${encodeURIComponent(modId)}`;
}

export interface AdminSession {
  id: number;
  token: string;
  mod_id: string | null;
  has_pin: boolean;
  created_at: string;
  last_activity_at: string;
  players: number;
  vehicles: number;
  open_events: number;
}

export interface AdminSessions {
  sessions: AdminSession[];
  limit: number;
  ttlSeconds: number;
}

export async function fetchSessions(key: string): Promise<AdminSessions> {
  const data = await operatorPost<{ sessions?: AdminSession[]; limit?: number; ttl_seconds?: number }>('admin_sessions', key);
  return {
    sessions: Array.isArray(data.sessions) ? data.sessions : [],
    limit: Number(data.limit ?? 0),
    ttlSeconds: Number(data.ttl_seconds ?? 0),
  };
}

export async function deleteSession(key: string, sessionId: number): Promise<void> {
  await operatorPost('admin_session_delete', key, { session_id: sessionId });
}

// Eine Sitzung gilt als still, sobald der Server sie beim nächsten Aufräumen
// löschen würde.
export function sessionIsStale(session: AdminSession, ttlSeconds: number, now = Date.now()): boolean {
  const activity = Date.parse(session.last_activity_at.replace(' ', 'T'));
  return Number.isFinite(activity) && now - activity > ttlSeconds * 1000;
}

// Downloads: Kanäle und Versionen des Mod-Servers. Hochgeladen wird mit
// AUBLstHub.exe --publish, hier stehen nur Freigabe, Zugangscode und Rückzug.
export type ModVersionStatus = 'draft' | 'published' | 'withdrawn';

export const MOD_VERSION_STATUS_LABELS: Record<ModVersionStatus, string> = {
  draft: 'Entwurf',
  published: 'Veröffentlicht',
  withdrawn: 'Zurückgezogen',
};

export interface AdminModVersion {
  id: number;
  version: string;
  base_label: string;
  notes: string;
  status: ModVersionStatus;
  file_count: number;
  total_bytes: number;
  download_bytes: number;
  created_at: string;
  published_at: string | null;
  /** Fehler der Discord-Meldung, bis sie doch gesendet ist. */
  discord_error: string | null;
}

export interface AdminModCode {
  id: number;
  label: string;
  created_at: string;
  last_used_at: string | null;
}

export interface AdminModChannel {
  id: number;
  mod_id: string;
  name: string;
  public: boolean;
  codes: AdminModCode[];
  /** Discord-Rolle, die den privaten Kanal öffnet. */
  discord_role_id: string | null;
  versions: AdminModVersion[];
}

export interface AdminModReleases {
  enabled: boolean;
  store: { files: number; bytes: number };
  uploads: number;
  mod_names: Record<string, string>;
  channels: AdminModChannel[];
}

export interface DiscordRole {
  id: string;
  name: string;
}

export async function fetchModReleases(key: string): Promise<AdminModReleases> {
  const data = await operatorPost<Partial<AdminModReleases>>('admin_mod_releases', key);
  return {
    enabled: Boolean(data.enabled),
    store: { files: Number(data.store?.files ?? 0), bytes: Number(data.store?.bytes ?? 0) },
    uploads: Number(data.uploads ?? 0),
    mod_names: data.mod_names && typeof data.mod_names === 'object' ? data.mod_names : {},
    channels: Array.isArray(data.channels) ? data.channels.map((c) => ({ ...c, codes: c.codes ?? [] })) : [],
  };
}

export async function fetchDiscordRoles(key: string): Promise<DiscordRole[]> {
  const data = await operatorPost<{ roles?: DiscordRole[] }>('admin_discord_roles', key);
  return Array.isArray(data.roles) ? data.roles : [];
}

export async function updateChannel(
  key: string,
  channelId: number,
  change: { public?: boolean; name?: string; discord_role_id?: string },
): Promise<void> {
  await operatorPost('admin_mod_channel_update', key, { channel_id: channelId, ...change });
}

export async function createChannel(key: string, modId: string, name: string): Promise<void> {
  await operatorPost('admin_mod_channel_create', key, { mod_id: modId, name });
}

// Der Server speichert nur den Hash, der Code steht einmal in dieser Antwort.
export async function createChannelCode(key: string, channelId: number, label: string): Promise<string> {
  const data = await operatorPost<{ code?: string }>('admin_mod_code_create', key, { channel_id: channelId, label });
  return String(data.code ?? '');
}

export async function deleteChannelCode(key: string, codeId: number): Promise<void> {
  await operatorPost('admin_mod_code_delete', key, { code_id: codeId });
}

export async function setModVersionStatus(key: string, versionId: number, status: 'published' | 'withdrawn'): Promise<void> {
  await operatorPost('admin_mod_version_status', key, { version_id: versionId, status });
}

export async function setModVersionNotes(key: string, versionId: number, notes: string): Promise<void> {
  await operatorPost('admin_mod_version_notes', key, { version_id: versionId, notes });
}

export async function copyModVersion(key: string, versionId: number, channelId: number): Promise<void> {
  await operatorPost('admin_mod_version_copy', key, { version_id: versionId, channel_id: channelId });
}

export async function resendModAnnouncement(key: string, versionId: number): Promise<void> {
  await operatorPost('admin_mod_version_announce', key, { version_id: versionId });
}

export async function deleteModVersion(key: string, versionId: number): Promise<void> {
  await operatorPost('admin_mod_version_delete', key, { version_id: versionId });
}

export type NotesBlock = { kind: 'heading' | 'item' | 'text'; text: string };

// Wie notes.rs im Hub: "# " bis "### " oder eine ganze Zeile **fett** beginnt einen
// Abschnitt, "- ", "* " und "• " einen Punkt.
export function parseNotes(notes: string): NotesBlock[] {
  return notes
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter((line) => line !== '')
    .map((line) => {
      const heading = /^#{1,3} (.*)$/.exec(line) ?? /^\*\*((?:(?!\*\*).)+)\*\*$/.exec(line);
      if (heading) return { kind: 'heading', text: heading[1].trim() };
      if (/^[-*•] /.test(line)) return { kind: 'item', text: line.slice(2).trim() };
      return { kind: 'text', text: line };
    });
}
