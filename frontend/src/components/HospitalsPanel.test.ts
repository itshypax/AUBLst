import { cleanup, render, screen, within } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import type { Vehicle } from '../lib/types';
import HospitalsPanel from './HospitalsPanel.svelte';

const hospital = (id: number, name: string) => ({
  id,
  name,
  x: 0,
  y: 0,
  icu_total: 4,
  icu_available: 2,
  ward_total: 10,
  ward_available: 5,
});

beforeEach(() => {
  resetSessionData();
  app.hospitals = [hospital(1, 'Uniklinik'), hospital(2, 'Hanseklinik'), hospital(3, 'Berg'), hospital(4, 'Lichtenau'), hospital(5, 'D. Hansen Klinik')];
});

afterEach(() => cleanup());

describe('Krankenhäuser', () => {
  it('zeigt zwei freie Betten gelb und drei freie Betten grün', () => {
    app.hospitals = [{ ...hospital(1, 'Uniklinik'), ward_available: 2, icu_available: 3 }];
    render(HospitalsPanel);

    const row = screen.getByText('Uniklinik').closest('.hospital') as HTMLElement;
    const normal = within(row).getByText('Normal').closest('.bed') as HTMLElement;
    const intensiv = within(row).getByText('Intensiv').closest('.bed') as HTMLElement;
    expect(normal.querySelector('.available')?.classList.contains('low')).toBe(true);
    expect(intensiv.querySelector('.available')?.classList.contains('ok')).toBe(true);
  });

  it('zeigt Richtung und Kartenlage passend zum Krankenhaus', () => {
    render(HospitalsPanel);

    const expected = [
      ['Uniklinik', 'Nordwest', true],
      ['Hanseklinik', 'Südost', true],
      ['D. Hansen Klinik', 'Südost', true],
      ['Berg', 'West', false],
      ['Lichtenau', 'Ost', false],
    ] as const;

    for (const [name, direction, onMap] of expected) {
      const row = screen.getByText(name).closest('.hospital');
      expect(row).not.toBeNull();
      expect(within(row as HTMLElement).getByText(direction)).toBeTruthy();
      expect(within(row as HTMLElement).queryByLabelText('Auf der Karte') !== null).toBe(onMap);
      expect(within(row as HTMLElement).queryByText('Karte')).toBeNull();
      expect(
        within(row as HTMLElement)
          .getByText(direction)
          .closest('.hospital-meta'),
      ).not.toBeNull();
    }
  });

  it('zieht vorgemerkte Betten sichtbar vom gemeldeten Bestand ab', () => {
    app.hospitalReservations = [
      {
        id: 1,
        vehicle_id: 77,
        hospital_id: 1,
        bed_type: 'ward',
        status: 'reserved',
        created_at: '2026-08-09 12:00:00',
        updated_at: '2026-08-09 12:00:00',
        arrived_at: null,
        game_vehicle_id: '72_RTW_1',
        vehicle_name: '72-RTW-1',
        hospital_name: 'Uniklinik',
      },
    ];
    render(HospitalsPanel);

    const row = screen.getByText('Uniklinik').closest('.hospital') as HTMLElement;
    const normalBed = within(row).getByText('Normal').closest('.bed') as HTMLElement;
    expect(within(normalBed).getByText('4')).toBeTruthy();
    expect(within(normalBed).getByText('frei', { exact: true })).toBeTruthy();
    expect(within(normalBed).getByText('von 10')).toBeTruthy();
    expect(within(normalBed).queryByText('(−1)')).toBeNull();
    expect(within(normalBed).queryByText('1 vorgemerkt')).toBeNull();
    expect(normalBed.getAttribute('data-tooltip')).toBe('Normal: 4/10 frei · 1 vorgemerkt');
    expect(row.querySelector('.reserved')).not.toBeNull();
  });

  it('zeigt eine Überbelegung rot mit Betrag und nennt die Vormerkungen des OrgL', () => {
    app.hospitals = [{ ...hospital(1, 'Uniklinik'), ward_available: 0 }];
    const reservation = (id: number, assigned_by: 'dispatch' | 'orgl') => ({
      id,
      vehicle_id: 70 + id,
      hospital_id: 1,
      bed_type: 'ward' as const,
      status: 'reserved' as const,
      created_at: '',
      updated_at: '',
      arrived_at: null,
      game_vehicle_id: `7${id}_RTW_1`,
      vehicle_name: `7${id}-RTW-1`,
      hospital_name: 'Uniklinik',
      assigned_by,
    });
    app.hospitalReservations = [reservation(1, 'orgl'), reservation(2, 'dispatch')];
    render(HospitalsPanel);

    const row = screen.getByText('Uniklinik').closest('.hospital') as HTMLElement;
    const normalBed = within(row).getByText('Normal').closest('.bed') as HTMLElement;
    expect(normalBed.classList.contains('over')).toBe(true);
    expect(within(normalBed).getByText('2')).toBeTruthy();
    expect(within(normalBed).getByText('überbelegt', { exact: true })).toBeTruthy();
    expect(normalBed.getAttribute('data-tooltip')).toBe('Normal: 2 überbelegt von 10 · 2 vorgemerkt, davon 1 vom OrgL');
  });

  it('ignoriert eine alte Ankunft, sobald das Fahrzeug wieder Status 1 hat', () => {
    app.vehicles = [
      {
        id: 77,
        game_vehicle_id: '74_RTW_B',
        name: '74-RTW-B',
        type: 'RTW',
        modes: null,
        x: 0,
        y: 0,
        status: 1,
        assigned_player_id: null,
      } satisfies Vehicle,
    ];
    app.hospitalReservations = [
      {
        id: 2,
        vehicle_id: 77,
        hospital_id: 1,
        bed_type: 'ward',
        status: 'arrived',
        created_at: '2026-08-09 12:00:00',
        updated_at: '2026-08-09 12:05:00',
        arrived_at: '2026-08-09 12:05:00',
        game_vehicle_id: '74_RTW_B',
        vehicle_name: '74-RTW-B',
        hospital_name: 'Uniklinik',
      },
    ];
    render(HospitalsPanel);

    const row = screen.getByText('Uniklinik').closest('.hospital') as HTMLElement;
    const normalBed = within(row).getByText('Normal').closest('.bed') as HTMLElement;
    expect(within(normalBed).getByText('5')).toBeTruthy();
    expect(within(normalBed).getByText('von 10')).toBeTruthy();
    expect(row.querySelector('.reserved')).toBeNull();
    expect(normalBed.getAttribute('data-tooltip')).toBe('Normal: 5/10 frei');
  });

  it('berücksichtigt eine noch nicht bestätigte Ankunft in Status 8', () => {
    app.vehicles = [
      {
        id: 77,
        game_vehicle_id: '74_RTW_B',
        name: '74-RTW-B',
        type: 'RTW',
        modes: null,
        x: 0,
        y: 0,
        status: 8,
        assigned_player_id: null,
      } satisfies Vehicle,
    ];
    app.hospitalReservations = [
      {
        id: 2,
        vehicle_id: 77,
        hospital_id: 1,
        bed_type: 'ward',
        status: 'arrived',
        created_at: '2026-08-09 12:00:00',
        updated_at: '2026-08-09 12:05:00',
        arrived_at: '2026-08-09 12:05:00',
        game_vehicle_id: '74_RTW_B',
        vehicle_name: '74-RTW-B',
        hospital_name: 'Uniklinik',
      },
    ];
    render(HospitalsPanel);

    const row = screen.getByText('Uniklinik').closest('.hospital') as HTMLElement;
    const normalBed = within(row).getByText('Normal').closest('.bed') as HTMLElement;
    expect(within(normalBed).getByText('4')).toBeTruthy();
    expect(within(normalBed).queryByText('(−1)')).toBeNull();
    expect(normalBed.getAttribute('data-tooltip')).toBe('Normal: 4/10 frei · 1 vorgemerkt');
    expect(row.querySelector('.reserved')).not.toBeNull();
  });
});
