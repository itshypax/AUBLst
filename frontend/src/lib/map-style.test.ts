import { describe, expect, it } from 'vitest';
import { DEFAULT_MAP_STYLE, mapStyleSource, NORMAL_DARK_FILTER, parseMapStyle } from './map-style';

const BASE = 'https://lst.example/api.php?action=map_asset&mod_id=AUBPlus&v=abc';
const AUB_STYLES = ['stadtplan-light', 'stadtplan-dark', 'einsatzplan-light', 'einsatzplan-dark'];

describe('Kartenstil', () => {
  it('liest gespeicherte Werte und fällt sonst auf Stadtplan dunkel zurück', () => {
    expect(parseMapStyle('einsatzplan-light')).toEqual({ kind: 'einsatzplan', mode: 'light' });
    expect(parseMapStyle('normal-dark')).toEqual({ kind: 'normal', mode: 'dark' });
    expect(parseMapStyle(null)).toEqual(DEFAULT_MAP_STYLE);
    expect(parseMapStyle('kontrast-dark')).toEqual(DEFAULT_MAP_STYLE);
    expect(DEFAULT_MAP_STYLE).toEqual({ kind: 'stadtplan', mode: 'dark' });
  });

  it('holt Stadtplan und Einsatzplan als eigenes Bild', () => {
    const { src, filter } = mapStyleSource(BASE, { kind: 'stadtplan', mode: 'dark' }, AUB_STYLES);
    expect(new URL(src).searchParams.get('style')).toBe('stadtplan-dark');
    expect(new URL(src).searchParams.get('v')).toBe('abc');
    expect(filter).toBe('none');
  });

  it('dunkelt die normale Karte nur ab, statt ein Bild zu laden', () => {
    expect(mapStyleSource(BASE, { kind: 'normal', mode: 'dark' }, AUB_STYLES)).toEqual({ src: BASE, filter: NORMAL_DARK_FILTER });
    expect(mapStyleSource(BASE, { kind: 'normal', mode: 'light' }, AUB_STYLES)).toEqual({ src: BASE, filter: 'none' });
  });

  it('lässt Karten ohne Stile unverändert', () => {
    expect(mapStyleSource(BASE, DEFAULT_MAP_STYLE, [])).toEqual({ src: BASE, filter: 'none' });
    expect(mapStyleSource(BASE, { kind: 'normal', mode: 'dark' }, [])).toEqual({ src: BASE, filter: 'none' });
    expect(mapStyleSource('blob:x', DEFAULT_MAP_STYLE, AUB_STYLES)).toEqual({ src: 'blob:x', filter: 'none' });
    expect(mapStyleSource('', DEFAULT_MAP_STYLE, AUB_STYLES).src).toBe('');
  });
});
