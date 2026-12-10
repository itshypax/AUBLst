import type { Vehicle } from './types';

export const VEHICLE_DRAG_TYPE = 'application/x-aublst-vehicle';

export interface CountGroup {
  count: number;
  terms: string[];
}

export interface CountPick {
  vehicles: Vehicle[];
  missing: { group: CountGroup; count: number }[];
}

export function searchTerms(text: string): string[] {
  return text.trim().toLocaleLowerCase('de').split(/\s+/).filter(Boolean);
}

export function matchesTerms(vehicle: Vehicle, terms: string[]): boolean {
  const label = `${vehicle.name ?? ''} ${vehicle.type ?? ''} ${vehicle.game_vehicle_id}`.toLocaleLowerCase('de');
  return terms.every((term) => label.includes(term));
}

// "2 hlf 1 dlk" -> two HLF and one DLK. Only a query that starts with a count counts.
export function parseCountQuery(text: string): CountGroup[] | null {
  const tokens = searchTerms(text);
  if (!tokens.length || !/^\d+$/.test(tokens[0])) return null;
  const groups: CountGroup[] = [];
  for (const token of tokens) {
    if (/^\d+$/.test(token)) groups.push({ count: Number(token), terms: [] });
    else groups[groups.length - 1].terms.push(token);
  }
  return groups.every((group) => group.count > 0 && group.count <= 20 && group.terms.length) ? groups : null;
}

// vehicles must already be in the order they should be picked, nearest first.
export function pickByCount(groups: CountGroup[], vehicles: Vehicle[]): CountPick {
  const picked = new Set<Vehicle>();
  const missing: CountPick['missing'] = [];
  for (const group of groups) {
    const matches = vehicles.filter((vehicle) => !picked.has(vehicle) && matchesTerms(vehicle, group.terms)).slice(0, group.count);
    matches.forEach((vehicle) => picked.add(vehicle));
    if (matches.length < group.count) missing.push({ group, count: group.count - matches.length });
  }
  return { vehicles: [...picked], missing };
}
