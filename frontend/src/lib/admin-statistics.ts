import { operatorPost } from './admin';
import { eventCategory, isActionUnit, typeToken, type EventCategory } from './classify';
import { CATEGORY_META } from './statistics';
import type { Vehicle } from './types';

// Statistik der Zentrale: Der Server liefert Rohzählungen je Mod für den
// gewählten Zeitraum, gefiltert und summiert wird hier. So braucht der
// Mod-Filter keine neue Abfrage. Sitzungen ohne Mod tragen mod ''.

export const STATISTICS_RANGES = [
  { days: 7, label: '7 Tage' },
  { days: 30, label: '30 Tage' },
  { days: 90, label: '90 Tage' },
  { days: 365, label: '12 Monate' },
] as const;

// Farbe hängt an der Position des Mods in der Mod-Liste, nicht am Rang.
const MOD_COLORS = ['#4c8dff', '#c98024', '#a07cf0'];
const FALLBACK_COLOR = '#9a9da4';
const WEEKDAYS = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

export interface StatisticsSession {
  mod: string;
  started_at: string;
  minutes: number;
  players: number;
  events: number;
}
export interface StatisticsEventCount {
  mod: string;
  day: string;
  hour: number;
  count: number;
}
export interface StatisticsAlarmCount {
  mod: string;
  day: string;
  count: number;
}
export interface StatisticsKeyword {
  mod: string;
  name: string | null;
  count: number;
  duration_sum: number;
  duration_count: number;
  alarms: number;
}
export interface StatisticsVehicle {
  mod: string;
  vehicle: string;
  count: number;
}
export interface StatisticsPrevious {
  mod: string;
  sessions: number;
  minutes: number;
  players: number;
  events: number;
  alarms: number;
}

export interface StatisticsSummary {
  enabled: boolean;
  days: number;
  start: string;
  end: string;
  since: string | null;
  mods: { id: string; name: string }[];
  sessions: StatisticsSession[];
  events: StatisticsEventCount[];
  alarms: StatisticsAlarmCount[];
  keywords: StatisticsKeyword[];
  vehicles: StatisticsVehicle[];
  previous: StatisticsPrevious[];
}

export interface ModSeries {
  id: string;
  label: string;
  color: string;
}

// null = alle Mods
export type ModFilter = string | null;

type WithMod = { mod: string | null };

function rows<T extends WithMod>(value: unknown): T[] {
  return Array.isArray(value) ? (value as T[]).map((row) => ({ ...row, mod: row.mod ?? '' })) : [];
}

export async function fetchStatistics(key: string, days: number): Promise<StatisticsSummary> {
  const data = await operatorPost<Partial<StatisticsSummary>>('statistics_summary', key, { days });
  return {
    enabled: Boolean(data.enabled),
    days: Number(data.days ?? days),
    start: String(data.start ?? ''),
    end: String(data.end ?? ''),
    since: data.since ?? null,
    mods: Array.isArray(data.mods) ? data.mods : [],
    sessions: rows(data.sessions),
    events: rows(data.events),
    alarms: rows(data.alarms),
    keywords: rows(data.keywords),
    vehicles: rows(data.vehicles),
    previous: rows(data.previous),
  };
}

const matches = (filter: ModFilter) => (row: { mod: string }) => filter === null || row.mod === filter;
const sum = <T>(list: T[], value: (item: T) => number): number => list.reduce((total, item) => total + value(item), 0);

// Mods mit Daten im Zeitraum, in der Reihenfolge der Mod-Liste.
export function statisticsMods(s: StatisticsSummary): ModSeries[] {
  const seen = new Set([...s.sessions, ...s.events, ...s.alarms].map((row) => row.mod));
  const known = s.mods.map((mod, index) => ({
    id: mod.id,
    label: mod.name,
    color: MOD_COLORS[index] ?? FALLBACK_COLOR,
  }));
  const unknown = [...seen].filter((id) => !s.mods.some((mod) => mod.id === id)).sort();
  return [
    ...known.filter((mod) => seen.has(mod.id)),
    ...unknown.map((id) => ({ id, label: id || 'Ohne Mod', color: FALLBACK_COLOR })),
  ];
}

export interface Kpi {
  label: string;
  value: number;
  previous: number;
  format: 'count' | 'minutes' | 'decimal';
}

export function statisticsKpis(s: StatisticsSummary, filter: ModFilter): Kpi[] {
  const sessions = s.sessions.filter(matches(filter));
  const prev = s.previous.filter(matches(filter));
  const now = {
    sessions: sessions.length,
    minutes: sum(sessions, (x) => x.minutes),
    players: sum(sessions, (x) => x.players),
    events: sum(s.events.filter(matches(filter)), (x) => x.count),
    alarms: sum(s.alarms.filter(matches(filter)), (x) => x.count),
  };
  const before = {
    sessions: sum(prev, (x) => x.sessions),
    minutes: sum(prev, (x) => x.minutes),
    players: sum(prev, (x) => x.players),
    events: sum(prev, (x) => x.events),
    alarms: sum(prev, (x) => x.alarms),
  };
  const ratio = (a: number, b: number): number => (b ? a / b : 0);
  return [
    { label: 'Sitzungen', value: now.sessions, previous: before.sessions, format: 'count' },
    { label: 'Einsätze', value: now.events, previous: before.events, format: 'count' },
    { label: 'Fahrzeugalarme', value: now.alarms, previous: before.alarms, format: 'count' },
    {
      label: 'Ø Sitzungsdauer',
      value: ratio(now.minutes, now.sessions),
      previous: ratio(before.minutes, before.sessions),
      format: 'minutes',
    },
    {
      label: 'Ø Spieler je Sitzung',
      value: ratio(now.players, now.sessions),
      previous: ratio(before.players, before.sessions),
      format: 'decimal',
    },
    {
      label: 'Alarme je Einsatz',
      value: ratio(now.alarms, now.events),
      previous: ratio(before.alarms, before.events),
      format: 'decimal',
    },
  ];
}

// Ohne Vorzeitraum gibt es keinen Vergleich, statt "+100 %".
export function kpiChange(kpi: Kpi): number | null {
  return kpi.previous > 0 ? Math.round(((kpi.value - kpi.previous) / kpi.previous) * 100) : null;
}

function parseDay(day: string): Date {
  const [y, m, d] = day.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function dayString(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

// 2026-12-07 -> 07.12.
export function shortDay(day: string): string {
  return `${day.slice(8, 10)}.${day.slice(5, 7)}.`;
}

function weekday(day: string): number {
  return (parseDay(day).getDay() + 6) % 7;
}

function mondayOf(day: string): string {
  const date = parseDay(day);
  date.setDate(date.getDate() - weekday(day));
  return dayString(date);
}

export type TrendMetric = 'events' | 'sessions' | 'alarms';
export type TrendBucket = 'day' | 'week';

export interface TrendPoint {
  key: string;
  label: string;
  total: number;
  values: Record<string, number>;
}

export function statisticsTrend(
  s: StatisticsSummary,
  filter: ModFilter,
  metric: TrendMetric,
  bucket: TrendBucket,
): TrendPoint[] {
  if (!s.start || !s.end) return [];
  const points = new Map<string, TrendPoint>();
  const keyOf = (day: string): string => (bucket === 'week' ? mondayOf(day) : day);
  for (let date = parseDay(s.start); dayString(date) <= s.end; date.setDate(date.getDate() + 1)) {
    const key = keyOf(dayString(date));
    if (!points.has(key))
      points.set(key, {
        key,
        // Die erste Woche beginnt mitten in der Woche, wenn der Zeitraum es tut.
        label:
          bucket === 'week'
            ? `Woche ab ${shortDay(key < s.start ? s.start : key)}`
            : `${WEEKDAYS[weekday(key)]} ${shortDay(key)}`,
        total: 0,
        values: {},
      });
  }
  const source: { mod: string; day: string; count: number }[] =
    metric === 'sessions'
      ? s.sessions.map((x) => ({ mod: x.mod, day: x.started_at.slice(0, 10), count: 1 }))
      : metric === 'alarms'
        ? s.alarms
        : s.events;
  for (const row of source.filter(matches(filter))) {
    const point = points.get(keyOf(row.day));
    if (!point) continue;
    point.total += row.count;
    point.values[row.mod] = (point.values[row.mod] ?? 0) + row.count;
  }
  return [...points.values()];
}

export interface ModShare {
  label: string;
  total: number;
  parts: { mod: ModSeries; count: number; percent: number }[];
}

export function statisticsModShares(s: StatisticsSummary): ModShare[] {
  const mods = statisticsMods(s);
  const share = (label: string, list: { mod: string; count: number }[]): ModShare => {
    const total = sum(list, (x) => x.count);
    return {
      label,
      total,
      parts: mods.map((mod) => {
        const count = sum(
          list.filter((x) => x.mod === mod.id),
          (x) => x.count,
        );
        return { mod, count, percent: total ? Math.round((count / total) * 100) : 0 };
      }),
    };
  };
  return [
    share(
      'Sitzungen',
      s.sessions.map((x) => ({ mod: x.mod, count: 1 })),
    ),
    share('Einsätze', s.events),
    share('Fahrzeugalarme', s.alarms),
  ];
}

export const HEATMAP_WEEKDAYS = WEEKDAYS;

// Zeilen Mo bis So, Spalten 0 bis 23 Uhr.
export function statisticsHeatmap(s: StatisticsSummary, filter: ModFilter): number[][] {
  const grid = WEEKDAYS.map(() => Array<number>(24).fill(0));
  for (const row of s.events.filter(matches(filter))) grid[weekday(row.day)][row.hour] += row.count;
  return grid;
}

export interface CategoryCount {
  key: EventCategory;
  label: string;
  color: string;
  count: number;
  percent: number;
}

export function statisticsCategories(s: StatisticsSummary, filter: ModFilter): CategoryCount[] {
  const counts = new Map<EventCategory, number>();
  const list = s.keywords.filter(matches(filter));
  for (const row of list) {
    const key = eventCategory(row.name);
    counts.set(key, (counts.get(key) ?? 0) + row.count);
  }
  const total = sum(list, (x) => x.count);
  return [...counts]
    .map(([key, count]) => ({
      key,
      ...CATEGORY_META[key],
      count,
      percent: total ? Math.round((count / total) * 100) : 0,
    }))
    .sort((a, b) => b.count - a.count);
}

export interface KeywordRow {
  name: string;
  color: string;
  count: number;
  percent: number;
  averageMinutes: number | null;
  averageAlarms: number;
}

export const BROWSER_EVENTS_LABEL = 'Im Browser angelegt';

export function statisticsKeywords(s: StatisticsSummary, filter: ModFilter, limit = 10): KeywordRow[] {
  const list = s.keywords.filter(matches(filter));
  const total = sum(list, (x) => x.count);
  const byName = new Map<
    string,
    { name: string | null; count: number; durationSum: number; durationCount: number; alarms: number }
  >();
  for (const row of list) {
    const key = row.name ?? '';
    const entry = byName.get(key) ?? { name: row.name, count: 0, durationSum: 0, durationCount: 0, alarms: 0 };
    entry.count += row.count;
    entry.durationSum += row.duration_sum;
    entry.durationCount += row.duration_count;
    entry.alarms += row.alarms;
    byName.set(key, entry);
  }
  return [...byName.values()]
    .sort((a, b) => b.count - a.count || String(a.name).localeCompare(String(b.name)))
    .slice(0, limit)
    .map((entry) => ({
      name: entry.name ?? BROWSER_EVENTS_LABEL,
      color: entry.name === null ? FALLBACK_COLOR : CATEGORY_META[eventCategory(entry.name)].color,
      count: entry.count,
      percent: total ? Math.round((entry.count / total) * 100) : 0,
      averageMinutes: entry.durationCount ? entry.durationSum / entry.durationCount / 60 : null,
      averageAlarms: entry.alarms / entry.count,
    }));
}

// Fahrzeugtyp wie in der Leitstelle (1_HLF_1 -> HLF); Aktionen wie Sperrungen zählen nicht.
export function statisticsVehicleTypes(
  s: StatisticsSummary,
  filter: ModFilter,
  limit = 10,
): { type: string; count: number }[] {
  const counts = new Map<string, number>();
  for (const row of s.vehicles.filter(matches(filter))) {
    const vehicle = { game_vehicle_id: row.vehicle } as Vehicle;
    if (isActionUnit(vehicle)) continue;
    const type = typeToken(vehicle);
    counts.set(type, (counts.get(type) ?? 0) + row.count);
  }
  return [...counts]
    .map(([type, count]) => ({ type, count }))
    .sort((a, b) => b.count - a.count || a.type.localeCompare(b.type))
    .slice(0, limit);
}

export interface SessionColumn {
  label: string;
  sessions: number;
  averageMinutes: number;
  longestMinutes: number;
  multiplayerPercent: number;
  eventsPerSession: number;
  eventsPerHour: number;
}

export function statisticsSessionColumns(s: StatisticsSummary): SessionColumn[] {
  const column = (label: string, list: StatisticsSession[]): SessionColumn => {
    const minutes = sum(list, (x) => x.minutes);
    const events = sum(list, (x) => x.events);
    return {
      label,
      sessions: list.length,
      averageMinutes: list.length ? minutes / list.length : 0,
      longestMinutes: Math.max(0, ...list.map((x) => x.minutes)),
      multiplayerPercent: list.length ? Math.round((list.filter((x) => x.players > 1).length / list.length) * 100) : 0,
      eventsPerSession: list.length ? events / list.length : 0,
      eventsPerHour: minutes ? events / (minutes / 60) : 0,
    };
  };
  const mods = statisticsMods(s).filter((mod) => s.sessions.some((x) => x.mod === mod.id));
  const columns = mods.map((mod) =>
    column(
      mod.label,
      s.sessions.filter((x) => x.mod === mod.id),
    ),
  );
  return columns.length > 1 ? [...columns, column('Gesamt', s.sessions)] : columns;
}

// 75 -> 1 h 15 min
export function formatMinutes(value: number): string {
  const minutes = Math.round(value);
  if (minutes < 60) return `${minutes} min`;
  return `${Math.floor(minutes / 60)} h ${String(minutes % 60).padStart(2, '0')} min`;
}

export function formatDecimal(value: number): string {
  return value.toLocaleString('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
}

export function formatCount(value: number): string {
  return value.toLocaleString('de-DE');
}
