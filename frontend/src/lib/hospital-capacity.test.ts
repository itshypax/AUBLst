import { describe, expect, it } from 'vitest';
import { compareHospitalNames, hospitalBedFor, hospitalCapacityLabel, hospitalCapacityLevel } from './hospital-capacity';

describe('Klinikkapazität', () => {
  it('stuft 0 rot, 1 bis 2 gelb und ab 3 grün ein', () => {
    expect(hospitalCapacityLevel(0)).toBe('full');
    expect(hospitalCapacityLevel(1)).toBe('low');
    expect(hospitalCapacityLevel(2)).toBe('low');
    expect(hospitalCapacityLevel(3)).toBe('ok');
  });

  it('liefert Beschriftungen ohne Bettenzahl', () => {
    expect(hospitalCapacityLabel('full')).toBe('belegt');
    expect(hospitalCapacityLabel('low')).toBe('knapp');
    expect(hospitalCapacityLabel('ok')).toBe('verfügbar');
  });

  it('stuft mehr Vormerkungen als freie Betten als überbelegt ein', () => {
    expect(hospitalCapacityLevel(-1)).toBe('over');
    expect(hospitalCapacityLabel('over')).toBe('überbelegt');
  });

  it('lässt Normal wie im Spiel auf Intensiv ausweichen, nie umgekehrt', () => {
    expect(hospitalBedFor('ward', 1, 0)).toBe('ward');
    expect(hospitalBedFor('ward', 0, 2)).toBe('icu');
    expect(hospitalBedFor('ward', 0, 0)).toBeNull();
    expect(hospitalBedFor('icu', 3, 1)).toBe('icu');
    expect(hospitalBedFor('icu', 3, 0)).toBeNull();
  });

  it('ordnet die Auenburger Kliniken in der festen Reihenfolge', () => {
    const names = ['Lichtenau', 'Berg', 'D. Hansen Klinik', 'Uniklinik', 'Auenklinik'];
    expect(names.sort(compareHospitalNames)).toEqual(['Uniklinik', 'D. Hansen Klinik', 'Berg', 'Lichtenau', 'Auenklinik']);
  });
});
