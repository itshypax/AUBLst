import { describe, expect, it } from 'vitest';
import {
  BROWSER_EVENTS_LABEL,
  formatMinutes,
  kpiChange,
  statisticsCategories,
  statisticsHeatmap,
  statisticsKeywords,
  statisticsKpis,
  statisticsModShares,
  statisticsMods,
  statisticsSessionColumns,
  statisticsTrend,
  statisticsVehicleTypes,
  type StatisticsSummary,
} from './admin-statistics';

function summary(): StatisticsSummary {
  return {
    enabled: true,
    days: 7,
    start: '2026-12-01',
    end: '2026-12-07',
    since: '2026-11-28 18:00:00',
    mods: [
      { id: 'AUBMP', name: 'AUBMP' },
      { id: 'AUBPlus', name: 'Auenburg+' },
    ],
    sessions: [
      { mod: 'AUBPlus', started_at: '2026-12-06 20:00:00', minutes: 60, players: 1, events: 1 },
      { mod: 'AUBMP', started_at: '2026-12-07 10:00:00', minutes: 90, players: 2, events: 3 },
    ],
    events: [
      { mod: 'AUBMP', day: '2026-12-07', hour: 10, count: 3 },
      { mod: 'AUBPlus', day: '2026-12-06', hour: 20, count: 1 },
    ],
    alarms: [
      { mod: 'AUBMP', day: '2026-12-07', count: 6 },
      { mod: 'AUBPlus', day: '2026-12-06', count: 2 },
    ],
    keywords: [
      { mod: 'AUBMP', name: 'Wohnungsbrand', count: 2, duration_sum: 3600, duration_count: 2, alarms: 5 },
      { mod: 'AUBMP', name: null, count: 1, duration_sum: 0, duration_count: 0, alarms: 1 },
      { mod: 'AUBPlus', name: 'Wohnungsbrand', count: 1, duration_sum: 600, duration_count: 1, alarms: 2 },
    ],
    vehicles: [
      { mod: 'AUBMP', vehicle: '1_HLF_1', count: 3 },
      { mod: 'AUBMP', vehicle: '2_HLF_1', count: 2 },
      { mod: 'AUBMP', vehicle: 'FS_LST_SPERRUNG', count: 1 },
      { mod: 'AUBPlus', vehicle: '72_RTW_A', count: 2 },
    ],
    previous: [{ mod: 'AUBMP', sessions: 1, minutes: 60, players: 1, events: 2, alarms: 2 }],
  };
}

describe('Statistik der Zentrale', () => {
  it('färbt Mods nach ihrer Stelle in der Mod-Liste und nennt Sitzungen ohne Mod', () => {
    const s = summary();
    s.sessions.push({ mod: '', started_at: '2026-12-05 09:00:00', minutes: 5, players: 0, events: 0 });
    expect(statisticsMods(s).map((mod) => [mod.id, mod.label, mod.color])).toEqual([
      ['AUBMP', 'AUBMP', '#4c8dff'],
      ['AUBPlus', 'Auenburg+', '#c98024'],
      ['', 'Ohne Mod', '#9a9da4'],
    ]);
  });

  it('rechnet Kennzahlen je Mod und vergleicht mit dem Vorzeitraum', () => {
    const all = statisticsKpis(summary(), null);
    expect(all.map((kpi) => [kpi.label, kpi.value])).toEqual([
      ['Sitzungen', 2],
      ['Einsätze', 4],
      ['Fahrzeugalarme', 8],
      ['Ø Sitzungsdauer', 75],
      ['Ø Spieler je Sitzung', 1.5],
      ['Alarme je Einsatz', 2],
    ]);
    expect(kpiChange(all[1])).toBe(100);
    const plus = statisticsKpis(summary(), 'AUBPlus');
    expect(plus[0].value).toBe(1);
    expect(kpiChange(plus[0])).toBeNull();
  });

  it('füllt jeden Tag des Zeitraums und fasst Wochen ab Montag zusammen', () => {
    const days = statisticsTrend(summary(), null, 'events', 'day');
    expect(days).toHaveLength(7);
    expect(days[0].label).toBe('Di 01.12.');
    expect(days[6]).toMatchObject({ key: '2026-12-07', total: 3, values: { AUBMP: 3 } });
    const weeks = statisticsTrend(summary(), 'AUBPlus', 'sessions', 'week');
    expect(weeks.map((week) => [week.key, week.total])).toEqual([
      ['2026-11-30', 1],
      ['2026-12-07', 0],
    ]);
    expect(weeks[0].label).toBe('Woche ab 01.12.');
  });

  it('teilt Sitzungen, Einsätze und Alarme auf die Mods auf', () => {
    const [sessions, events] = statisticsModShares(summary());
    expect(sessions.parts.map((part) => part.percent)).toEqual([50, 50]);
    expect(events.parts.map((part) => part.count)).toEqual([3, 1]);
  });

  it('legt Einsätze nach Wochentag und Stunde ab', () => {
    const grid = statisticsHeatmap(summary(), null);
    expect(grid[0][10]).toBe(3);
    expect(grid[6][20]).toBe(1);
  });

  it('fasst Stichworte über Mods zusammen und rechnet Dauer und Alarme je Einsatz', () => {
    const rows = statisticsKeywords(summary(), null);
    expect(rows[0]).toMatchObject({
      name: 'Wohnungsbrand',
      count: 3,
      percent: 75,
      averageMinutes: 70 / 3,
      averageAlarms: 7 / 3,
    });
    expect(rows[1]).toMatchObject({ name: BROWSER_EVENTS_LABEL, averageMinutes: null });
    expect(statisticsCategories(summary(), null).map((entry) => [entry.label, entry.count])).toEqual([
      ['Brand', 3],
      ['Sonstige', 1],
    ]);
  });

  it('zählt Fahrzeugtypen ohne Aktionen', () => {
    expect(statisticsVehicleTypes(summary(), null)).toEqual([
      { type: 'HLF', count: 5 },
      { type: 'RTW', count: 2 },
    ]);
  });

  it('zeigt Sitzungen je Mod mit Gesamtspalte', () => {
    const columns = statisticsSessionColumns(summary());
    expect(columns.map((column) => column.label)).toEqual(['AUBMP', 'Auenburg+', 'Gesamt']);
    expect(columns[2]).toMatchObject({
      sessions: 2,
      averageMinutes: 75,
      longestMinutes: 90,
      multiplayerPercent: 50,
      eventsPerSession: 2,
    });
    expect(columns[2].eventsPerHour).toBeCloseTo(1.6);
  });

  it('schreibt Minuten lesbar', () => {
    expect(formatMinutes(45)).toBe('45 min');
    expect(formatMinutes(75)).toBe('1 h 15 min');
  });
});
