import { worldToCanvas, type MapView } from './mapview';
import type { MapBounds, Vehicle } from './types';

// Schilderbrücken der A7 auf der AUBMP-Karte. Den Spurstand meldet die Mod an der
// Aktions-Einheit "Autobahn" (Feld lanes, siehe LZA.script): je eine Ziffer für
// Richtung Westen und Richtung Osten, 0 frei, 1 rechte Spur dicht, 2 linke Spur dicht, 3 beide.

export interface MotorwayGantry {
  name: string;
  // Mitte zwischen den Schildern LZA_W_* und LZA_O_* der Spielkarte
  x: number;
  y: number;
  // Drehung gegenüber der geraden Strecke, Richtung Westen läuft dann nach links
  rotation: number;
}

// shortcut: nur die AUBMP-Karte meldet lanes; eine zweite Karte bräuchte die Standorte aus ihrer Kartendatei.
export const MOTORWAY_GANTRIES: MotorwayGantry[] = [
  { name: 'AD Westend', x: -15470.5, y: 8934.5, rotation: 0 },
  { name: 'Bahnstadt', x: -6136.5, y: 8943.5, rotation: 0 },
  { name: 'AUB-Hafen', x: 2646, y: 12831.5, rotation: (-62 * Math.PI) / 180 },
];

// Beide Fahrbahnen von Außenkante zu Außenkante, in Spieleinheiten. So breit ist das Schild immer.
const MOTORWAY_WIDTH = 1040;
const PLATE_LENGTH = 90;

export type LaneDirection = 'W' | 'O';

export interface LaneCell {
  direction: LaneDirection;
  lane: 'links' | 'rechts';
  open: boolean;
  // Lage quer zur Fahrbahn, in Schildeinheiten (Schild 90 lang)
  offset: number;
}

export function validLanes(lanes: string | null | undefined): lanes is string {
  return typeof lanes === 'string' && /^[0-3]{2}$/.test(lanes);
}

export function motorwayLanes(vehicles: Vehicle[]): string | null {
  const lanes = vehicles.find((vehicle) => validLanes(vehicle.lanes))?.lanes;
  return validLanes(lanes) ? lanes : null;
}

// Von oben nach unten wie auf der Karte: Richtung Westen rechts und links,
// Mittelstreifen, Richtung Osten links und rechts.
export function laneCells(lanes: string): LaneCell[] {
  const closed = (digit: string, lane: 'links' | 'rechts') =>
    digit === '3' || (lane === 'rechts' ? digit === '1' : digit === '2');
  const [west, east] = lanes;
  return [
    { direction: 'W', lane: 'rechts', open: !closed(west, 'rechts'), offset: -32 },
    { direction: 'W', lane: 'links', open: !closed(west, 'links'), offset: -12 },
    { direction: 'O', lane: 'links', open: !closed(east, 'links'), offset: 12 },
    { direction: 'O', lane: 'rechts', open: !closed(east, 'rechts'), offset: 32 },
  ];
}

const ARROW = typeof Path2D === 'undefined' ? null : new Path2D('M-6,-1.7 H1.5 V-5.2 L6.8,0 L1.5,5.2 V1.7 H-6 Z');

export function drawMotorwaySigns(ctx: CanvasRenderingContext2D, lanes: string, bounds: MapBounds, view: MapView): void {
  const cells = laneCells(lanes);
  const a = worldToCanvas({ x: 0, y: 0 }, bounds, view);
  const b = worldToCanvas({ x: MOTORWAY_WIDTH, y: 0 }, bounds, view);
  const scale = Math.abs(b.x - a.x) / PLATE_LENGTH;
  for (const gantry of MOTORWAY_GANTRIES) {
    const p = worldToCanvas(gantry, bounds, view);
    ctx.save();
    ctx.translate(p.x, p.y);
    ctx.rotate(gantry.rotation);
    ctx.scale(scale, scale);
    ctx.beginPath();
    ctx.roundRect(-13, -45, 26, 90, 5);
    ctx.fillStyle = '#1b1d20';
    ctx.fill();
    ctx.lineWidth = 1;
    ctx.strokeStyle = '#3b3e44';
    ctx.stroke();
    ctx.beginPath();
    ctx.moveTo(-9, 0);
    ctx.lineTo(9, 0);
    ctx.stroke();
    for (const cell of cells) {
      ctx.fillStyle = '#08090a';
      ctx.fillRect(-9, cell.offset - 9, 18, 18);
      if (cell.open) {
        ctx.save();
        ctx.translate(0, cell.offset);
        if (cell.direction === 'W') ctx.rotate(Math.PI);
        ctx.fillStyle = '#2ec98e';
        if (ARROW) ctx.fill(ARROW);
        ctx.restore();
      } else {
        ctx.beginPath();
        ctx.moveTo(-5, cell.offset - 5);
        ctx.lineTo(5, cell.offset + 5);
        ctx.moveTo(5, cell.offset - 5);
        ctx.lineTo(-5, cell.offset + 5);
        ctx.lineWidth = 2.6;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#e8524a';
        ctx.stroke();
      }
    }
    ctx.restore();
  }
}
