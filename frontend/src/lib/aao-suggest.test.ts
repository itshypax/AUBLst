import { describe, expect, it } from 'vitest';
import type { AaoKeyword, AaoUnit } from './aao';
import { suggestVehicles } from './aao-suggest';
import type { Vehicle } from './types';

let nextId = 1;
const veh = (gameId: string, status = 2, modes: string | null = null): Vehicle => ({
  id: nextId++,
  game_vehicle_id: gameId,
  name: gameId,
  type: null,
  modes,
  x: 0,
  y: 0,
  status,
  assigned_player_id: null,
});
const kw = (id: string, units: AaoUnit[]): AaoKeyword => ({ id, name: id, category: 'fire', escalation: null, signal: false, units });
const run = (
  keywords: AaoKeyword[],
  vehicles: Vehicle[],
  extra: { assigned?: number[]; staged?: number[]; distance?: (v: Vehicle) => number | null } = {},
) =>
  suggestVehicles({
    keywords,
    vehicles,
    assignedIds: new Set(extra.assigned ?? []),
    stagedIds: extra.staged ?? [],
    distance: extra.distance ?? (() => 0),
  });
const types = (vehicles: Vehicle[], ids: number[]) => ids.map((id) => vehicles.find((v) => v.id === id)!.game_vehicle_id);

describe('suggestVehicles', () => {
  it('sums units across keywords', () => {
    const vs = [veh('1_RTW_1'), veh('1_RTW_2'), veh('1_RTW_3'), veh('1_NEF_1')];
    const r = run([kw('B3', [{ type: 'RTW', count: 1 }]), kw('RD2', [{ type: 'RTW', count: 1 }, { type: 'NEF', count: 1 }])], vs);
    const added = types(vs, r.add);
    expect(added.filter((t) => t.includes('RTW'))).toHaveLength(2);
    expect(added.filter((t) => t.includes('NEF'))).toHaveLength(1);
    expect(r.add).toHaveLength(3);
  });

  it('counts assigned and staged vehicles against the need', () => {
    const vs = [veh('1_RTW_1', 3), veh('1_RTW_2'), veh('1_RTW_3')];
    const r = run([kw('RD', [{ type: 'RTW', count: 2 }])], vs, { assigned: [vs[0].id], staged: [vs[1].id] });
    expect(r.add).toEqual([]);
    expect(r.missing).toEqual([]);
  });

  it('never adds a staged vehicle twice and never removes one', () => {
    const vs = [veh('1_RTW_1'), veh('1_RTW_2')];
    const r = run([kw('RD', [{ type: 'RTW', count: 2 }])], vs, { staged: [vs[0].id] });
    expect(r.add).toEqual([vs[1].id]);
  });

  it('prefers listed vehicles, then preferred stations, then the nearest', () => {
    const near = veh('2_HLF_1');
    const far = veh('1_HLF_1');
    const mid = veh('1_HLF_2');
    const dist = (v: Vehicle) => ({ [near.id]: 1, [mid.id]: 5, [far.id]: 9 })[v.id] ?? null;
    const prefer = { stations: ['1'], vehicles: ['1_HLF_1'] };
    const unit: AaoUnit = { type: 'HLF', count: 1, prefer };
    expect(run([kw('B', [unit])], [near, mid, far], { distance: dist }).add).toEqual([far.id]);
    const busyFar = { ...far, status: 3 };
    expect(run([kw('B', [unit])], [near, mid, busyFar], { distance: dist }).add).toEqual([mid.id]);
  });

  it('accepts alternatives', () => {
    const vs = [veh('1_TLF_1'), veh('1_DLK_1')];
    const r = run([kw('B', [{ type: ['HLF', 'TLF'], count: 1 }])], vs);
    expect(r.add).toEqual([vs[0].id]);
  });

  it('skips busy, hidden and action units', () => {
    const vs = [veh('1_HLF_1', 3), veh('1_HLF_2', 4), veh('1_HLF_3', 6), veh('ASF'), veh('FS_LST_1')];
    const r = run([kw('B', [{ type: ['HLF', 'ASF', 'FS_LST'], count: 5 }])], vs);
    expect(r.add).toEqual([]);
  });

  it('reports what is missing', () => {
    const vs = [veh('1_DLK_1')];
    expect(run([kw('B', [{ type: 'DLK', count: 2 }])], vs).missing).toEqual([{ label: 'DLK', count: 1 }]);
    expect(run([kw('B', [{ type: ['TLF', 'HLF'], count: 1 }])], []).missing).toEqual([{ label: 'HLF/TLF', count: 1 }]);
  });

  it('sets the mode only when the vehicle knows it', () => {
    const withMode = veh('1_GW_1', 2, 'Standard,Mit Taucher');
    const without = veh('1_GW_2');
    const unit: AaoUnit = { type: 'GW', count: 2, mode: 'Mit Taucher' };
    const r = run([kw('W', [unit])], [withMode, without]);
    expect(r.modes).toEqual({ [withMode.id]: 'Mit Taucher' });
  });

  it('sorts vehicles without a route last', () => {
    const noRoute = veh('1_HLF_1');
    const routed = veh('1_HLF_2');
    const r = run([kw('B', [{ type: 'HLF', count: 1 }])], [noRoute, routed], { distance: (v) => (v === routed ? 7 : null) });
    expect(r.add).toEqual([routed.id]);
  });
});
