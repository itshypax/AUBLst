import {
  Biohazard,
  Hospital,
  MessageSquareText,
  Radio,
  Ship,
  Siren,
  Train,
  TrainTram,
  TriangleAlert,
  TruckMedical,
  UserDoctor,
  type FontAwesomeIconDefinition,
} from './fontawesome-icons';
import { isSpeechRequest } from './speech-requests';
import { decodeEntities } from './text';
import type { LogRow } from './types';

export type LogKindTone = 'lage' | 'orgl' | 'speech' | 'radio';

export interface LogKind {
  icon: FontAwesomeIconDefinition;
  label: string;
  tone: LogKindTone;
}

// The game sends these codes in `message` (LSTsync, LSTMessage), the readable text is long_message.
const LAGE: Record<string, Omit<LogKind, 'tone'>> = {
  '\u{1F6A2}': { icon: Ship, label: 'Schiffsverkehr' },
  '\u{1F68A}': { icon: TrainTram, label: 'Tramverkehr' },
  '\u{1F686}': { icon: Train, label: 'Zugverkehr' },
  '\u{1F692}': { icon: Siren, label: 'Alarmstufe' },
  '\u{1F691}': { icon: TruckMedical, label: 'Rettungsmittelknappheit' },
  '\u{1FA7A}': { icon: UserDoctor, label: 'Notarztbegleitung' },
};

export function logKind(row: LogRow): LogKind {
  const code = decodeEntities(row.message).trim();
  const lage = LAGE[code];
  if (lage) return { ...lage, tone: 'lage' };
  if (row.type === 'global') return { icon: TriangleAlert, label: 'Lage', tone: 'lage' };
  if (isSpeechRequest(row)) return { icon: MessageSquareText, label: 'Sprechwunsch', tone: 'speech' };
  if (code === 'OrgL-Klinik') return { icon: Hospital, label: 'Klinikzuweisung OrgL', tone: 'orgl' };
  if (code === 'DESI_START' || code === 'DESI_STOP') return { icon: Biohazard, label: 'Desinfektion', tone: 'radio' };
  return { icon: Radio, label: 'Funkmeldung', tone: 'radio' };
}
