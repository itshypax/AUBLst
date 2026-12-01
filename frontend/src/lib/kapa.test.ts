import { describe, expect, it } from 'vitest';
import { kapaCell, kapaCodeText, kapaLevel, kapaPatient, kapaPatientSummary, kapaRefusal, kapaReserved, reservationArea } from './kapa';
import type { Hospital, HospitalReservation, Vehicle } from './types';

function hospital(extra: Partial<Hospital>): Hospital {
  return { id: 1, name: 'Krankenhaus Berg', x: 0, y: 0, icu_total: 4, icu_available: 2, ward_total: 12, ward_available: 6, ...extra };
}

const berg = hospital({ areas: '{"int":{"total":6,"free":3},"trauma":{"total":6,"free":1},"icu":{"total":4,"free":0}}', fallback: 0 });
const lichtenau = hospital({ id: 4, name: 'Krankenhaus Lichtenau', areas: null, fallback: 1 });
const old = hospital({ id: 2, name: 'Uniklinik' });

describe('KAPA', () => {
  it('stuft 0 rot, 1 oder unter einem Viertel gelb, sonst grün ein', () => {
    expect(kapaLevel(0, 6)).toBe('full');
    expect(kapaLevel(-1, 6)).toBe('full');
    expect(kapaLevel(1, 1)).toBe('ok');
    expect(kapaLevel(1, 2)).toBe('ok');
    expect(kapaLevel(1, 3)).toBe('low');
    expect(kapaLevel(2, 6)).toBe('low');
    expect(kapaLevel(4, 12)).toBe('low');
    expect(kapaLevel(5, 12)).toBe('ok');
  });

  it('liest Zellen je Fachbereich, Rückfallklinik und fehlende Daten', () => {
    expect(kapaCell(berg, 'int', 0)).toEqual({ level: 'ok', free: 3, total: 6 });
    expect(kapaCell(berg, 'int', 2)).toEqual({ level: 'low', free: 1, total: 6 });
    expect(kapaCell(berg, 'cath', 0)?.level).toBe('none');
    expect(kapaCell(lichtenau, 'cath', 0)?.level).toBe('always');
    expect(kapaCell(old, 'int', 0)).toBeNull();
    expect(kapaCell(hospital({ areas: 'kaputt' }), 'int', 0)).toBeNull();
  });

  it('sperrt nur Kliniken mit KAPA-Daten ohne den Fachbereich', () => {
    expect(kapaRefusal(berg, 'cath')).toBe('Herzkatheter nicht vorhanden');
    expect(kapaRefusal(berg, 'icu')).toBeNull();
    expect(kapaRefusal(lichtenau, 'cath')).toBeNull();
    expect(kapaRefusal(old, 'cath')).toBeNull();
    expect(kapaRefusal(berg, null)).toBeNull();
  });

  it('zieht offene Anmeldungen anderer Fahrzeuge im selben Fachbereich ab', () => {
    const vehicles = [{ id: 7, status: 7 }, { id: 8, status: 8 }, { id: 9, status: 1 }] as Vehicle[];
    const reservations = [
      { vehicle_id: 7, hospital_id: 1, area: 'icu', status: 'reserved' },
      { vehicle_id: 8, hospital_id: 1, area: 'icu', status: 'arrived' },
      { vehicle_id: 9, hospital_id: 1, area: 'icu', status: 'arrived' },
      { vehicle_id: 10, hospital_id: 1, area: 'int', status: 'reserved' },
      { vehicle_id: 11, hospital_id: 2, area: 'icu', status: 'reserved' },
      { vehicle_id: 12, hospital_id: 1, area: null, status: 'reserved' },
    ] as HospitalReservation[];
    expect(kapaReserved(reservations, vehicles, 1, 'icu')).toBe(2);
    expect(kapaReserved(reservations, vehicles, 1, 'icu', 7)).toBe(1);
  });

  it('nimmt für eine Anmeldung ohne Fachbereich den des geladenen Patienten', () => {
    const vehicles = [{ id: 12, status: 7, patient_code: '120-1', patient_area: 'int', patient_doctor: 1 }] as Vehicle[];
    const reservations = [{ vehicle_id: 12, hospital_id: 1, area: null, status: 'reserved' }] as HospitalReservation[];
    expect(reservationArea(reservations[0], vehicles)).toBe('int');
    expect(kapaReserved(reservations, vehicles, 1, 'int')).toBe(1);
  });

  it('beschreibt den Patienten mit Code, Text, Fachbereich und Notarzt', () => {
    const patient = kapaPatient({ patient_code: '310-1', patient_area: 'icu', patient_doctor: 1 } as Vehicle);
    expect(patient).toEqual({ code: '310-1', area: 'icu', doctor: true });
    expect(kapaPatientSummary(patient!)).toBe('310-1 Polytrauma, Schockraum/Intensiv, Notarzt an Bord');
    expect(kapaPatientSummary({ code: '999-3', area: null, doctor: false })).toBe('999-3');
    expect(kapaCodeText('240-2')).toBe('Arbeitsunfall oder Absturz');
    expect(kapaPatient({ patient_code: null } as Vehicle)).toBeNull();
    expect(kapaPatient(undefined)).toBeNull();
  });
});
