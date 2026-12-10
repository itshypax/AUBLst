import { describe, expect, it } from 'vitest';
import type { Vehicle } from './types';
import { parseCountQuery, pickByCount } from './vehicle-search';

const vehicle = (id: number, name: string, type: string): Vehicle => ({
  id, game_vehicle_id: name.replaceAll('-', '_'), name, type, modes: null, x: 0, y: 0, status: 2, assigned_player_id: null,
});

describe('parseCountQuery', () => {
  it('liest Anzahl und Typ paarweise', () => {
    expect(parseCountQuery('2 hlf 1 dlk')).toEqual([{ count: 2, terms: ['hlf'] }, { count: 1, terms: ['dlk'] }]);
    expect(parseCountQuery(' 1  RTW  b ')).toEqual([{ count: 1, terms: ['rtw', 'b'] }]);
  });

  it('lässt normale Suchen und unvollständige Eingaben in Ruhe', () => {
    expect(parseCountQuery('hlf')).toBeNull();
    expect(parseCountQuery('74-rtw-b')).toBeNull();
    expect(parseCountQuery('2')).toBeNull();
    expect(parseCountQuery('2 hlf 1')).toBeNull();
    expect(parseCountQuery('0 hlf')).toBeNull();
  });
});

describe('pickByCount', () => {
  const list = [vehicle(1, '2-HLF-1', 'HLF'), vehicle(2, '1-HLF-1', 'HLF'), vehicle(3, '1-DLK-1', 'DLK')];

  it('nimmt je Gruppe die vordersten Treffer und keinen doppelt', () => {
    const pick = pickByCount(parseCountQuery('1 hlf 2 1-')!, list);
    expect(pick.vehicles.map((v) => v.id)).toEqual([1, 2, 3]);
    expect(pick.missing).toEqual([]);
  });

  it('meldet, was fehlt', () => {
    const pick = pickByCount(parseCountQuery('3 hlf 1 rw')!, list);
    expect(pick.vehicles.map((v) => v.id)).toEqual([1, 2]);
    expect(pick.missing.map((item) => [item.group.terms.join(' '), item.count])).toEqual([['hlf', 1], ['rw', 1]]);
  });
});
