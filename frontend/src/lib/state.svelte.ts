import type {
  AdapterView,
  Assignment,
  ClockTime,
  EventItem,
  GlobalMessage,
  Hospital,
  HospitalReservation,
  LogRow,
  MapBounds,
  MapContentRect,
  MonitorHospitalCapacity,
  Player,
  Vehicle,
  VehicleStatusChange,
} from './types';
import { cloneRoutingConfig, DEFAULT_ROUTING_CONFIG, type RoutingConfig } from './routing';
import { normalizeSessionToken } from './session-token';
import { DEFAULT_MAP_STYLE, loadMapStyle, parseMapStyle, saveMapStyle, type MapStyle } from './map-style';
import {
  closeEventAcrossWindows,
  dispatchSelectionAcrossWindows,
  focusVehicleAcrossWindows,
  highlightAcrossWindows,
  openEventAcrossWindows,
} from './ui-sync';

export interface Notice {
  id: number;
  message: string;
  kind: 'success' | 'error';
}

export const app = $state({
  apiBase: '/backend/api.php',
  sessionToken: '',
  pin: '',
  connected: false,
  stateHealthy: false,
  logsHealthy: false,
  lastSuccessfulSync: null as number | null,
  lastSuccessfulLogPoll: null as number | null,
  // Null, solange der Adapter nichts meldet (vor Version 1.5 tut er das nie).
  adapter: null as AdapterView | null,
  sessionChanging: false,
  lastError: '',
  logError: '',
  mapBounds: { min_x: 0, min_y: 0, max_x: 1000, max_y: 1000 } as MapBounds,
  mapContentRect: null as MapContentRect | null,
  players: [] as Player[],
  vehicles: [] as Vehicle[],
  events: [] as EventItem[],
  assignments: [] as Assignment[],
  hospitals: [] as Hospital[],
  hospitalReservations: [] as HospitalReservation[],
  monitorHospitalCapacities: [] as MonitorHospitalCapacity[],
  monitorShowHospitalCapacity: false,
  // Nur im Alarmmonitor gefüllt (aus monitor_state); die Leitstelle liest die Logs.
  globalMessages: [] as GlobalMessage[],
  speechRequests: [] as LogRow[],
  clock: null as ClockTime | null,
  positionRevision: 0,
  modId: null as string | null,
  routingVersion: null as string | null,
  mapImageVersion: null as string | null,
  mapImageUrl: '',
  mapStyles: [] as string[],
  mapStyle: { ...DEFAULT_MAP_STYLE } as MapStyle,
  routing: cloneRoutingConfig(DEFAULT_ROUTING_CONFIG) as RoutingConfig,
  logs: [] as LogRow[],
  statusHistory: [] as VehicleStatusChange[],
  lastLogBatch: [] as number[],
  highlightedEventId: null as number | null,
  highlightedVehicleId: null as number | null,
  assignEvent: null as EventItem | null,
  currentEventHostedRemotely: false,
  dispatchVehicleIds: [] as number[],
  createEventPos: null as { x: number; y: number } | null,
  contextMenu: null as { x: number; y: number; vehicleId: number; eventId?: number } | null,
  focusPoint: null as { x: number; y: number; seq: number } | null,
  confirmDialog: null as { message: string; resolve: (ok: boolean) => void } | null,
  actionsOpen: false,
  sessionOverviewOpen: false,
  hospitalAssignmentVehicleId: null as number | null,
  soundEnabled: true,
  soundVolume: 0.7,
  soundProfile: 'standard',
  desktopNotifications: false,
  colorMode: 'dark' as 'dark' | 'light',
  notices: [] as Notice[],
});

let noticeId = 0;
const NOTICE_LIMIT = 4;
const NOTICE_MS = 4200;
const noticeTimers = new Map<number, number>();

// Meldungen stapeln sich unten rechts. Eine gleichlautende Meldung wird nicht
// doppelt gezeigt, sondern läuft von vorn; bei mehr als vier fällt die älteste raus.
export function showNotice(message: string, kind: 'success' | 'error' = 'success'): void {
  const existing = app.notices.find((item) => item.message === message && item.kind === kind);
  if (existing) {
    closeNotice(existing.id);
  }
  const id = ++noticeId;
  app.notices = [...app.notices, { message, kind, id }].slice(-NOTICE_LIMIT);
  for (const timer of [...noticeTimers.keys()]) {
    if (!app.notices.some((item) => item.id === timer)) {
      window.clearTimeout(noticeTimers.get(timer));
      noticeTimers.delete(timer);
    }
  }
  noticeTimers.set(id, window.setTimeout(() => closeNotice(id), NOTICE_MS));
}

export function closeNotice(id: number): void {
  window.clearTimeout(noticeTimers.get(id));
  noticeTimers.delete(id);
  app.notices = app.notices.filter((item) => item.id !== id);
}

// Löst Svelte-Proxys auf, etwa bevor ein Wert per postMessage verschickt wird.
export function plain<T>(value: T): T {
  return $state.snapshot(value) as T;
}

export function askConfirm(message: string): Promise<boolean> {
  return new Promise((resolve) => {
    app.confirmDialog = { message, resolve };
  });
}

export function answerConfirm(ok: boolean): void {
  app.confirmDialog?.resolve(ok);
  app.confirmDialog = null;
}

let focusSeq = 0;

function focusVehicleLocally(v: Vehicle): void {
  app.focusPoint = { x: v.x, y: v.y, seq: ++focusSeq };
  app.highlightedVehicleId = v.id;
}

function focusEventLocally(ev: EventItem): void {
  const x = Number(ev.x);
  const y = Number(ev.y);
  if (!Number.isFinite(x) || !Number.isFinite(y)) return;
  app.focusPoint = { x, y, seq: ++focusSeq };
}

export function focusVehicle(v: Vehicle): void {
  setHighlightedVehicle(v.id);
  if (focusVehicleAcrossWindows(v.id)) focusVehicleLocally(v);
}

export function focusVehicleFromSync(vehicleId: number): void {
  const vehicle = app.vehicles.find((item) => item.id === vehicleId);
  if (vehicle) focusVehicleLocally(vehicle);
}

export function assignedEventForVehicle(vehicleId: number): EventItem | undefined {
  const assignment = app.assignments.find((item) => Number(item.vehicle_id) === vehicleId);
  if (!assignment) return undefined;
  return app.events.find((event) => event.id === Number(assignment.event_id) && event.status === 'active');
}

export function openVehicleMenu(vehicleId: number, x: number, y: number, eventId?: number): void {
  app.contextMenu = { x, y, vehicleId, ...(eventId === undefined ? {} : { eventId }) };
}

export function closeVehicleMenu(): void {
  app.contextMenu = null;
}

export function initSettings(): void {
  const params = new URLSearchParams(location.search);
  app.apiBase = params.get('api_base') ?? localStorage.getItem('apiBase') ?? app.apiBase;
  app.sessionToken = normalizeSessionToken(
    params.get('session_token') ?? sessionStorage.getItem(tokenStorageKey(app.apiBase)),
  );
  app.pin = params.get('pin') ?? sessionStorage.getItem(pinStorageKey(app.apiBase, app.sessionToken)) ?? '';
  app.soundEnabled = localStorage.getItem('soundEnabled') !== 'false';
  const storedVolume = Number(localStorage.getItem('soundVolume'));
  app.soundVolume = Number.isFinite(storedVolume) ? Math.min(1, Math.max(0, storedVolume)) : 0.7;
  app.soundProfile = localStorage.getItem('soundProfile') ?? 'standard';
  app.desktopNotifications =
    localStorage.getItem('desktopNotifications') === 'true' &&
    typeof Notification !== 'undefined' &&
    Notification.permission === 'granted';
  app.colorMode = localStorage.getItem('colorMode') === 'light' ? 'light' : 'dark';
  app.mapStyle = loadMapStyle(MAP_STYLE_STORAGE);
  // Ausgelagerte Kartenfenster übernehmen die Auswahl aus der Kopfleiste sofort.
  window.addEventListener('storage', (event) => {
    if (event.key === MAP_STYLE_STORAGE) app.mapStyle = parseMapStyle(event.newValue);
  });
  document.documentElement.dataset.theme = app.colorMode;

  // Alte Versionen legten Zugangsdaten dauerhaft ab.
  localStorage.removeItem('sessionToken');
  localStorage.removeItem('pin');
  persistSettings();

  if (params.has('pin') || params.has('session_token')) {
    params.delete('pin');
    params.delete('session_token');
    const query = params.toString();
    history.replaceState(null, '', `${location.pathname}${query ? `?${query}` : ''}${location.hash}`);
  }
}

export function persistSettings(): void {
  localStorage.setItem('apiBase', app.apiBase);
  sessionStorage.removeItem('sessionToken');
  const tokenKey = tokenStorageKey(app.apiBase);
  if (app.sessionToken) sessionStorage.setItem(tokenKey, app.sessionToken);
  else sessionStorage.removeItem(tokenKey);
  const key = pinStorageKey(app.apiBase, app.sessionToken);
  if (app.pin) sessionStorage.setItem(key, app.pin);
  else sessionStorage.removeItem(key);
}

export function persistSoundSettings(): void {
  localStorage.setItem('soundEnabled', String(app.soundEnabled));
  localStorage.setItem('soundVolume', String(app.soundVolume));
  localStorage.setItem('soundProfile', app.soundProfile);
}

export function setColorMode(mode: 'dark' | 'light'): void {
  app.colorMode = mode;
  document.documentElement.dataset.theme = mode;
  localStorage.setItem('colorMode', mode);
}

const MAP_STYLE_STORAGE = 'mapStyle';

export function setMapStyle(style: MapStyle): void {
  app.mapStyle = style;
  saveMapStyle(MAP_STYLE_STORAGE, style);
}

function pinStorageKey(apiBase: string, token: string): string {
  let endpoint = apiBase;
  try {
    endpoint = new URL(apiBase, location.href).origin + new URL(apiBase, location.href).pathname;
  } catch {
    // Relative oder noch unvollständige Eingabe bleibt trotzdem getrennt gespeichert.
  }
  return `sessionPin:${endpoint}:${token}`;
}

function tokenStorageKey(apiBase: string): string {
  let endpoint = apiBase;
  try {
    const url = new URL(apiBase, location.href);
    endpoint = url.origin + url.pathname;
  } catch {
    // Noch unvollständige Eingaben bleiben trotzdem von anderen Zielen getrennt.
  }
  return `sessionToken:${endpoint}`;
}

export function resetSessionData(): void {
  if (app.mapImageUrl.startsWith('blob:')) URL.revokeObjectURL(app.mapImageUrl);
  app.connected = false;
  app.stateHealthy = false;
  app.logsHealthy = false;
  app.lastSuccessfulSync = null;
  app.lastSuccessfulLogPoll = null;
  app.adapter = null;
  app.lastError = '';
  app.logError = '';
  app.players = [];
  app.vehicles = [];
  app.events = [];
  app.assignments = [];
  app.hospitals = [];
  app.hospitalReservations = [];
  app.monitorHospitalCapacities = [];
  app.monitorShowHospitalCapacity = false;
  app.globalMessages = [];
  app.speechRequests = [];
  app.clock = null;
  app.positionRevision = 0;
  app.modId = null;
  app.routingVersion = null;
  app.mapImageVersion = null;
  app.mapStyles = [];
  app.mapImageUrl = '';
  app.routing = cloneRoutingConfig(DEFAULT_ROUTING_CONFIG);
  app.logs = [];
  app.statusHistory = [];
  app.lastLogBatch = [];
  app.highlightedEventId = null;
  app.highlightedVehicleId = null;
  app.assignEvent = null;
  app.currentEventHostedRemotely = false;
  app.dispatchVehicleIds = [];
  app.createEventPos = null;
  app.contextMenu = null;
  app.focusPoint = null;
  app.actionsOpen = false;
  app.sessionOverviewOpen = false;
  app.hospitalAssignmentVehicleId = null;
  app.mapContentRect = null;
  pendingSyncedEvent = null;
}

// Ab hier gilt der Zustand als zu alt, um daraus zu disponieren. Der
// Abfragetakt in polling.ts muss darunter bleiben, sonst sind die Aktionen
// zwischen zwei Abfragen gesperrt.
export const STALE_AFTER_MS = 10_000;

export function dataIsStale(now = Date.now()): boolean {
  return !app.lastSuccessfulSync || now - app.lastSuccessfulSync > STALE_AFTER_MS;
}

export function canWrite(): boolean {
  return Boolean(app.sessionToken && app.stateHealthy && !dataIsStale());
}

export function setHighlightedEvent(id: number | null): void {
  app.highlightedEventId = id;
  highlightAcrossWindows('event', id);
}

export function setHighlightedVehicle(id: number | null): void {
  app.highlightedVehicleId = id;
  highlightAcrossWindows('vehicle', id);
}

export function openAssign(ev: EventItem): void {
  if (ev.status !== 'active') return;
  const placement = openEventAcrossWindows(ev.id);
  setCurrentEvent(ev, placement.hostAvailable && !placement.hostedHere);
}

function setCurrentEvent(ev: EventItem, hostedRemotely: boolean): void {
  if (app.assignEvent?.id !== ev.id) app.dispatchVehicleIds = [];
  app.assignEvent = ev;
  app.currentEventHostedRemotely = hostedRemotely;
  focusEventLocally(ev);
}

export function toggleDispatchVehicle(vehicleId: number): void {
  setDispatchVehicleIds(
    app.dispatchVehicleIds.includes(vehicleId)
      ? app.dispatchVehicleIds.filter((id) => id !== vehicleId)
      : [...app.dispatchVehicleIds, vehicleId],
  );
}

export function setDispatchVehicleIds(vehicleIds: number[]): void {
  app.dispatchVehicleIds = [...vehicleIds];
  if (app.assignEvent) dispatchSelectionAcrossWindows(app.assignEvent.id, app.dispatchVehicleIds);
}

export function clearCurrentEvent(): void {
  clearCurrentEventLocally();
  closeEventAcrossWindows();
}

function clearCurrentEventLocally(): void {
  app.assignEvent = null;
  app.currentEventHostedRemotely = false;
  app.dispatchVehicleIds = [];
}

let pendingSyncedEvent: { eventId: number; hostedHere: boolean; vehicleIds: number[] } | null = null;

export function openEventFromSync(eventId: number, hostedHere: boolean, vehicleIds: number[] = []): void {
  const ev = eventById(eventId);
  if (!ev) {
    pendingSyncedEvent = { eventId, hostedHere, vehicleIds: [...vehicleIds] };
    return;
  }
  pendingSyncedEvent = null;
  setCurrentEvent(ev, !hostedHere);
  app.dispatchVehicleIds = [...vehicleIds];
}

export function reconcileSyncedEvent(): void {
  if (!pendingSyncedEvent) return;
  const pending = pendingSyncedEvent;
  const ev = eventById(pending.eventId);
  if (!ev) return;
  pendingSyncedEvent = null;
  setCurrentEvent(ev, !pending.hostedHere);
  app.dispatchVehicleIds = [...pending.vehicleIds];
}

export function closeEventFromSync(): void {
  pendingSyncedEvent = null;
  clearCurrentEventLocally();
}

export function setHighlightFromSync(entity: 'event' | 'vehicle', id: number | null): void {
  if (entity === 'event') app.highlightedEventId = id;
  else app.highlightedVehicleId = id;
}

export function setDispatchSelectionFromSync(eventId: number, vehicleIds: number[]): void {
  if (app.assignEvent?.id !== eventId) return;
  if (
    vehicleIds.length === app.dispatchVehicleIds.length &&
    vehicleIds.every((id, index) => id === app.dispatchVehicleIds[index])
  )
    return;
  app.dispatchVehicleIds = [...vehicleIds];
}

export function eventById(id: number): EventItem | undefined {
  return app.events.find((ev) => ev.id === id);
}
