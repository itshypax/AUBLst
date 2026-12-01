// KAPA: Behandlungskapazitäten je Fachbereich nach dem Vorbild IVENA.
// Kliniken ohne areas (älteres Spiel) haben keine KAPA-Daten und bleiben bei Normal/Intensiv.
import { reservationAffectsCapacity } from './hospital-reservations';
import type { Hospital, HospitalReservation, Vehicle } from './types';

export type KapaArea = 'int' | 'trauma' | 'icu' | 'cath' | 'burn' | 'iso';

export const KAPA_AREAS: { id: KapaArea; short: string; name: string; group: string }[] = [
  { id: 'int', short: 'INT', name: 'Internistisch', group: '1xx' },
  { id: 'trauma', short: 'TRA', name: 'Trauma', group: '2xx' },
  { id: 'icu', short: 'SI', name: 'Schockraum/Intensiv', group: '3xx' },
  { id: 'cath', short: 'HK', name: 'Herzkatheter', group: '4xx' },
  { id: 'burn', short: 'VB', name: 'Verbrennung', group: '5xx' },
  { id: 'iso', short: 'ISO', name: 'Isolierbett', group: '6xx' },
];

const CODE_TEXTS: Record<string, string> = {
  '110': 'akut internistisch',
  '120': 'Intoxikation',
  '130': 'Hitzeerkrankung',
  '140': 'Reizgas',
  '150': 'Krankentransport',
  '210': 'Sturz oder sonstiges Trauma',
  '220': 'Verkehrsunfall',
  '230': 'Gewalt',
  '240': 'Arbeitsunfall oder Absturz',
  '250': 'leichte Verbrennung',
  '310': 'Polytrauma',
  '320': 'Schuss oder Stich',
  '330': 'Ertrinken',
  '340': 'Explosion',
  '350': 'internistisch kritisch',
  '410': 'Herzinfarkt',
  '510': 'schwere Verbrennung',
  '610': 'Infektion',
};

export function kapaAreaName(area: string | null | undefined): string {
  return KAPA_AREAS.find((item) => item.id === area)?.name ?? '';
}

export function kapaCodeText(code: string | null | undefined): string {
  return CODE_TEXTS[(code ?? '').slice(0, 3)] ?? '';
}

export interface KapaPatient {
  code: string;
  area: KapaArea | null;
  doctor: boolean;
}

export function kapaPatient(vehicle: Vehicle | undefined): KapaPatient | null {
  if (!vehicle?.patient_code) return null;
  const area = KAPA_AREAS.some((item) => item.id === vehicle.patient_area) ? (vehicle.patient_area as KapaArea) : null;
  return { code: vehicle.patient_code, area, doctor: Number(vehicle.patient_doctor) === 1 };
}

// "310-1 Polytrauma, Schockraum/Intensiv, Notarzt an Bord"
export function kapaPatientSummary(patient: KapaPatient): string {
  const text = kapaCodeText(patient.code);
  const parts = [text ? `${patient.code} ${text}` : patient.code];
  if (patient.area) parts.push(kapaAreaName(patient.area));
  if (patient.doctor) parts.push('Notarzt an Bord');
  return parts.join(', ');
}

export function kapaUrgency(code: string): number {
  return Number(code.slice(-1)) || 0;
}

export function isFallbackHospital(hospital: Hospital): boolean {
  return Number(hospital.fallback) === 1;
}

type KapaAreas = Partial<Record<KapaArea, { total: number; free: number }>>;

// null heißt: keine KAPA-Daten, ein fehlender Schlüssel: Fachbereich nicht vorhanden.
export function kapaAreas(hospital: Hospital): KapaAreas | null {
  if (!hospital.areas) return null;
  try {
    const parsed: unknown = JSON.parse(hospital.areas);
    return parsed && typeof parsed === 'object' && !Array.isArray(parsed) ? (parsed as KapaAreas) : null;
  } catch {
    return null;
  }
}

export function hasKapaData(hospital: Hospital): boolean {
  return isFallbackHospital(hospital) || kapaAreas(hospital) !== null;
}

export type KapaLevel = 'ok' | 'low' | 'full' | 'none' | 'always';

export interface KapaCell {
  level: KapaLevel;
  free: number;
  total: number;
}

export function kapaLevel(free: number, total: number): 'ok' | 'low' | 'full' {
  if (free <= 0) return 'full';
  // Knapp ab einem Drittel: 1 von 3 ist knapp, das einzige freie Bett einer Einbettstation nicht.
  if (free * 3 <= total) return 'low';
  return 'ok';
}

// Eine Anmeldung vor dem Einladen kennt den Fachbereich noch nicht, dann gilt der des Patienten im Fahrzeug.
export function reservationArea(reservation: HospitalReservation, vehicles: Vehicle[]): KapaArea | null {
  if (KAPA_AREAS.some((item) => item.id === reservation.area)) return reservation.area as KapaArea;
  return kapaPatient(vehicles.find((vehicle) => vehicle.id === reservation.vehicle_id))?.area ?? null;
}

// Offene Anmeldungen ziehen vom gemeldeten Stand ab wie bei Normal/Intensiv.
export function kapaReserved(
  reservations: HospitalReservation[],
  vehicles: Vehicle[],
  hospitalId: number,
  area: KapaArea,
  exceptVehicleId: number | null = null,
): number {
  return reservations.filter(
    (item) =>
      item.hospital_id === hospitalId &&
      reservationArea(item, vehicles) === area &&
      item.vehicle_id !== exceptVehicleId &&
      reservationAffectsCapacity(item, vehicles),
  ).length;
}

// null, wenn die Klinik keine KAPA-Daten hat.
export function kapaCell(hospital: Hospital, area: KapaArea, reserved: number): KapaCell | null {
  if (isFallbackHospital(hospital)) return { level: 'always', free: 0, total: 0 };
  const areas = kapaAreas(hospital);
  if (!areas) return null;
  const entry = areas[area];
  if (!entry) return { level: 'none', free: 0, total: 0 };
  const free = Number(entry.free) - reserved;
  const total = Number(entry.total);
  return { level: kapaLevel(free, total), free, total };
}

// Grund, warum die Klinik den Patienten nicht nehmen darf, oder null. Gleiche Regel wie im Backend.
export function kapaRefusal(hospital: Hospital, area: KapaArea | null): string | null {
  if (!area) return null;
  return kapaCell(hospital, area, 0)?.level === 'none' ? `${kapaAreaName(area)} nicht vorhanden` : null;
}
