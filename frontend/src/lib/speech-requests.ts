import type { Assignment, EventItem, LogRow, Vehicle } from './types';

export interface SpeechRequestEntry {
  key: string;
  row: LogRow;
  rows: LogRow[];
  vehicle?: Vehicle;
  event?: EventItem;
  requestedAt: string;
  urgent: boolean;
  call: boolean;
}

export function isSpeechRequest(row: LogRow): boolean {
  const signal = row.message.trim().toLocaleLowerCase('de-DE').replace(/\s+/g, '');
  return (
    row.message.toLocaleLowerCase('de-DE').includes('sprechwunsch') ||
    row.long_message.toLocaleLowerCase('de-DE').includes('sprechwunsch') ||
    signal === '5' ||
    signal === 's5' ||
    signal === 'status5' ||
    signal === 'fms5'
  );
}

// Status 0 (dringender Sprechwunsch) und der Anruf eines Streifenwagens kommen
// als Sprechwunsch mit Priorität, damit Leitstellen ohne diese Prüfung ihn als
// normalen Sprechwunsch sehen.
function speechPriority(row: LogRow): unknown {
  if (!isSpeechRequest(row) || !row.meta) return undefined;
  try {
    return (JSON.parse(row.meta) as { priority?: unknown } | null)?.priority;
  } catch {
    return undefined;
  }
}

export function isUrgentSpeechRequest(row: LogRow): boolean {
  return speechPriority(row) === 'urgent';
}

export function isCallSpeechRequest(row: LogRow): boolean {
  return speechPriority(row) === 'call';
}

// Streifenwagen führt die Leitstelle nicht als Fahrzeug, es bleibt ihre Spiel-ID FuSTW_3.
export function speechRequestName(entry: SpeechRequestEntry): string {
  return (
    entry.vehicle?.name ||
    entry.vehicle?.game_vehicle_id ||
    (entry.row.entity_id ?? '').replace(/^FuSTW_(\d+)$/i, 'FuStW $1')
  );
}

function technicalIdentifier(value: string | null | undefined): string {
  return (value ?? '').trim().toLocaleLowerCase('de');
}

function appearsAsIdentifier(message: string, identifier: string): boolean {
  const parts = identifier
    .toLocaleLowerCase('de')
    .split(/[^a-z0-9äöüß]+/)
    .filter(Boolean);
  if (!parts.length) return false;
  const pattern = parts.map((part) => part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('[^a-z0-9äöüß]*');
  return new RegExp(`(^|[^a-z0-9äöüß])${pattern}($|[^a-z0-9äöüß])`, 'i').test(message);
}

export function speechRequestVehicle(row: LogRow, vehicles: Vehicle[]): Vehicle | undefined {
  const entity = technicalIdentifier(row.entity_id);
  if (entity) {
    const exact = vehicles.find((vehicle) => technicalIdentifier(vehicle.game_vehicle_id) === entity);
    if (exact) return exact;
  }

  const message = `${row.message} ${row.long_message}`;
  const candidates = vehicles
    .map((vehicle) => ({ vehicle, identifier: vehicle.game_vehicle_id }))
    .filter(({ identifier }) => Boolean(identifier))
    .sort((a, b) => b.identifier.length - a.identifier.length);
  return candidates.find(({ identifier }) => appearsAsIdentifier(message, identifier))?.vehicle;
}

function eventForRequest(
  row: LogRow,
  vehicle: Vehicle | undefined,
  events: EventItem[],
  assignments: Assignment[],
): EventItem | undefined {
  if (row.event_id != null) {
    const direct = events.find((event) => event.id === Number(row.event_id) && event.status === 'active');
    if (direct) return direct;
  }
  if (!vehicle) return undefined;
  const assignment = assignments.find((item) => Number(item.vehicle_id) === vehicle.id);
  return assignment
    ? events.find((event) => event.id === Number(assignment.event_id) && event.status === 'active')
    : undefined;
}

function requestTime(row: LogRow): string {
  return row.created_at || row.updated_at;
}

export function buildSpeechRequestEntries(
  logs: LogRow[],
  vehicles: Vehicle[],
  events: EventItem[],
  assignments: Assignment[],
): SpeechRequestEntry[] {
  const grouped = new Map<string, SpeechRequestEntry>();

  for (const row of logs) {
    if (row.state !== 'active' || !isSpeechRequest(row)) continue;
    const vehicle = speechRequestVehicle(row, vehicles);
    const occurrence = Number(row.occurrence_id) > 0
      ? `status:${Number(row.occurrence_id)}`
      : row.occurrence_id === 0
        ? 'legacy'
        : `log:${row.id}`;
    const key = vehicle
      ? `vehicle:${vehicle.id}:${occurrence}`
      : `message:${technicalIdentifier(row.entity_id) || row.id}:${occurrence}`;
    const existing = grouped.get(key);
    if (existing) {
      existing.rows.push(row);
      if (row.updated_at >= existing.row.updated_at) existing.row = row;
      if (requestTime(row) < existing.requestedAt) existing.requestedAt = requestTime(row);
      if (!existing.event) existing.event = eventForRequest(row, vehicle, events, assignments);
      if (isUrgentSpeechRequest(row)) existing.urgent = true;
      if (isCallSpeechRequest(row)) existing.call = true;
      continue;
    }
    grouped.set(key, {
      key,
      row,
      rows: [row],
      vehicle,
      event: eventForRequest(row, vehicle, events, assignments),
      requestedAt: requestTime(row),
      urgent: isUrgentSpeechRequest(row),
      call: isCallSpeechRequest(row),
    });
  }

  return [...grouped.values()].sort(
    (a, b) => Number(b.urgent) - Number(a.urgent) || a.requestedAt.localeCompare(b.requestedAt) || a.row.id - b.row.id,
  );
}

// Aufgerufene Fahrzeuge: offener Sprechwunsch, in der Leitstelle quittiert.
export function calledVehicleIds(rows: LogRow[], vehicles: Vehicle[]): Set<number> {
  const ids = new Set<number>();
  for (const row of rows) {
    if (row.state !== 'active' || !isSpeechRequest(row)) continue;
    if (!(row.acknowledged === true || Number(row.acknowledged) === 1)) continue;
    const vehicle = speechRequestVehicle(row, vehicles);
    if (vehicle) ids.add(vehicle.id);
  }
  return ids;
}
