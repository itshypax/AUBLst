import { beforeEach, describe, expect, it } from 'vitest';
import {
  em4ByteLength,
  em4SafeText,
  KEYWORD_NAME_MAX_BYTES,
  keywordNameProblem,
  loadAao,
  parseAao,
  pillsCategory,
  pillsFromText,
  pillsSignal,
  pillsToText,
} from './aao';
import { DEFAULT_AAO } from './aao-default';

describe('AAO', () => {
  beforeEach(() => localStorage.clear());

  it('converts like em4_safe_text', () => {
    expect(em4SafeText('B3 Gebäudebrand Straße')).toBe('B3 Gebaeudebrand Strasse');
    expect(em4SafeText('Café')).toBe('Cafe');
    expect(em4ByteLength('ä'.repeat(20))).toBe(40);
  });
  it('keeps unknown parts as free pills, case-insensitive', () => {
    const pills = pillsFromText('b3 gebäudebrand + Person vermisst', DEFAULT_AAO);
    expect(pills.map((p) => p.kind)).toEqual(['aao', 'free']);
    expect(pillsToText(pills)).toBe('B3 Gebäudebrand + Person vermisst');
    expect(pillsFromText('', DEFAULT_AAO)).toEqual([]);
  });
  it('takes category from the first coloured pill and signal from any', () => {
    const pills = pillsFromText('Person vermisst + RD2 Notfall mit NA + INFO Meldung', DEFAULT_AAO);
    expect(pillsCategory(pills)).toBe('medical');
    expect(pillsSignal(pills)).toBe(true);
    expect(pillsSignal(pillsFromText('INFO Meldung', DEFAULT_AAO))).toBe(false);
    expect(pillsSignal([])).toBe(true);
    expect(pillsCategory([{ kind: 'free', text: 'X' }])).toBeNull();
  });
  it('rejects broken AAOs and drops unknown fields', () => {
    expect(parseAao('nope')).toBeNull();
    expect(parseAao({ version: 2, keywords: [] })).toBeNull();
    expect(parseAao({ version: 1, keywords: [{ id: 'a', units: [] }] })).toBeNull();
    const parsed = parseAao({ version: 1, keywords: [{ id: 'a', name: 'A', category: 'fire', escalation: 'missing', signal: true, units: [{ type: 'HLF', count: 1, foo: 1 }], bar: 2 }] });
    expect(parsed?.keywords[0].escalation).toBeNull();
    expect(parsed?.keywords[0]).not.toHaveProperty('bar');
    expect(parsed?.keywords[0].units[0]).not.toHaveProperty('foo');
  });
  it('rejects names that pills could not tell apart', () => {
    const kw = (id: string, name: string) => ({ id, name, category: 'fire', escalation: null, signal: true, units: [] });
    expect(parseAao({ version: 1, keywords: [kw('a', 'B3 Brand'), kw('b', ' b3 brand ')] })).toBeNull();
    expect(parseAao({ version: 1, keywords: [kw('a', 'B3 + RD2')] })).toBeNull();
    expect(parseAao({ version: 1, keywords: [kw('a', 'B3+RD2'), kw('b', 'B3 Brand')] })).not.toBeNull();
    expect(keywordNameProblem('ÄRGER', ['ärger'])).toBe('Den Namen gibt es schon.');
    expect(keywordNameProblem('A + B', [])).toBe('Der Name darf kein " + " enthalten.');
    expect(keywordNameProblem('B3 Brand', ['B4 Brand'])).toBeNull();
  });
  it('ships a valid default AAO within the byte limits', () => {
    expect(DEFAULT_AAO.keywords).toHaveLength(27);
    expect(parseAao(DEFAULT_AAO)).toEqual(DEFAULT_AAO);
    for (const k of DEFAULT_AAO.keywords) expect(em4ByteLength(k.name)).toBeLessThanOrEqual(KEYWORD_NAME_MAX_BYTES);
  });
  it('falls back to the default AAO when storage is empty or broken', () => {
    localStorage.setItem('aublst.aao.v1', '{');
    expect(loadAao()).toEqual(DEFAULT_AAO);
  });
});
