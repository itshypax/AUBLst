// Kartenstil der Leitstelle und des Alarmmonitors. "normal" ist das Kartenbild der Mod,
// dunkel nur abgedunkelt; die anderen Stile sind eigene Bilder, die das Backend als
// map_styles meldet (nur Auenburg+).
export type MapStyleKind = 'normal' | 'stadtplan' | 'einsatzplan';
export type MapStyleMode = 'light' | 'dark';
export interface MapStyle {
  kind: MapStyleKind;
  mode: MapStyleMode;
}

export const MAP_STYLE_KINDS: Array<{ id: MapStyleKind; label: string }> = [
  { id: 'normal', label: 'Normal' },
  { id: 'stadtplan', label: 'Stadtplan' },
  { id: 'einsatzplan', label: 'Einsatzplan' },
];

export const DEFAULT_MAP_STYLE: MapStyle = { kind: 'stadtplan', mode: 'dark' };

// Abdunkeln des normalen Kartenbilds; Marker liegen darüber und bleiben hell.
export const NORMAL_DARK_FILTER = 'brightness(0.55) saturate(0.85)';

export function parseMapStyle(value: string | null): MapStyle {
  const [kind, mode] = (value ?? '').split('-');
  if (!MAP_STYLE_KINDS.some((entry) => entry.id === kind) || (mode !== 'light' && mode !== 'dark')) {
    return { ...DEFAULT_MAP_STYLE };
  }
  return { kind: kind as MapStyleKind, mode };
}

export function loadMapStyle(key: string, storage: Pick<Storage, 'getItem'> = localStorage): MapStyle {
  try {
    return parseMapStyle(storage.getItem(key));
  } catch {
    return { ...DEFAULT_MAP_STYLE };
  }
}

export function saveMapStyle(key: string, style: MapStyle, storage: Pick<Storage, 'setItem'> = localStorage): void {
  try {
    storage.setItem(key, `${style.kind}-${style.mode}`);
  } catch {
    // Ohne Speicher gilt die Auswahl nur bis zum Neuladen.
  }
}

/**
 * Welches Bild mit welchem Filter gezeigt wird. Bietet die Karte den Stil nicht an
 * (andere Mod, Bild aus der Datenbank), bleibt es beim normalen Bild.
 */
export function mapStyleSource(
  baseUrl: string,
  style: MapStyle,
  available: readonly string[],
): { src: string; filter: string } {
  if (!baseUrl) return { src: '', filter: 'none' };
  const key = `${style.kind}-${style.mode}`;
  if (style.kind !== 'normal' && available.includes(key) && !baseUrl.startsWith('blob:')) {
    const url = new URL(baseUrl, location.href);
    url.searchParams.set('style', key);
    return { src: url.href, filter: 'none' };
  }
  const dim = style.kind === 'normal' && style.mode === 'dark' && available.length > 0;
  return { src: baseUrl, filter: dim ? NORMAL_DARK_FILTER : 'none' };
}
