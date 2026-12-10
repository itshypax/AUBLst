import { cleanup, fireEvent, render, screen } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { OPERATOR_KEY_STORAGE } from '../../lib/admin';
import AdminPage from './AdminPage.svelte';

const fetchMock = vi.fn();

function jsonResponse(status: number, body: unknown): Response {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) } as unknown as Response;
}

function actionOf(call: unknown[]): string {
  return new URL(String(call[0]), 'http://localhost').searchParams.get('action') ?? '';
}

beforeEach(() => {
  sessionStorage.clear();
  location.hash = '';
  fetchMock.mockReset();
  fetchMock.mockImplementation((url: string) =>
    Promise.resolve(
      url.includes('metrics_summary')
        ? jsonResponse(200, { enabled: true, days_back: 30, days: [] })
        : jsonResponse(200, { mods: [] }),
    ),
  );
  vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Zentrale', () => {
  it('fragt ohne Discord-Anmeldung auf dem Server zuerst den Schlüssel ab', async () => {
    render(AdminPage);

    expect(await screen.findByLabelText('Betreiber-Schlüssel')).toBeTruthy();
    expect(fetchMock.mock.calls.map(actionOf)).toEqual(['admin_whoami']);
    expect(screen.queryByText('Mit Discord anmelden')).toBeNull();
  });

  it('bietet Discord an und den Schlüssel nur als Rückfall', async () => {
    fetchMock.mockImplementation(() => Promise.resolve(jsonResponse(200, { user: null, discord: true })));
    render(AdminPage);

    const link = await screen.findByRole('link', { name: 'Mit Discord anmelden' });
    expect(link.getAttribute('href')).toBe('/backend/discord.php/admin');
    expect(screen.queryByLabelText('Betreiber-Schlüssel')).toBeNull();
    await fireEvent.click(screen.getByRole('button', { name: 'Mit Betreiberschlüssel anmelden' }));
    expect(screen.getByLabelText('Betreiber-Schlüssel')).toBeTruthy();
  });

  it('lässt eine Discord-Sitzung ohne Schlüssel herein und meldet sie ab', async () => {
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(
        url.includes('admin_whoami')
          ? jsonResponse(200, { user: { name: 'Hypax' }, discord: true })
          : jsonResponse(200, { mods: [], ok: true }),
      ),
    );
    render(AdminPage);

    await screen.findByRole('table');
    expect(screen.getByText('Hypax')).toBeTruthy();
    const modsCall = fetchMock.mock.calls.find((call) => actionOf(call) === 'admin_mods');
    expect(JSON.parse(modsCall![1].body)).toEqual({ operator_key: '' });

    await fireEvent.click(screen.getByRole('button', { name: 'Abmelden' }));
    expect(fetchMock.mock.calls.map(actionOf)).toContain('admin_logout');
    expect(await screen.findByText('Mit Discord anmelden')).toBeTruthy();
  });

  it('schickt eine abgelaufene Discord-Sitzung zurück zur Anmeldung', async () => {
    fetchMock.mockImplementation((url: string) =>
      Promise.resolve(
        url.includes('admin_whoami')
          ? jsonResponse(200, { user: { name: 'Hypax' }, discord: true })
          : jsonResponse(403, { error: 'Dein Discord-Konto hat keine Betreiberrechte oder die Anmeldung ist abgelaufen.' }),
      ),
    );
    render(AdminPage);

    expect(await screen.findByText('Mit Discord anmelden')).toBeTruthy();
    expect(screen.getByRole('alert').textContent).toContain('Bitte neu anmelden');
    expect(screen.queryByText('Hypax')).toBeNull();
  });

  it('zeigt eine abgelehnte Discord-Anmeldung und räumt die Adresse auf', async () => {
    history.replaceState(null, '', '/admin/?login=denied#downloads');
    fetchMock.mockImplementation(() => Promise.resolve(jsonResponse(200, { user: null, discord: true })));
    render(AdminPage);

    expect((await screen.findByRole('alert')).textContent).toContain('keine Betreiberrechte');
    expect(location.search).toBe('');
    expect(location.hash).toBe('#downloads');
    history.replaceState(null, '', '/');
  });

  it('prüft den gemerkten Schlüssel und zeigt die Mods', async () => {
    sessionStorage.setItem(OPERATOR_KEY_STORAGE, 'geheim');
    render(AdminPage);

    await screen.findByRole('table');
    expect(fetchMock.mock.calls.map(actionOf)).toContain('admin_whoami');
    const modsCall = fetchMock.mock.calls.find((call) => actionOf(call) === 'admin_mods');
    expect(JSON.parse(modsCall![1].body)).toEqual({ operator_key: 'geheim' });
    expect(screen.queryByLabelText('Betreiber-Schlüssel')).toBeNull();
  });

  it('verwirft einen abgelehnten Schlüssel und zeigt die Fehlermeldung', async () => {
    sessionStorage.setItem(OPERATOR_KEY_STORAGE, 'falsch');
    fetchMock.mockResolvedValue(jsonResponse(403, { error: 'Der Betreiber-Schlüssel stimmt nicht.' }));
    render(AdminPage);

    expect(await screen.findByLabelText('Betreiber-Schlüssel')).toBeTruthy();
    expect(screen.getByRole('alert').textContent).toContain('stimmt nicht');
    expect(sessionStorage.getItem(OPERATOR_KEY_STORAGE)).toBeNull();
  });

  it('merkt sich einen eingegebenen Schlüssel nach erfolgreicher Prüfung', async () => {
    render(AdminPage);

    await fireEvent.input(await screen.findByLabelText('Betreiber-Schlüssel'), { target: { value: 'geheim' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Anmelden' }));

    await screen.findByRole('table');
    expect(sessionStorage.getItem(OPERATOR_KEY_STORAGE)).toBe('geheim');
  });

  it('wechselt den Bereich und merkt ihn im Hash', async () => {
    sessionStorage.setItem(OPERATOR_KEY_STORAGE, 'geheim');
    render(AdminPage);
    await screen.findByRole('table');

    await fireEvent.click(screen.getByRole('button', { name: 'Statistik' }));

    await screen.findByText('Noch keine Sitzung erfasst');
    expect(location.hash).toBe('#statistics');
    expect(fetchMock.mock.calls.map(actionOf)).toContain('statistics_summary');
  });

  it('öffnet alte Messwerte-Lesezeichen in der Statistik', async () => {
    sessionStorage.setItem(OPERATOR_KEY_STORAGE, 'geheim');
    location.hash = '#metrics';
    render(AdminPage);

    await screen.findByText('Noch keine Sitzung erfasst');
    expect(screen.getByRole('button', { name: 'Statistik' }).classList.contains('active')).toBe(true);
  });
});
