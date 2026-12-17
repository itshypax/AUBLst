import { describe, expect, it } from 'vitest';
import type { Assignment, EventItem, LogRow, Vehicle } from './types';
import {
  buildSpeechRequestEntries,
  calledVehicleIds,
  isCallSpeechRequest,
  isSpeechRequest,
  isUrgentSpeechRequest,
  speechRequestName,
  speechRequestVehicle,
} from './speech-requests';

const vehicles: Vehicle[] = [
  { id: 1, game_vehicle_id: '4_RTW_B', name: '4-RTW-B', type: 'RTW', modes: null, x: 0, y: 0, status: 5, assigned_player_id: null },
  { id: 2, game_vehicle_id: '74_RTW_B', name: '74-RTW-B', type: 'RTW', modes: null, x: 0, y: 0, status: 5, assigned_player_id: null },
];

function log(id: number, entity: string, message = 'Sprechwunsch'): LogRow {
  return {
    id,
    type: 'vehicle',
    entity_id: entity,
    event_id: null,
    message,
    long_message: `Rettung Auenburg ${entity.replaceAll('_', '-')} mit Sprechwunsch`,
    state: 'active',
    created_at: `2026-08-10 10:0${id}:00`,
    updated_at: `2026-08-10 10:0${id}:00`,
  };
}

describe('Sprechwunsch-Warteschlange', () => {
  it('zeigt den Anruf eines Streifenwagens als Anruf mit Kurzname', () => {
    const call = { ...log(1, 'FuSTW_3'), long_message: 'Funkstreifenwagen 3 ruft an', meta: JSON.stringify({ priority: 'call' }) };
    expect(isCallSpeechRequest(call)).toBe(true);
    expect(isUrgentSpeechRequest(call)).toBe(false);
    const [entry] = buildSpeechRequestEntries([call], vehicles, [], []);
    expect(entry.call).toBe(true);
    expect(entry.urgent).toBe(false);
    expect(speechRequestName(entry)).toBe('FuStW 3');
    expect(isCallSpeechRequest(log(2, '4_RTW_B'))).toBe(false);
  });

  it('erkennt Status-5-Varianten als Sprechwunsch', () => {
    expect(isSpeechRequest(log(1, '4_RTW_B', 'FMS5'))).toBe(true);
    expect(isSpeechRequest({ ...log(2, '4_RTW_B'), message: 'S1', long_message: 'Fahrzeug einsatzbereit' })).toBe(false);
  });

  it('verwechselt 4-RTW-B nicht mit 74-RTW-B', () => {
    const row = { ...log(1, ''), long_message: 'Rettung Auenburg 74-RTW-B mit Sprechwunsch' };
    expect(speechRequestVehicle(row, vehicles)?.id).toBe(2);
  });

  it('verwendet einen Anzeigenamen nicht als technische Fahrzeugkennung', () => {
    const police = { ...vehicles[0], id: 3, game_vehicle_id: 'FuSTW', name: 'Streifenwagen' };
    const row = { ...log(1, 'Streifenwagen'), long_message: 'Streifenwagen mit Sprechwunsch' };
    expect(speechRequestVehicle(row, [...vehicles, police])).toBeUndefined();
  });

  it('führt Meldungsvarianten desselben Status-5-Vorkommnisses zusammen', () => {
    const event: EventItem = { id: 1030, game_event_id: '30', name: 'Verkehrsunfall', x: 0, y: 0, status: 'active', created_by: 'game' };
    const assignments: Assignment[] = [{ event_id: event.id, vehicle_id: vehicles[0].id }];
    const entries = buildSpeechRequestEntries([
      { ...log(1, '4_RTW_B'), occurrence_id: 101 },
      { ...log(2, '4_RTW_B', 'FMS5'), occurrence_id: 101, created_at: '2026-08-10 10:02:00' },
    ], vehicles, [event], assignments);

    expect(entries).toHaveLength(1);
    expect(entries[0].rows).toHaveLength(2);
    expect(entries[0].event?.id).toBe(1030);
    expect(entries[0].requestedAt).toBe('2026-08-10 10:01:00');
  });

  it('behält zwei Sprechwünsche desselben Fahrzeugs mit eigener Startzeit', () => {
    const entries = buildSpeechRequestEntries([
      { ...log(1, '4_RTW_B'), occurrence_id: 101 },
      { ...log(2, '4_RTW_B'), occurrence_id: 102 },
    ], vehicles, [], []);

    expect(entries).toHaveLength(2);
    expect(entries.map((entry) => entry.requestedAt)).toEqual([
      '2026-08-10 10:01:00',
      '2026-08-10 10:02:00',
    ]);
    expect(entries[0].key).not.toBe(entries[1].key);
  });

  it('verwechselt technische IDs mit unterschiedlichen Segmenten nicht', () => {
    const similarVehicles = [
      { ...vehicles[0], id: 3, game_vehicle_id: '1_AB_11' },
      { ...vehicles[0], id: 4, game_vehicle_id: '1_AB1_1' },
    ];
    expect(speechRequestVehicle(log(1, '1_AB1_1'), similarVehicles)?.id).toBe(4);
  });

  it('blendet abgearbeitete Meldungen aus', () => {
    expect(buildSpeechRequestEntries([{ ...log(1, '4_RTW_B'), state: 'inactive' }], vehicles, [], [])).toEqual([]);
  });
});

describe('Sprechaufforderung', () => {
  it('gilt nur für aktive und quittierte Sprechwünsche', () => {
    const rows: LogRow[] = [
      { ...log(1, '4_RTW_B'), acknowledged: 1 },
      log(2, '74_RTW_B'),
      { ...log(3, '74_RTW_B'), acknowledged: true, state: 'inactive' },
      { ...log(4, ''), acknowledged: 1, type: 'global', message: 'Lage', long_message: 'Tramverkehr eingestellt' },
    ];

    expect([...calledVehicleIds(rows, vehicles)]).toEqual([1]);
    expect(calledVehicleIds([], vehicles).size).toBe(0);
  });
});

describe('Status 0', () => {
  it('erkennt den dringenden Sprechwunsch an der Priorität', () => {
    const base = log(1, '4_RTW_B');
    expect(isUrgentSpeechRequest({ ...base, meta: '{"priority":"urgent"}' })).toBe(true);
    expect(isUrgentSpeechRequest({ ...base, meta: '{}' })).toBe(false);
    expect(isUrgentSpeechRequest({ ...base, meta: 'kaputt' })).toBe(false);
    expect(isUrgentSpeechRequest({ ...base, meta: null })).toBe(false);
    expect(isUrgentSpeechRequest({ ...base, message: 'Info', long_message: 'Lage', meta: '{"priority":"urgent"}' })).toBe(false);
  });

  it('stellt dringende Sprechwünsche vor ältere normale', () => {
    const rows = [log(1, '4_RTW_B'), { ...log(2, '74_RTW_B'), meta: '{"priority":"urgent"}' }];
    const entries = buildSpeechRequestEntries(rows, vehicles, [], []);
    expect(entries.map((entry) => [entry.vehicle?.id, entry.urgent])).toEqual([
      [2, true],
      [1, false],
    ]);
  });
});
