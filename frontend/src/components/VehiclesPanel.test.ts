import { cleanup, render, screen, waitFor } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import type { Vehicle } from '../lib/types';
import VehiclesPanel from './VehiclesPanel.svelte';

function transport(id: number, suffix: string): Vehicle {
  return { id, game_vehicle_id: `72_RTW_${suffix}`, name: `72-RTW-${suffix}`, type: 'RTW', modes: null, x: 0, y: 0, status: 7, assigned_player_id: null };
}

function fireVehicle(id: number, station: number, type: string, status = 1): Vehicle {
  return { id, game_vehicle_id: `${station}_${type}_${id}`, name: `${type} ${id}`, type, modes: null, x: 0, y: 0, status, assigned_player_id: null };
}

beforeEach(() => {
  resetSessionData();
  app.vehicles = [transport(1, 'A'), transport(2, 'B')];
  app.hospitalReservations = [
    { id: 1, vehicle_id: 1, hospital_id: 1, bed_type: 'ward', status: 'reserved', created_at: '', updated_at: '', arrived_at: null, game_vehicle_id: '72_RTW_A', vehicle_name: '72-RTW-A', hospital_name: 'Uniklinik' },
    { id: 2, vehicle_id: 2, hospital_id: 2, bed_type: 'icu', status: 'reserved', created_at: '', updated_at: '', arrived_at: null, game_vehicle_id: '72_RTW_B', vehicle_name: '72-RTW-B', hospital_name: 'Krankenhaus Berg' },
  ];
});

afterEach(() => cleanup());

describe('Klinikziele in der Fahrzeugübersicht', () => {
  it('kennzeichnet Rettungswachen mit einer orangenen Linie', async () => {
    const user = userEvent.setup();
    render(VehiclesPanel);
    await user.click(screen.getByRole('tab', { name: /Rettungsdienst/ }));

    const header = screen.getByText('Rettungswache 72').closest('.group-header');
    expect(header?.classList.contains('rescue')).toBe(true);
  });

  it('bietet Fahrzeugaktionen nicht mehr über einen Drei-Punkte-Knopf an', async () => {
    const user = userEvent.setup();
    render(VehiclesPanel);
    await user.click(screen.getByRole('tab', { name: /Rettungsdienst/ }));

    expect(screen.queryByRole('button', { name: /Aktionen für/ })).toBeNull();
  });

  it('zeigt Normaltransporte blau ohne Zusatz und Intensivtransporte rot', async () => {
    const user = userEvent.setup();
    render(VehiclesPanel);
    await user.click(screen.getByRole('tab', { name: /Rettungsdienst/ }));

    const normal = screen.getByText('→ Uniklinik');
    const intensive = screen.getByText('→ Krankenhaus Berg · Intensiv');
    expect(normal.classList.contains('intensive')).toBe(false);
    expect(intensive.classList.contains('intensive')).toBe(true);
    expect(normal.closest('.vehicle-label')?.getAttribute('data-tooltip')).toContain('Ziel: Uniklinik');
    expect(normal.closest('.vehicle-label')?.getAttribute('data-tooltip')).not.toContain('72_RTW_A');
    expect(normal.closest('.vehicle-label')?.getAttribute('data-tooltip')).not.toContain('Normal');
    expect(intensive.closest('.vehicle-label')?.getAttribute('data-tooltip')).toContain('Ziel: Berg · Intensiv');
  });

  it('zeigt bei OrgL-Zuweisungen kein OrgL-Schild, das steht im FMS-Log', async () => {
    const user = userEvent.setup();
    app.hospitalReservations = [{ ...app.hospitalReservations[0], assigned_by: 'orgl' }, { ...app.hospitalReservations[1], assigned_by: 'dispatch' }];
    render(VehiclesPanel);
    await user.click(screen.getByRole('tab', { name: /Rettungsdienst/ }));

    expect(screen.getByText('→ Uniklinik')).toBeTruthy();
    expect(screen.queryByText('OrgL', { exact: true })).toBeNull();
  });

  it('zeigt das Ziel in Status 8 und entfernt es ab Status 1', async () => {
    const user = userEvent.setup();
    app.vehicles = [{ ...transport(1, 'A'), status: 8 }];
    app.hospitalReservations = [{ ...app.hospitalReservations[0], status: 'arrived', arrived_at: '2026-08-09 12:05:00' }];

    render(VehiclesPanel);
    await user.click(screen.getByRole('tab', { name: /Rettungsdienst/ }));

    expect(screen.getByText('→ Uniklinik')).toBeTruthy();

    app.vehicles = [{ ...transport(1, 'A'), status: 1 }];
    await waitFor(() => expect(screen.queryByText(/→ Uniklinik/)).toBeNull());
    expect(screen.getByText('72-RTW-A').closest('.vehicle-label')?.getAttribute('data-tooltip')).not.toContain('Ziel:');
  });
});

describe('Zugalarm in der Fahrzeugübersicht', () => {
  it('erscheint an den Hauptwachen nur bei einem offenen Einsatz', async () => {
    app.vehicles = [fireVehicle(1, 1, 'HLF'), fireVehicle(2, 2, 'HLF')];
    render(VehiclesPanel);

    expect(screen.queryByRole('button', { name: /Zugalarm Wache/ })).toBeNull();

    app.assignEvent = { id: 101, game_event_id: '101', name: 'Brand', x: 0, y: 0, status: 'active', created_by: 'game' };

    await waitFor(() => {
      expect(screen.getByRole('button', { name: 'Zugalarm Wache 1 für Einsatz 101 vormerken' })).toBeTruthy();
      expect(screen.getByRole('button', { name: 'Zugalarm Wache 2 für Einsatz 101 vormerken' })).toBeTruthy();
    });
  });

  it('merkt die verfügbaren Zugfahrzeuge der Wache vor', async () => {
    const user = userEvent.setup();
    app.vehicles = [
      fireVehicle(1, 1, 'HLF'),
      fireVehicle(2, 1, 'DLK'),
      fireVehicle(3, 1, 'ELW'),
      fireVehicle(4, 1, 'TLF'),
      fireVehicle(5, 1, 'LF', 3),
    ];
    app.assignEvent = { id: 101, game_event_id: '101', name: 'Brand', x: 0, y: 0, status: 'active', created_by: 'game' };
    app.dispatchVehicleIds = [99];
    render(VehiclesPanel);

    await user.click(screen.getByRole('button', { name: 'Zugalarm Wache 1 für Einsatz 101 vormerken' }));

    expect(app.dispatchVehicleIds).toEqual([99, 1, 2, 3, 4]);
  });
});

describe('Fahrzeugliste ohne Tabtrennung', () => {
  it('zeigt Feuerwehr und Rettungsdienst je Wache untereinander ohne Tabs', () => {
    app.vehicles = [
      fireVehicle(1, 1, 'HLF'),
      { ...transport(2, 'A'), game_vehicle_id: '1_RTW_A', name: '1-RTW-A' },
      transport(3, 'B'),
    ];
    render(VehiclesPanel, { props: { pinnedTab: 'all' } });

    expect(screen.queryByRole('tablist')).toBeNull();
    expect(screen.getByText('Alle Fahrzeuge')).toBeTruthy();
    const headers = [...document.querySelectorAll('.group-header')].map((header) => header.textContent?.replace(/\s+/g, ' ').trim());
    expect(headers).toEqual(['Wache 1 FW 1', 'Wache 1 RD 1', 'Rettungswache 72 RD 1']);
    expect(document.querySelectorAll('.group-header.fire')).toHaveLength(1);
    expect(document.querySelectorAll('.group-header.rescue')).toHaveLength(2);
  });
});

describe('Statusbadge mit Spielstatus und Sprechaufforderung', () => {
  it('zeigt C für ein alarmiertes Fahrzeug und 3J nach quittiertem Sprechwunsch', () => {
    app.vehicles = [
      { ...fireVehicle(1, 1, 'HLF', 0), alarm_from_status: 2 },
      fireVehicle(2, 1, 'DLK', 3),
    ];
    app.logs = [
      { id: 9, type: 'vehicle', entity_id: '1_DLK_2', event_id: null, message: 'Sprechwunsch', long_message: 'DLK 2 mit Sprechwunsch', state: 'active', acknowledged: 1, updated_at: '2026-09-06 10:00:00' },
    ];
    render(VehiclesPanel);

    expect(screen.getByText('C')).toBeTruthy();
    expect(screen.getByText('3J')).toBeTruthy();
    expect(screen.getByText('3J').classList.contains('status-called')).toBe(true);
  });

  it('lässt freie Fahrzeuge in den offenen Einsatz ziehen und zeigt die Statusdauer', () => {
    app.vehicles = [{ ...fireVehicle(1, 1, 'HLF', 2), status_since: new Date(Date.now() - 25 * 60_000).toISOString() }, fireVehicle(2, 1, 'DLK', 3)];
    app.assignEvent = { id: 9, game_event_id: '9', name: 'Brand', x: 0, y: 0, status: 'active', created_by: 'game' };
    render(VehiclesPanel);

    const free = screen.getByText('HLF 1').closest('.row');
    expect(free?.getAttribute('draggable')).toBe('true');
    expect(screen.getByText('DLK 2').closest('.row')?.getAttribute('draggable')).toBeNull();
    expect(free?.querySelector('.status-badge')?.getAttribute('aria-label')).toBe('Einsatzbereit Wache seit 25 Min.');
  });
});
