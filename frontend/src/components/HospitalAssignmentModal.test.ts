import { cleanup, render, screen, waitFor, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import HospitalAssignmentModal from './HospitalAssignmentModal.svelte';

const mocks = vi.hoisted(() => ({ api: vi.fn(), refreshState: vi.fn() }));

vi.mock('../lib/api', () => ({ api: mocks.api }));
vi.mock('../lib/polling', () => ({ refreshState: mocks.refreshState }));

beforeEach(() => {
  resetSessionData();
  app.sessionToken = 'demo';
  app.stateHealthy = true;
  app.lastSuccessfulSync = Date.now();
  app.vehicles = [{ id: 1, game_vehicle_id: '72_RTW_1', name: '72-RTW-1', type: 'RTW', modes: null, x: 0, y: 0, status: 7, assigned_player_id: null }];
  app.hospitals = [
    { id: 2, name: 'Hanseklinik', x: 3000, y: 4000, ward_total: 10, ward_available: 5, icu_total: 4, icu_available: 2 },
    { id: 3, name: 'Uniklinik', x: 10000, y: 0, ward_total: 12, ward_available: 6, icu_total: 6, icu_available: 3 },
  ];
  app.hospitalReservations = [{
    id: 9,
    vehicle_id: 1,
    hospital_id: 2,
    bed_type: 'ward',
    status: 'reserved',
    created_at: '2026-08-09 12:00:00',
    updated_at: '2026-08-09 12:00:00',
    arrived_at: null,
    game_vehicle_id: '72_RTW_1',
    vehicle_name: '72-RTW-1',
    hospital_name: 'Hanseklinik',
  }];
  app.hospitalAssignmentVehicleId = 1;
  mocks.api.mockResolvedValue({ ok: true });
});

afterEach(() => cleanup());

describe('Klinikzuweisung', () => {
  it('zeigt alle Entfernungen und hebt die nächste Klinik hervor', () => {
    render(HospitalAssignmentModal);

    const nearest = screen.getByText('500 m · Luftlinie (Fallback)');
    expect(nearest.classList.contains('nearest')).toBe(true);
    expect(screen.getByText('1,0 km · Luftlinie (Fallback)').classList.contains('nearest')).toBe(false);
  });

  it('bietet bei vollem Normalbereich das Intensivbett an, aber nie umgekehrt', async () => {
    const user = userEvent.setup();
    app.hospitals = [
      { id: 2, name: 'Hanseklinik', x: 3000, y: 4000, ward_total: 10, ward_available: 0, icu_total: 4, icu_available: 2 },
      { id: 3, name: 'Uniklinik', x: 10000, y: 0, ward_total: 12, ward_available: 6, icu_total: 6, icu_available: 0 },
      { id: 4, name: 'Krankenhaus Berg', x: 0, y: 9000, ward_total: 16, ward_available: 0, icu_total: 6, icu_available: 0 },
    ];
    app.hospitalReservations = [];
    render(HospitalAssignmentModal);

    const bed = (hospital: string, label: string) =>
      within(screen.getByText(hospital).closest('.hospital-row') as HTMLElement).getByRole('button', { name: new RegExp(label) });
    const hanseWard = bed('Hanseklinik', 'Normal');
    expect(hanseWard.hasAttribute('disabled')).toBe(false);
    expect(hanseWard.textContent).toContain('auf Intensiv');
    expect(bed('Uniklinik', 'Intensiv').hasAttribute('disabled')).toBe(true);
    expect(bed('Krankenhaus Berg', 'Normal').hasAttribute('disabled')).toBe(true);

    await user.click(hanseWard);
    await waitFor(() => expect(mocks.api).toHaveBeenCalledWith('hospital_reservation_set', { vehicle_id: 1, hospital_id: 2, bed_type: 'ward' }));
  });

  it('zeigt den Patientencode und sperrt Kliniken ohne den Fachbereich', () => {
    app.vehicles = [{ ...app.vehicles[0], patient_code: '410-1', patient_area: 'cath', patient_doctor: 1 }];
    app.hospitals = [
      { ...app.hospitals[0], areas: '{"int":{"total":4,"free":2},"cath":{"total":1,"free":1}}', fallback: 0 },
      { id: 4, name: 'Krankenhaus Berg', x: 0, y: 9000, ward_total: 16, ward_available: 8, icu_total: 6, icu_available: 3, areas: '{"int":{"total":6,"free":3}}', fallback: 0 },
      { id: 5, name: 'Krankenhaus Lichtenau', x: 0, y: 20000, ward_total: 16, ward_available: 8, icu_total: 6, icu_available: 3, areas: null, fallback: 1 },
    ];
    render(HospitalAssignmentModal);

    expect(screen.getByText('410-1 Herzinfarkt, Herzkatheter, Notarzt an Bord')).toBeTruthy();
    const row = (hospital: string) => screen.getByText(hospital).closest('.hospital-row') as HTMLElement;
    expect(within(row('Krankenhaus Berg')).getByText('Herzkatheter nicht vorhanden')).toBeTruthy();
    expect(within(row('Krankenhaus Berg')).getAllByRole('button').every((button) => button.hasAttribute('disabled'))).toBe(true);
    expect(within(row('Hanseklinik')).getByLabelText('1 von 1 frei')).toBeTruthy();
    expect(within(row('Krankenhaus Lichtenau')).getByRole('button', { name: /Normal/ }).hasAttribute('disabled')).toBe(false);
  });

  it('kann eine bestehende Zuweisung nachträglich aufheben', async () => {
    const user = userEvent.setup();
    render(HospitalAssignmentModal);

    expect(screen.getByRole('heading', { name: 'Klinikzuweisung ändern' })).toBeTruthy();
    await user.click(screen.getByRole('button', { name: 'Zuweisung aufheben' }));

    await waitFor(() => expect(mocks.api).toHaveBeenCalledWith('hospital_reservation_clear', { vehicle_id: 1 }));
  });
});
