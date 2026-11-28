import type { AaoKeyword, AaoUnit } from './aao';
import { isActionUnit, isHiddenUnit, station, typeToken } from './classify';
import type { Vehicle } from './types';

export interface SuggestInput {
  keywords: AaoKeyword[];
  vehicles: Vehicle[];
  assignedIds: ReadonlySet<number>;
  stagedIds: readonly number[];
  distance: (v: Vehicle) => number | null;
}

export interface Suggestion {
  add: number[];
  modes: Record<number, string>;
  missing: { label: string; count: number }[];
}

interface Need {
  types: string[];
  count: number;
  mode?: string;
  prefer?: AaoUnit['prefer'];
}

const isFree = (v: Vehicle) => [1, 2].includes(Number(v.status));

export function suggestVehicles(input: SuggestInput): Suggestion {
  const needs = new Map<string, Need>();
  for (const unit of input.keywords.flatMap((k) => k.units)) {
    const types = [...new Set([unit.type].flat().map((t) => t.toUpperCase()))].sort();
    const key = types.join('/');
    const need = needs.get(key) ?? { types, count: 0 };
    need.count += unit.count;
    // The first entry that states a preference or mode for this key wins.
    need.mode ??= unit.mode;
    need.prefer ??= unit.prefer;
    needs.set(key, need);
  }

  const taken = new Set<number>([...input.assignedIds, ...input.stagedIds]);
  const byId = new Map(input.vehicles.map((v) => [v.id, v]));
  for (const id of taken) {
    const v = byId.get(id);
    const need = v && [...needs.values()].find((n) => n.count > 0 && n.types.includes(typeToken(v)));
    if (need) need.count -= 1;
  }

  const add: number[] = [];
  const modes: Record<number, string> = {};
  const missing: Suggestion['missing'] = [];
  for (const [label, need] of needs) {
    const rank = (v: Vehicle) =>
      need.prefer?.vehicles.includes(v.game_vehicle_id) ? 0 : need.prefer?.stations.includes(station(v)) ? 1 : 2;
    const dist = (v: Vehicle) => input.distance(v) ?? Infinity;
    const candidates = input.vehicles
      .filter((v) => need.types.includes(typeToken(v)) && isFree(v) && !isHiddenUnit(v) && !isActionUnit(v) && !taken.has(v.id))
      .sort((a, b) => rank(a) - rank(b) || dist(a) - dist(b));
    const picked = candidates.slice(0, Math.max(0, need.count));
    for (const v of picked) {
      taken.add(v.id);
      add.push(v.id);
      if (need.mode && v.modes?.split(',').map((m) => m.trim()).includes(need.mode)) modes[v.id] = need.mode;
    }
    if (need.count > picked.length) missing.push({ label, count: need.count - picked.length });
  }
  return { add, modes, missing };
}
