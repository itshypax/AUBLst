import type { Aao, AaoUnit } from './aao';
import type { EventCategory } from './classify';

type Row = [id: string, name: string, category: EventCategory, escalation: string, units: [string | string[], number, string?][]];

const NO_SIGNAL = new Set(['ktp', 'verl', 'sandienst', 'pol', 'info']);

const ROWS: Row[] = [
  ['b1', 'B1 Kleinbrand', 'fire', 'b2', [[['HLF', 'TLF'], 1]]],
  ['b2', 'B2 Mittelbrand', 'fire', 'b3', [['ELW', 1], ['HLF', 1], ['TLF', 1]]],
  ['b3', 'B3 Gebäudebrand', 'fire', 'b4', [['ELW', 1, 'Wache 1 zuerst'], ['HLF', 2], ['DLK', 1], ['RTW', 1]]],
  ['b4', 'B4 Gebäudebrand MiG', 'fire', '', [['KDOW', 1], ['ELW', 1], ['HLF', 3], ['DLK', 2], ['GWAS', 1], ['RTW', 2], ['NEF', 1]]],
  ['bma', 'BMA Brandmeldeanlage', 'fire', 'b3', [['ELW', 1], ['HLF', 1], ['DLK', 1]]],
  ['bpkw', 'B PKW Fahrzeugbrand', 'fire', 'b2', [['HLF', 1]]],
  ['blkw', 'B LKW / Bus', 'fire', 'b4', [['ELW', 1], ['HLF', 2], ['TLF', 1], ['RTW', 1]]],
  ['bwald', 'B Wald / Vegetation', 'fire', '', [['ELW', 1], ['HLF', 1], ['TLF', 2]]],
  ['bschiff', 'B Wasserfahrzeug', 'fire', '', [['ELW', 1], ['HLF', 1], [['FLB', 'KLB'], 1]]],
  ['h1', 'H1 Kleine Hilfe', 'thl', 'h2', [['HLF', 1]]],
  ['h2', 'H2 VU', 'thl', 'h3', [['HLF', 1], ['RTW', 1]]],
  ['h3', 'H3 VU eingeklemmt', 'thl', 'h4', [['ELW', 1], ['HLF', 2], ['RW', 1], ['RTW', 1], ['NEF', 1]]],
  ['h4', 'H4 VU Großfahrzeug / Zug', 'thl', 'manv', [['KDOW', 1], ['ELW', 1], ['HLF', 2], ['RW', 1], ['KLAF', 1], ['RTW', 2], ['NEF', 1]]],
  ['htuer', 'H Tür', 'thl', '', [['HLF', 1], ['RTW', 1]]],
  ['hhoehe', 'H Höhenrettung', 'thl', '', [['ELW', 1], ['DLK', 1], ['HLF', 1], ['RTW', 1]]],
  ['hwasser', 'W Person im Wasser', 'water', '', [['ELW', 1], ['HLF', 1], ['GWW', 1], [['FLB', 'KLB'], 1], ['RTW', 1]]],
  ['hkeller', 'W Keller unter Wasser', 'water', '', [['HLF', 1], ['WLF', 1]]],
  ['abc1', 'ABC1 Stoffaustritt', 'hazard', 'abc2', [['ELW', 1], ['HLF', 1], ['WLF', 1]]],
  ['abc2', 'ABC2 Gefahrgutunfall', 'hazard', '', [['KDOW', 1], ['ELW', 1], ['HLF', 2], ['WLF', 2], ['GWL', 1], ['RTW', 1], ['NEF', 1]]],
  ['rd1', 'RD1 Notfall', 'medical', 'rd2', [['RTW', 1]]],
  ['rd2', 'RD2 Notfall mit NA', 'medical', 'manv', [['RTW', 1], ['NEF', 1]]],
  ['ktp', 'KTP Krankentransport', 'medical', '', [['RTW', 1]]],
  ['verl', 'RD Verlegung', 'medical', '', [['ITW', 1]]],
  ['manv', 'MANV', 'medical', '', [['ELW', 1], ['ORGL', 1], ['RTW', 4], ['NEF', 2], ['GWSAN', 1]]],
  ['sandienst', 'RD Sanitätsdienst', 'medical', '', [['GWSAN', 1], ['RTW', 1]]],
  ['pol', 'POL Polizeilage', 'other', '', []],
  ['info', 'INFO Meldung', 'info', '', []],
];

function unit([type, count, note]: [string | string[], number, string?]): AaoUnit {
  // The only note in the shipped AAO is a station preference.
  return note ? { type, count, prefer: { stations: ['1'], vehicles: [] } } : { type, count };
}

export const DEFAULT_AAO: Aao = {
  version: 1,
  keywords: ROWS.map(([id, name, category, escalation, units]) => ({
    id,
    name,
    category,
    escalation: escalation || null,
    signal: !NO_SIGNAL.has(id),
    units: units.map(unit),
  })),
};
