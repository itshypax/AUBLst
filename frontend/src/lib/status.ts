export const STATUS_LABELS: Readonly<Record<number, string>> = {
  0: 'Alarmiert',
  1: 'Einsatzbereit Funk',
  2: 'Einsatzbereit Wache',
  3: 'Einsatz übernommen',
  4: 'An Einsatzstelle',
  5: 'Sprechwunsch',
  6: 'Nicht einsatzbereit',
  7: 'Patient aufgenommen',
  8: 'Am Transportziel',
  9: 'Sonderstatus',
};

// Zusatz zur Anzeige: Sprechaufforderung für "3J". C hat Vorrang vor J.
// alarmFrom kommt weiter mit, die Anzeige zeigt aber nur "C" (Josua).
export interface StatusExtras {
  alarmFrom?: number | null;
  called?: boolean;
}

export function statusCode(value: number | string): number | null {
  if (String(value).trim().toUpperCase() === 'C') return 0;
  const code = Number(value);
  return Number.isFinite(code) ? code : null;
}

export function statusDisplay(value: number | string, extra: StatusExtras = {}): string {
  if (statusCode(value) === 0) return 'C';
  if (extra.called) return `${value}J`;
  return String(value);
}

export function statusLabel(value: number | string, extra: StatusExtras = {}): string {
  const code = statusCode(value);
  if (code !== 0 && extra.called) return 'Sprechaufforderung';
  return code === null ? `Status ${value}` : (STATUS_LABELS[code] ?? `Status ${statusDisplay(value)}`);
}

export function statusClass(value: number | string, called = false): string {
  const code = statusCode(value);
  if (code === null) return 'status-unknown';
  if (code === 0) return 'status-0';
  return called ? 'status-called' : `status-${code}`;
}

export interface CancelableVehicle {
  status: number | string;
  cancel_requested_at?: string | null;
}

// Abbruch in C: das Backend schickt ihn sofort und fasst bei Status 3 nach,
// bis dahin bleibt das Fahrzeug im Einsatz.
export function cancelPending(vehicle: CancelableVehicle): boolean {
  return statusCode(vehicle.status) === 0 && Boolean(vehicle.cancel_requested_at);
}

// "Einrücken lassen" in den Listen: auf Anfahrt und schon in C.
export function canSendHome(vehicle: CancelableVehicle): boolean {
  const code = statusCode(vehicle.status);
  return code === 3 || (code === 0 && !cancelPending(vehicle));
}
