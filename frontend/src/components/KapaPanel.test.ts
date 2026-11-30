import { cleanup, render, screen, within } from '@testing-library/svelte';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import KapaPanel from './KapaPanel.svelte';

const hospital = (id: number, name: string, areas: string | null, fallback = 0) => ({
  id, name, x: 0, y: 0, icu_total: 4, icu_available: 2, ward_total: 10, ward_available: 5, areas, fallback,
});

beforeEach(() => {
  resetSessionData();
  app.hospitals = [
    hospital(1, 'Uniklinik', null),
    hospital(2, 'Krankenhaus Berg', '{"int":{"total":6,"free":3},"trauma":{"total":6,"free":3},"icu":{"total":4,"free":1}}'),
    hospital(3, 'Krankenhaus Lichtenau', null, 1),
  ];
  app.vehicles = [{ id: 7, game_vehicle_id: '4_RTW_A', name: '4-RTW-A', type: 'RTW', modes: null, x: 0, y: 0, status: 7, assigned_player_id: null,
    patient_code: '310-1', patient_area: 'icu', patient_doctor: 1 }];
  app.hospitalReservations = [{
    id: 1, vehicle_id: 7, hospital_id: 2, bed_type: 'icu', status: 'reserved', area: 'icu', assigned_by: 'orgl',
    created_at: '', updated_at: '', arrived_at: null, game_vehicle_id: '4_RTW_A', vehicle_name: '4-RTW-A', hospital_name: 'Krankenhaus Berg',
  }];
});

afterEach(() => cleanup());

describe('KAPA', () => {
  it('zeigt die Ampel je Fachbereich nach Abzug der Anmeldungen', () => {
    render(KapaPanel);
    const berg = screen.getByText('Krankenhaus Berg').closest('tr') as HTMLElement;
    expect(within(berg).getByLabelText('Schockraum/Intensiv: 0 frei von 4').classList.contains('full')).toBe(true);
    expect(within(berg).getByLabelText('Internistisch: 3 frei von 6').classList.contains('ok')).toBe(true);
    expect(within(berg).getByLabelText('Herzkatheter: nicht vorhanden').classList.contains('none')).toBe(true);
    const lichtenau = screen.getByText('Krankenhaus Lichtenau').closest('tr') as HTMLElement;
    expect(within(lichtenau).getAllByText('immer')).toHaveLength(6);
    expect(within(screen.getByText('Uniklinik').closest('tr') as HTMLElement).getByText('keine KAPA-Daten')).toBeTruthy();
  });

  it('listet Anmeldungen mit Code, Notarzt und Herkunft', async () => {
    const user = userEvent.setup();
    render(KapaPanel);
    await user.click(screen.getByRole('tab', { name: /Anmeldungen/ }));
    const row = screen.getByText('4-RTW-A').closest('tr') as HTMLElement;
    const cells = [...row.querySelectorAll('td')].map((cell) => cell.textContent?.replace(/\s+/g, ' ').trim());
    expect(cells).toEqual(['4-RTW-A', '310-1 Polytrauma', 'ja', 'Krankenhaus Berg', 'Schockraum/Intensiv', 'OrgL', 'reserviert']);
  });
});
