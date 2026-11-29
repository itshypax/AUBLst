export type HospitalCapacityLevel = 'ok' | 'low' | 'full' | 'over';

export function hospitalCapacityLevel(available: number): HospitalCapacityLevel {
  const value = Number(available);
  if (value < 0) return 'over';
  if (value === 0) return 'full';
  if (value <= 2) return 'low';
  return 'ok';
}

export function hospitalCapacityLabel(level: HospitalCapacityLevel): string {
  if (level === 'over') return 'überbelegt';
  if (level === 'full') return 'belegt';
  if (level === 'low') return 'knapp';
  return 'verfügbar';
}

// Wie im Spiel: ein Normalpatient darf auf Intensiv ausweichen, nie umgekehrt.
export function hospitalBedFor(requested: 'ward' | 'icu', freeWard: number, freeIcu: number): 'ward' | 'icu' | null {
  if (requested === 'icu') return freeIcu > 0 ? 'icu' : null;
  if (freeWard > 0) return 'ward';
  return freeIcu > 0 ? 'icu' : null;
}

const HOSPITAL_ORDER = ['uni', 'hanse', 'berg', 'lichtenau'];

export function compareHospitalNames(left: string | null, right: string | null): number {
  const leftName = (left ?? '').toLocaleLowerCase('de-DE');
  const rightName = (right ?? '').toLocaleLowerCase('de-DE');
  const rank = (name: string) => {
    const index = HOSPITAL_ORDER.findIndex((part) => name.includes(part));
    return index === -1 ? HOSPITAL_ORDER.length : index;
  };
  return rank(leftName) - rank(rightName) || leftName.localeCompare(rightName, 'de-DE');
}
