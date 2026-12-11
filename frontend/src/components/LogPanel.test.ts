import { cleanup, render, screen } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import LogPanel from './LogPanel.svelte';

beforeEach(() => {
  resetSessionData();
  app.sessionToken = 'demo';
  app.stateHealthy = true;
  app.lastSuccessfulSync = Date.now();
  app.vehicles = [{ id: 4, game_vehicle_id: '4_RTW_B', name: '4-RTW-B', type: 'RTW', modes: null, x: 0, y: 0, status: 5, assigned_player_id: null }];
  app.logs = [{
    id: 22,
    type: 'vehicle',
    entity_id: '4_RTW_B',
    event_id: 1034,
    message: 'Sprechwunsch',
    long_message: 'Florian Auenburg 4-RTW-B mit Sprechwunsch',
    state: 'active',
    updated_at: '2026-08-09 20:45:00',
  }];
});

afterEach(() => cleanup());

describe('FMS-Log', () => {
  it('zeigt Sprechwünsche nur als Eintrag in der Chronologie', () => {
    render(LogPanel);

    expect(screen.getByText('4-RTW-B')).toBeTruthy();
    expect(screen.queryByText('4_RTW_B')).toBeNull();
    expect(screen.getByText('Florian Auenburg 4-RTW-B mit Sprechwunsch')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /Klinik .* zuweisen/ })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Einsatz öffnen' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Meldung abarbeiten' })).toBeNull();
  });

  it('kennzeichnet abgearbeitete Sprechwünsche weiterhin im Verlauf', () => {
    app.logs = [{ ...app.logs[0], state: 'inactive' }];
    render(LogPanel);

    expect(screen.getByLabelText('Abgearbeitet')).toBeTruthy();
  });

  it('behält die Aktionen für andere Funkmeldungen bei', () => {
    app.logs = [{
      ...app.logs[0],
      message: 'Rückmeldung',
      long_message: 'Fahrzeug meldet Einsatzstelle erreicht',
    }];
    render(LogPanel);

    expect(screen.getByRole('button', { name: 'Einsatz öffnen' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Meldung abarbeiten' })).toBeTruthy();
  });

  it('führt Statuswechsel mit Uhrzeit, Fahrzeugname und Badge auf', () => {
    app.statusHistory = [{ id: 8, game_vehicle_id: '4_RTW_B', vehicle_name: '4-RTW-B', status: 5, created_at: '2026-08-09 20:46:00' }];
    render(LogPanel);

    expect(screen.getByRole('heading', { name: 'FMS-Log' })).toBeTruthy();
    expect(screen.getByText('20:46')).toBeTruthy();
    expect(screen.getByLabelText('Sprechwunsch').textContent).toBe('5');
  });

  it('filtert nach Fahrzeug und Text und sortiert wählbar', async () => {
    const user = userEvent.setup();
    app.statusHistory = [
      { id: 8, game_vehicle_id: '10_RTW_A', vehicle_name: '10-RTW-1', status: 3, created_at: '2026-08-09 20:44:00' },
      { id: 9, game_vehicle_id: '2_ELW_A', vehicle_name: '2-ELW-1', status: 1, created_at: '2026-08-09 20:46:00' },
    ];
    render(LogPanel);
    const order = () => [...document.querySelectorAll('.row .entity')].map((node) => node.textContent);

    expect(order()).toEqual(['2-ELW-1', '4-RTW-B', '10-RTW-1']);
    await user.selectOptions(screen.getByRole('combobox', { name: 'FMS-Log sortieren' }), 'oldest');
    expect(order()).toEqual(['10-RTW-1', '4-RTW-B', '2-ELW-1']);
    await user.selectOptions(screen.getByRole('combobox', { name: 'FMS-Log sortieren' }), 'vehicle');
    expect(order()).toEqual(['2-ELW-1', '4-RTW-B', '10-RTW-1']);
    await user.selectOptions(screen.getByRole('combobox', { name: 'FMS-Log sortieren' }), 'status');
    expect(order()).toEqual(['2-ELW-1', '10-RTW-1', '4-RTW-B']);

    const search = screen.getByRole('textbox', { name: 'FMS-Log filtern' });
    await user.type(search, 'sprechwunsch');
    expect(order()).toEqual(['4-RTW-B']);
    await user.clear(search);
    await user.type(search, '10-rtw');
    expect(order()).toEqual(['10-RTW-1']);
    await user.clear(search);
    await user.type(search, 'xyz');
    expect(screen.getByText('Keine passenden FMS-Einträge')).toBeTruthy();
  });

  it('markiert Funkmeldungen ohne Status mit ihrer Art und Lagemeldungen mit Absender', () => {
    app.logs = [
      app.logs[0],
      { id: 23, type: 'global', entity_id: '', event_id: null, message: '&#x1F6A2', long_message: 'Schiffsverkehr gesperrt', state: 'active', updated_at: '2026-08-09 20:46:00' },
    ];
    render(LogPanel);

    expect(screen.getByLabelText('Meldungsart: Sprechwunsch')).toBeTruthy();
    expect(screen.getByLabelText('Meldungsart: Schiffsverkehr').classList).toContain('status-badge');
    expect(screen.getByText('Lage')).toBeTruthy();
  });
});
