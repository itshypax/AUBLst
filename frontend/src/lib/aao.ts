// Die AAO (Alarm- und Ausrückeordnung) lebt im Browser; der Server sieht nur Stichwort-Text und Freigabe-Code.
import type { EventCategory } from './classify';

export interface AaoUnit {
  type: string | string[];
  count: number;
  mode?: string;
  prefer?: { stations: string[]; vehicles: string[] };
}

export interface AaoKeyword {
  id: string;
  name: string;
  category: EventCategory;
  escalation: string | null;
  signal: boolean;
  units: AaoUnit[];
}

export interface Aao {
  version: 1;
  keywords: AaoKeyword[];
}

export type KeywordPill = { kind: 'aao'; keyword: AaoKeyword } | { kind: 'free'; text: string };

export const KEYWORD_MAX_BYTES = 40;
export const KEYWORD_NAME_MAX_BYTES = 30;
export const KEYWORD_TEXT_MAX_BYTES = 60;

const STORAGE_KEY = 'aublst.aao.v1';
const PILL_SEPARATOR = ' + ';
const CATEGORIES: readonly EventCategory[] = ['fire', 'hazard', 'water', 'thl', 'medical', 'info', 'other'];
const UMLAUTS: Record<string, string> = { Ä: 'Ae', Ö: 'Oe', Ü: 'Ue', ä: 'ae', ö: 'oe', ü: 'ue', ẞ: 'SS', ß: 'ss' };

// Mirrors em4_safe_text in backend/src/repository.php so byte counts match the server.
export function em4SafeText(text: string): string {
  return text
    .replace(/[ÄÖÜäöüẞß]/g, (c) => UMLAUTS[c])
    .normalize('NFKD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^\x20-\x7E]/g, '');
}

export function em4ByteLength(text: string): number {
  return em4SafeText(text).length;
}

const isRecord = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v);
const isStringList = (v: unknown): v is string[] => Array.isArray(v) && v.every((s) => typeof s === 'string');

function parseUnit(raw: unknown): AaoUnit | null {
  if (!isRecord(raw)) return null;
  const { type, count, mode, prefer } = raw;
  const typeOk = typeof type === 'string' ? type.trim() !== '' : isStringList(type) && type.length > 0 && type.every((t) => t.trim() !== '');
  if (!typeOk || typeof count !== 'number' || !Number.isInteger(count) || count < 1 || count > 20) return null;
  const unit: AaoUnit = { type: type as string | string[], count };
  if (typeof mode === 'string' && mode) unit.mode = mode;
  if (isRecord(prefer) && isStringList(prefer.stations) && isStringList(prefer.vehicles)) {
    unit.prefer = { stations: [...prefer.stations], vehicles: [...prefer.vehicles] };
  }
  return unit;
}

// Pills are stored as names joined by the separator, so names must be unique and must not contain it.
export function keywordNameProblem(name: string, otherNames: string[]): string | null {
  const trimmed = name.trim();
  const key = trimmed.toLocaleLowerCase('de');
  if (!trimmed) return 'Der Name darf nicht leer sein.';
  if (em4ByteLength(trimmed) > KEYWORD_NAME_MAX_BYTES) return 'Der Name ist zu lang.';
  if (trimmed.includes(PILL_SEPARATOR)) return `Der Name darf kein "${PILL_SEPARATOR}" enthalten.`;
  if (otherNames.some((other) => other.trim().toLocaleLowerCase('de') === key)) return 'Den Namen gibt es schon.';
  return null;
}

export function parseAao(raw: unknown): Aao | null {
  if (!isRecord(raw) || raw.version !== 1 || !Array.isArray(raw.keywords)) return null;
  const keywords: AaoKeyword[] = [];
  const ids = new Set<string>();
  for (const k of raw.keywords) {
    if (!isRecord(k) || typeof k.id !== 'string' || !k.id || ids.has(k.id) || typeof k.name !== 'string' || !Array.isArray(k.units)) return null;
    const name = k.name.trim();
    if (keywordNameProblem(name, keywords.map((x) => x.name))) return null;
    const units = k.units.map(parseUnit);
    if (units.some((u) => u === null)) return null;
    ids.add(k.id);
    keywords.push({
      id: k.id,
      name,
      category: CATEGORIES.includes(k.category as EventCategory) ? (k.category as EventCategory) : 'other',
      escalation: typeof k.escalation === 'string' ? k.escalation : null,
      signal: typeof k.signal === 'boolean' ? k.signal : true,
      units: units as AaoUnit[],
    });
  }
  for (const k of keywords) if (k.escalation === k.id || !ids.has(k.escalation ?? '')) k.escalation = null;
  return { version: 1, keywords };
}

export function loadAao(): Aao {
  try {
    const parsed = parseAao(JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null'));
    if (parsed) return parsed;
  } catch {
    // broken or unavailable storage falls through to the default
  }
  return structuredClone(DEFAULT_AAO);
}

export function saveAao(aao: Aao): void {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify(aao));
  } catch {
    // storage full or blocked: the AAO then lives for this session only
  }
}

export function pillsFromText(text: string | null | undefined, aao: Aao): KeywordPill[] {
  const byName = new Map(aao.keywords.map((k) => [k.name.toLocaleLowerCase('de'), k]));
  return (text ?? '')
    .split(PILL_SEPARATOR)
    .map((part) => part.trim())
    .filter(Boolean)
    .map((part) => {
      const keyword = byName.get(part.toLocaleLowerCase('de'));
      return keyword ? { kind: 'aao', keyword } : { kind: 'free', text: part };
    });
}

export function pillsToText(pills: KeywordPill[]): string {
  return pills.map((p) => (p.kind === 'aao' ? p.keyword.name : p.text)).join(PILL_SEPARATOR);
}

export function pillsCategory(pills: KeywordPill[]): EventCategory | null {
  const first = pills.find((p) => p.kind === 'aao');
  return first?.kind === 'aao' ? first.keyword.category : null;
}

// Free text alone still rings; only AAO keywords can opt out of the signal.
export function pillsSignal(pills: KeywordPill[]): boolean {
  const aao = pills.filter((p) => p.kind === 'aao');
  return aao.length === 0 || aao.some((p) => p.keyword.signal);
}

import { DEFAULT_AAO } from './aao-default';
