import { describe, expect, it } from 'vitest';
import { Hospital, MessageSquareText, Radio, Ship, TrainTram, TriangleAlert } from './fontawesome-icons';
import { logKind } from './log-kinds';
import type { LogRow } from './types';

function row(overrides: Partial<LogRow>): LogRow {
  return {
    id: 1,
    type: 'vehicle',
    entity_id: '2_RTW_1',
    event_id: null,
    message: '',
    long_message: '',
    state: 'active',
    updated_at: '2026-12-11 18:54:00',
    ...overrides,
  };
}

describe('logKind', () => {
  it('erkennt die Verkehrslage am Code des Spiels, auch noch als HTML-Entität', () => {
    expect(
      logKind(row({ type: 'global', entity_id: '', message: '&#x1F6A2', long_message: 'Schiffsverkehr gesperrt' })),
    ).toMatchObject({ icon: Ship, tone: 'lage', label: 'Schiffsverkehr' });
    expect(
      logKind(row({ type: 'global', entity_id: '', message: '\u{1F68A}', long_message: 'Tramverkehr gesperrt' })),
    ).toMatchObject({ icon: TrainTram, tone: 'lage' });
  });

  it('zeigt eine unbekannte globale Meldung als Lage', () => {
    expect(
      logKind(row({ type: 'global', entity_id: '', message: 'Lage', long_message: 'Tramverkehr eingestellt' })),
    ).toMatchObject({ icon: TriangleAlert, tone: 'lage' });
  });

  it('unterscheidet OrgL-Zuweisung, Sprechwunsch und Funkmeldung', () => {
    expect(
      logKind(row({ message: 'OrgL-Klinik', long_message: 'RD AUB 02 RTW 01 // Zuweisung OrgL: Uniklinik' })),
    ).toMatchObject({ icon: Hospital, tone: 'orgl' });
    expect(logKind(row({ message: 'Sprechwunsch', long_message: 'ASB AUB 41 RTW 09 mit Sprechwunsch' }))).toMatchObject(
      { icon: MessageSquareText, tone: 'speech' },
    );
    expect(logKind(row({ message: 'Rückmeldung', long_message: 'Lage unter Kontrolle' }))).toMatchObject({
      icon: Radio,
      tone: 'radio',
    });
  });
});
