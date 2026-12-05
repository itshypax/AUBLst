import { describe, expect, it } from 'vitest';
import { worldToCanvas, type MapView } from './mapview';
import { drawMotorwaySigns, laneCells, motorwayLanes, MOTORWAY_GANTRIES } from './motorway-signs';
import type { Vehicle } from './types';

const bounds = { min_x: -16384, min_y: -16384, max_x: 16384, max_y: 16384 };
const view = (zoom: number): MapView => ({ zoom, pan: { x: 0, y: 0 }, natural: { w: 4096, h: 4096 }, width: 800, height: 800 });

function vehicle(lanes: string | null): Vehicle {
  return { id: 1, game_vehicle_id: 'FS_LST_3', name: 'Autobahn', type: null, modes: null, lanes, x: -1000000, y: -1000000, status: 2, assigned_player_id: null };
}

function recordingContext() {
  const scales: number[] = [];
  const translates: [number, number][] = [];
  const noop = () => undefined;
  const ctx = new Proxy({}, {
    get: (_, key) => {
      if (key === 'scale') return (x: number) => scales.push(x);
      if (key === 'translate') return (x: number, y: number) => translates.push([x, y]);
      return noop;
    },
    set: () => true,
  }) as unknown as CanvasRenderingContext2D;
  return { ctx, scales, translates };
}

describe('Schilderbrücken der A7', () => {
  it('liest den Spurstand je Richtung', () => {
    expect(laneCells('00').every((cell) => cell.open)).toBe(true);
    expect(laneCells('30').map((cell) => cell.open)).toEqual([false, false, true, true]);
    // 1 sperrt die rechte, 2 die linke Spur
    expect(laneCells('12').map((cell) => `${cell.direction}-${cell.lane}-${cell.open}`)).toEqual([
      'W-rechts-false', 'W-links-true', 'O-links-false', 'O-rechts-true',
    ]);
  });

  it('nimmt nur einen gültigen Spurstand', () => {
    expect(motorwayLanes([vehicle(null), vehicle('21')])).toBe('21');
    expect(motorwayLanes([vehicle('4x')])).toBeNull();
    expect(motorwayLanes([])).toBeNull();
  });

  it('macht die Schilder bei jedem Zoom so breit wie die Autobahn', () => {
    for (const zoom of [0.3, 1, 4]) {
      const { ctx, scales, translates } = recordingContext();
      drawMotorwaySigns(ctx, '00', bounds, view(zoom));
      const a = worldToCanvas({ x: 0, y: 0 }, bounds, view(zoom));
      const b = worldToCanvas({ x: 1040, y: 0 }, bounds, view(zoom));
      expect(scales[0] * 90).toBeCloseTo(b.x - a.x);
      expect(translates[0]).toEqual([worldToCanvas(MOTORWAY_GANTRIES[0], bounds, view(zoom)).x, worldToCanvas(MOTORWAY_GANTRIES[0], bounds, view(zoom)).y]);
    }
  });
});
