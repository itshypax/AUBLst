import { cleanup, fireEvent, render, screen } from '@testing-library/svelte';
import { tick } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { loadAao, type Aao } from '../lib/aao';
import { DEFAULT_AAO } from '../lib/aao-default';
import { answerConfirm, app, resetSessionData } from '../lib/state.svelte';
import AaoEditorModal from './AaoEditorModal.svelte';

const library = vi.hoisted(() => ({ fetchSharedAao: vi.fn(), shareAao: vi.fn() }));
vi.mock('../lib/aao-library', () => library);

const SMALL_AAO: Aao = {
  version: 1,
  keywords: [{ id: 'x1', name: 'X Testlage', category: 'fire', escalation: null, signal: true, units: [{ type: 'HLF', count: 1 }] }],
};

beforeEach(() => {
  localStorage.clear();
  resetSessionData();
  app.sessionToken = 'demo';
  app.stateHealthy = true;
  app.connected = true;
  app.lastSuccessfulSync = Date.now();
  app.modId = 'AUBMP';
  app.aao = structuredClone(DEFAULT_AAO);
  app.aaoEditorOpen = true;
  library.fetchSharedAao.mockReset();
  library.shareAao.mockReset();
});

afterEach(() => {
  if (app.confirmDialog) answerConfirm(false);
  cleanup();
});

const keyword = (name: string) => app.aao.keywords.find((k) => k.name === name);

async function select(name: string): Promise<void> {
  await fireEvent.click(screen.getByRole('button', { name }));
}

describe('AaoEditorModal', () => {
  it('creates, copies and deletes a keyword', async () => {
    render(AaoEditorModal);

    await fireEvent.click(screen.getByRole('button', { name: 'Neu' }));
    expect(app.aao.keywords.at(-1)?.name).toBe('Neues Stichwort');
    expect((screen.getByLabelText('Name (im Spiel sichtbar)') as HTMLInputElement).value).toBe('Neues Stichwort');
    expect(loadAao().keywords).toHaveLength(DEFAULT_AAO.keywords.length + 1);
    await fireEvent.click(screen.getByRole('button', { name: 'Neu' }));
    expect(app.aao.keywords.at(-1)?.name).toBe('Neues Stichwort 2');

    await select('B3 Gebäudebrand');
    await fireEvent.click(screen.getByRole('button', { name: 'Kopieren' }));
    const copy = keyword('B3 Gebäudebrand (Kopie)');
    expect(copy).toBeDefined();
    expect(copy?.id).not.toBe('b3');
    expect(copy?.units).toEqual(keyword('B3 Gebäudebrand')?.units);
    await select('B3 Gebäudebrand');
    await fireEvent.click(screen.getByRole('button', { name: 'Kopieren' }));
    expect(keyword('B3 Gebäudebrand (Kopie 2)')).toBeDefined();
    await select('B3 Gebäudebrand (Kopie)');

    await fireEvent.click(screen.getByRole('button', { name: 'Stichwort löschen' }));
    expect(app.confirmDialog?.message).toContain('B3 Gebäudebrand (Kopie)');
    expect(keyword('B3 Gebäudebrand (Kopie)')).toBeDefined();
    answerConfirm(true);
    await vi.waitFor(() => expect(keyword('B3 Gebäudebrand (Kopie)')).toBeUndefined());
    expect(loadAao().keywords.some((k) => k.name === 'B3 Gebäudebrand (Kopie)')).toBe(false);
  });

  it('limits the name to 30 bytes', async () => {
    render(AaoEditorModal);
    await select('B3 Gebäudebrand');
    const input = screen.getByLabelText('Name (im Spiel sichtbar)');

    // Each Ä becomes "Ae" in the game, so 15 of them plus one letter are 31 bytes.
    await fireEvent.input(input, { target: { value: `${'Ä'.repeat(15)}x` } });
    expect(input.getAttribute('aria-invalid')).toBe('true');
    expect(keyword('B3 Gebäudebrand')).toBeDefined();
    expect(loadAao().keywords.find((k) => k.id === 'b3')?.name).toBe('B3 Gebäudebrand');

    await fireEvent.input(input, { target: { value: 'Ä'.repeat(15) } });
    expect(input.getAttribute('aria-invalid')).toBe('false');
    expect(app.aao.keywords.find((k) => k.id === 'b3')?.name).toBe('Ä'.repeat(15));

    await fireEvent.input(input, { target: { value: 'b4 gebäudebrand mig' } });
    expect(input.getAttribute('aria-invalid')).toBe('true');
    expect(screen.getByText('Den Namen gibt es schon.')).toBeTruthy();
    expect(app.aao.keywords.find((k) => k.id === 'b3')?.name).toBe('Ä'.repeat(15));

    await fireEvent.input(input, { target: { value: 'B3 + RD2' } });
    expect(screen.getByText('Der Name darf kein " + " enthalten.')).toBeTruthy();
    expect(loadAao().keywords.find((k) => k.id === 'b3')?.name).toBe('Ä'.repeat(15));
  });

  it('edits units', async () => {
    render(AaoEditorModal);
    await select('H1 Kleine Hilfe');

    await fireEvent.click(screen.getByRole('button', { name: 'RTW' }));
    const units = () => app.aao.keywords.find((k) => k.id === 'h1')?.units ?? [];
    expect(units()).toEqual([{ type: 'HLF', count: 1 }, { type: 'RTW', count: 1 }]);

    await fireEvent.change(screen.getAllByLabelText('Modus')[1], { target: { value: 'Mit Notarzt' } });
    await fireEvent.change(screen.getAllByLabelText('Bevorzugte Wachen')[1], { target: { value: '2, 3' } });
    expect(units()[1]).toEqual({ type: 'RTW', count: 1, mode: 'Mit Notarzt', prefer: { stations: ['2', '3'], vehicles: [] } });

    await fireEvent.click(screen.getAllByRole('button', { name: 'Nach oben' })[1]);
    expect(units().map((u) => u.type)).toEqual(['RTW', 'HLF']);
    await fireEvent.click(screen.getAllByRole('button', { name: 'Nach unten' })[0]);
    expect(units().map((u) => u.type)).toEqual(['HLF', 'RTW']);
    expect(loadAao().keywords.find((k) => k.id === 'h1')?.units[1].mode).toBe('Mit Notarzt');
  });

  it('imports only valid files after confirmation', async () => {
    render(AaoEditorModal);
    const fileInput = screen.getByLabelText('AAO-Datei');

    await fireEvent.change(fileInput, { target: { files: [new File(['{kaputt'], 'kaputt.json')] } });
    expect(await screen.findByText('Die Datei ist keine gültige AAO.')).toBeTruthy();
    expect(app.aao.keywords).toHaveLength(DEFAULT_AAO.keywords.length);

    await fireEvent.change(fileInput, { target: { files: [new File([JSON.stringify(SMALL_AAO)], 'aao.json')] } });
    await vi.waitFor(() => expect(app.confirmDialog).not.toBeNull());
    expect(app.aao.keywords).toHaveLength(DEFAULT_AAO.keywords.length);
    answerConfirm(true);
    await vi.waitFor(() => expect(app.aao.keywords.map((k) => k.name)).toEqual(['X Testlage']));
    expect(loadAao().keywords.map((k) => k.name)).toEqual(['X Testlage']);
  });

  it('warns about a share code from another mod', async () => {
    library.fetchSharedAao.mockResolvedValue({ aao: structuredClone(SMALL_AAO), name: 'Fremde AAO', modId: 'LAMOD' });
    render(AaoEditorModal);

    await fireEvent.input(screen.getByLabelText('AAO per Code laden'), { target: { value: 'abc123' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Laden' }));
    await vi.waitFor(() => expect(app.confirmDialog).not.toBeNull());

    expect(library.fetchSharedAao).toHaveBeenCalledWith('ABC123');
    expect(app.confirmDialog?.message).toContain('LAMOD');
    expect(app.confirmDialog?.message).toContain('AUBMP');
    expect(app.aao.keywords).toHaveLength(DEFAULT_AAO.keywords.length);
    answerConfirm(true);
    await vi.waitFor(() => expect(app.aao.keywords.map((k) => k.name)).toEqual(['X Testlage']));
  });

  it('resets to the default AAO after confirmation', async () => {
    app.aao = structuredClone(SMALL_AAO);
    render(AaoEditorModal);

    await fireEvent.click(screen.getByRole('button', { name: 'Zurücksetzen' }));
    answerConfirm(false);
    await tick();
    expect(app.aao.keywords.map((k) => k.name)).toEqual(['X Testlage']);

    await fireEvent.click(screen.getByRole('button', { name: 'Zurücksetzen' }));
    answerConfirm(true);
    await vi.waitFor(() => expect(app.aao).toEqual(DEFAULT_AAO));
    expect(loadAao()).toEqual(DEFAULT_AAO);
  });
});
