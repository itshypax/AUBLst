import { describe, expect, it } from 'vitest';
import {
  activeMonitorStates,
  additionalVehiclesAssignedToEvent,
  assignmentModes,
  isMonitorStation,
  monitorEvents,
  monitorStationsLabel,
  monitorVehicles,
  parseMonitorStations,
  serializeMonitorStations,
  vehiclesAssignedToEvent,
} from './alarm-monitor';
import type { Assignment, EventItem, Vehicle } from './types';

const vehicles: Vehicle[] = [
  {
    id: 1,
    game_vehicle_id: '1_HLF_1',
    name: '1-HLF-1',
    type: 'HLF',
    modes: null,
    x: 10,
    y: -20,
    status: 4,
    assigned_player_id: null,
  },
  {
    id: 2,
    game_vehicle_id: '1_ELW_1',
    name: '1-ELW-1',
    type: 'ELW',
    modes: null,
    x: 20,
    y: -30,
    status: 3,
    assigned_player_id: null,
  },
  {
    id: 3,
    game_vehicle_id: '2_HLF_1',
    name: '2-HLF-1',
    type: 'HLF',
    modes: null,
    x: 30,
    y: -40,
    status: 2,
    assigned_player_id: null,
  },
  {
    id: 4,
    game_vehicle_id: 'FUSTW',
    name: 'Streifenwagen',
    type: 'FUSTW',
    modes: null,
    x: -1000000,
    y: -1000000,
    status: 4,
    assigned_player_id: null,
  },
];

const events: EventItem[] = [
  {
    id: 10,
    game_event_id: '10',
    name: 'Wohnungsbrand',
    x: 100,
    y: -200,
    status: 'active',
    created_by: 'game',
    created_at: '2026-08-28 18:00:00',
  },
  {
    id: 11,
    game_event_id: '11',
    name: 'Verkehrsunfall',
    x: 200,
    y: -300,
    status: 'active',
    created_by: 'game',
    created_at: '2026-08-28 18:05:00',
  },
  {
    id: 12,
    game_event_id: '12',
    name: 'Alter Einsatz',
    x: 300,
    y: -400,
    status: 'completed',
    created_by: 'game',
    created_at: '2026-08-28 18:10:00',
  },
];

const assignments: Assignment[] = [
  { event_id: 10, vehicle_id: 1, alarm_modes: ['Sondersignal'] },
  { event_id: 11, vehicle_id: 2 },
  { event_id: 11, vehicle_id: 3 },
  { event_id: 11, vehicle_id: 4 },
  { event_id: 12, vehicle_id: 1 },
];

describe('Alarmmonitor', () => {
  it('akzeptiert die vier Hauptwachen und RD', () => {
    expect(isMonitorStation('1')).toBe(true);
    expect(isMonitorStation('4')).toBe(true);
    expect(isMonitorStation('RD')).toBe(true);
    expect(isMonitorStation('11')).toBe(false);
  });

  it('liest die Auswahl aus URL und Speicher, sortiert und ohne Doppelte', () => {
    expect(parseMonitorStations('1,4')).toEqual(['1', '4']);
    expect(parseMonitorStations('rd')).toEqual(['RD']);
    expect(parseMonitorStations('4, 1,1')).toEqual(['1', '4']);
    expect(parseMonitorStations('11')).toEqual([]);
    expect(parseMonitorStations(null)).toEqual([]);
    expect(serializeMonitorStations(['RD', '2'])).toBe('2,RD');
  });

  it('beschriftet die Auswahl', () => {
    expect(monitorStationsLabel(['1'])).toBe('Wache 1');
    expect(monitorStationsLabel(['1', '4'])).toBe('Wache 1 + 4');
    expect(monitorStationsLabel(['RD'])).toBe('RD');
    expect(monitorStationsLabel(['2', 'RD'])).toBe('Wache 2 + RD');
  });

  it('zeigt nur Fahrzeuge der gewählten Wache in Alarmreihenfolge', () => {
    expect(monitorVehicles(vehicles, ['1']).map((vehicle) => vehicle.id)).toEqual([2, 1]);
  });

  it('vereinigt mehrere Wachen und den Rettungsdienst ohne Doppelte', () => {
    const rescue = (id: number, gameId: string): Vehicle => ({
      id,
      game_vehicle_id: gameId,
      name: gameId.replaceAll('_', '-'),
      type: gameId.split('_')[1] ?? gameId,
      modes: null,
      x: 0,
      y: 0,
      status: 2,
      assigned_player_id: null,
    });
    const fleet = [...vehicles, rescue(5, '1_RTW_A'), rescue(6, '74_RTW_A'), rescue(7, 'CHRISTOPH_82')];

    expect(monitorVehicles(fleet, ['1', '2']).map((vehicle) => vehicle.id)).toEqual([2, 1, 3, 5]);
    expect(monitorVehicles(fleet, ['RD']).map((vehicle) => vehicle.id)).toEqual([7, 5, 6]);
    expect(monitorVehicles(fleet, ['1', 'RD']).map((vehicle) => vehicle.id)).toEqual([2, 1, 7, 5, 6]);
    expect(additionalVehiclesAssignedToEvent(fleet, assignments, 11, ['1', '2'])).toEqual([]);
  });

  it('lässt mit dem Zusatz FW den Rettungsdienst der Wachen weg', () => {
    const fleet = [
      ...vehicles,
      {
        id: 5,
        game_vehicle_id: '1_RTW_A',
        name: '1-RTW-A',
        type: 'RTW',
        modes: null,
        x: 0,
        y: 0,
        status: 2,
        assigned_player_id: null,
      },
    ];

    expect(monitorVehicles(fleet, ['1', 'FW']).map((vehicle) => vehicle.id)).toEqual([2, 1]);
    expect(monitorVehicles(fleet, ['1']).map((vehicle) => vehicle.id)).toEqual([2, 1, 5]);
    expect(parseMonitorStations('fw')).toEqual([]);
    expect(parseMonitorStations('fw,1')).toEqual(['1', 'FW']);
    expect(monitorStationsLabel(['1', 'FW'])).toBe('Wache 1 ohne RD');
  });

  it('zeigt die Notarztwache 42 beim Spieler der Wache 4', () => {
    const unit = (id: number, game_vehicle_id: string, type: string): Vehicle => ({
      id,
      game_vehicle_id,
      name: game_vehicle_id.replaceAll('_', '-'),
      type,
      modes: null,
      x: 0,
      y: 0,
      status: 2,
      assigned_player_id: null,
    });
    const fleet = [unit(6, '42_NEF_1', 'NEF'), unit(7, '42_ITW_1', 'ITW'), unit(8, '41_RTW_1', 'RTW')];

    expect(monitorVehicles(fleet, ['4']).map((vehicle) => vehicle.id).sort()).toEqual([6, 7, 8]);
    expect(monitorVehicles(fleet, ['4', 'FW'])).toEqual([]);
    expect(monitorVehicles(fleet, ['2'])).toEqual([]);
    expect(monitorVehicles(fleet, ['RD']).length).toBe(3);
  });

  it('zeigt die Betriebsfeuerwehr VAW beim Spieler der Wache 3', () => {
    const unit = (id: number, game_vehicle_id: string, type: string): Vehicle => ({
      id,
      game_vehicle_id,
      name: game_vehicle_id.replaceAll('_', '-'),
      type,
      modes: null,
      x: 0,
      y: 0,
      status: 2,
      assigned_player_id: null,
    });
    const fleet = [unit(1, 'VA99_PKW_1', '7'), unit(2, 'VA99_KLF_1', '200')];

    expect(monitorVehicles(fleet, ['3']).map((vehicle) => vehicle.id).sort()).toEqual([1, 2]);
    expect(monitorVehicles(fleet, ['3', 'FW']).length).toBe(2);
    expect(monitorVehicles(fleet, ['4', 'RD'])).toEqual([]);
  });

  it('ordnet einer Wache nur aktive Einsätze ihrer Fahrzeuge zu', () => {
    expect(monitorEvents(events, assignments, vehicles, ['1']).map((event) => event.id)).toEqual([11, 10]);
    expect(monitorEvents(events, assignments, vehicles, ['2']).map((event) => event.id)).toEqual([11]);
  });

  it('liefert alarmierte Wachfahrzeuge und ihre Alarmierungsart', () => {
    expect(vehiclesAssignedToEvent(vehicles, assignments, 10, ['1']).map((vehicle) => vehicle.id)).toEqual([1]);
    expect(assignmentModes(assignments, 10, 1)).toEqual(['Sondersignal']);
  });

  it('liefert reguläre mitalarmierte Fahrzeuge anderer Wachen getrennt', () => {
    expect(additionalVehiclesAssignedToEvent(vehicles, assignments, 11, ['1']).map((vehicle) => vehicle.id)).toEqual([3]);
  });

  it('erkennt die Lagen am Emoji der aktiven Meldungen', () => {
    expect(
      activeMonitorStates([
        { message: '&#x1F692' },
        { message: String.fromCodePoint(0x1f68a) },
        { message: 'DESI_START' },
        { message: 'Sprechwunsch' },
      ]),
    ).toEqual(new Set(['alarm-level', 'tram']));
    expect(activeMonitorStates([])).toEqual(new Set());
  });
});
