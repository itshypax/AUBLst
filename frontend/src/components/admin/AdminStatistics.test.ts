import { cleanup, fireEvent, render, screen } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AdminStatistics from './AdminStatistics.svelte';

const fetchMock = vi.fn();

function jsonResponse(body: unknown): Response {
  return { ok: true, status: 200, json: () => Promise.resolve(body) } as unknown as Response;
}

const payload = {
  enabled: true,
  days: 30,
  start: '2026-11-08',
  end: '2026-12-07',
  since: '2026-12-01 18:00:00',
  mods: [
    { id: 'AUBMP', name: 'AUBMP' },
    { id: 'AUBPlus', name: 'Auenburg+' },
  ],
  sessions: [
    { mod: 'AUBMP', started_at: '2026-12-07 10:00:00', minutes: 90, players: 2, events: 3 },
    { mod: 'AUBPlus', started_at: '2026-12-06 20:00:00', minutes: 30, players: 1, events: 1 },
  ],
  events: [
    { mod: 'AUBMP', day: '2026-12-07', hour: 10, count: 3 },
    { mod: 'AUBPlus', day: '2026-12-06', hour: 20, count: 1 },
  ],
  alarms: [{ mod: 'AUBMP', day: '2026-12-07', count: 4 }],
  keywords: [{ mod: 'AUBMP', name: 'Wohnungsbrand', count: 3, duration_sum: 1800, duration_count: 1, alarms: 4 }],
  vehicles: [{ mod: 'AUBMP', vehicle: '1_HLF_1', count: 4 }],
  previous: [],
};

beforeEach(() => {
  fetchMock.mockReset();
  fetchMock.mockImplementation((url: string) =>
    Promise.resolve(
      jsonResponse(url.includes('metrics_summary') ? { enabled: true, days_back: 30, days: [] } : payload),
    ),
  );
  vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

function kpi(label: string): string {
  const tile = [...document.querySelectorAll('.kpi')].find(
    (node) => node.querySelector('.label')?.textContent === label,
  );
  return tile?.querySelector('.value')?.textContent ?? '';
}

describe('Statistik in der Zentrale', () => {
  it('zeigt Kennzahlen, filtert nach Mod und lädt beim Zeitraum neu', async () => {
    render(AdminStatistics, { key: 'geheim' });

    await screen.findByText('Erfasst seit 01.12.2026');
    expect(kpi('Sitzungen')).toBe('2');
    expect(kpi('Ø Sitzungsdauer')).toBe('1 h 00 min');
    expect(screen.getByText('Spitzenzeit: Mo, 10 bis 11 Uhr (3 Einsätze)')).toBeTruthy();
    expect(screen.getByText('HLF')).toBeTruthy();

    await fireEvent.click(screen.getByRole('button', { name: 'Auenburg+' }));
    expect(kpi('Sitzungen')).toBe('1');
    expect(kpi('Einsätze')).toBe('1');

    await fireEvent.click(screen.getByRole('button', { name: '90 Tage' }));
    const bodies = fetchMock.mock.calls
      .filter((call) => String(call[0]).includes('statistics_summary'))
      .map((call) => JSON.parse(call[1].body));
    expect(bodies).toEqual([
      { operator_key: 'geheim', days: 30 },
      { operator_key: 'geheim', days: 90 },
    ]);
  });
});
