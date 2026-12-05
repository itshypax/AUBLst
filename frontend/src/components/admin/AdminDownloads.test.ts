import { cleanup, fireEvent, render, screen } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import AdminDownloads from './AdminDownloads.svelte';
import type { AdminModReleases } from '../../lib/admin';
import { answerConfirm } from '../../lib/state.svelte';

const fetchMock = vi.fn();

function jsonResponse(status: number, body: unknown): Response {
  return { ok: status >= 200 && status < 300, status, json: () => Promise.resolve(body) } as unknown as Response;
}

function actionOf(call: unknown[]): string {
  return new URL(String(call[0]), 'http://localhost').searchParams.get('action') ?? '';
}

const releases: AdminModReleases = {
  enabled: true,
  store: { files: 496, bytes: 63 * 1024 * 1024 },
  uploads: 0,
  channels: [
    {
      id: 2,
      mod_id: 'AUBMP_Hypax_Submod',
      name: 'Test',
      public: false,
      has_code: false,
      discord_role_id: null,
      versions: [
        {
          id: 5,
          version: '0.2.0',
          base_label: '2.1',
          status: 'published',
          file_count: 14168,
          total_bytes: 2_000_000_000,
          download_bytes: 180 * 1024 * 1024,
          created_at: '2026-11-29 10:00:00',
          published_at: '2026-11-29 10:05:00',
          discord_error: null,
        },
      ],
    },
  ],
};

beforeEach(() => {
  fetchMock.mockReset();
  fetchMock.mockImplementation((url: string) =>
    Promise.resolve(
      url.includes('admin_mod_channel_update') ? jsonResponse(200, { ok: true, code: 'ABCD-EFGH-JKLM' }) : jsonResponse(200, releases),
    ),
  );
  vi.stubGlobal('fetch', fetchMock);
});

afterEach(() => {
  cleanup();
  vi.unstubAllGlobals();
});

describe('Downloads in der Zentrale', () => {
  it('zeigt Kanal und Versionen', async () => {
    render(AdminDownloads, { key: 'geheim' });

    await screen.findByText('0.2.0');
    expect(screen.getByText('Privat')).toBeTruthy();
    expect(screen.getByText('noch ohne Zugangscode')).toBeTruthy();
    expect(screen.getByText('180.0 MB')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Zurückziehen' })).toBeTruthy();
  });

  it('zeigt einen neuen Zugangscode einmal an', async () => {
    render(AdminDownloads, { key: 'geheim' });
    await screen.findByText('0.2.0');

    await fireEvent.click(screen.getByRole('button', { name: 'Code erzeugen' }));

    const status = await screen.findByRole('status');
    expect(status.textContent).toContain('ABCD-EFGH-JKLM');
    const call = fetchMock.mock.calls.find((c) => actionOf(c) === 'admin_mod_channel_update');
    expect(JSON.parse(call![1].body)).toEqual({ operator_key: 'geheim', channel_id: 2, new_code: true });
  });

  it('speichert eine Discord-Rolle am privaten Kanal', async () => {
    render(AdminDownloads, { key: 'geheim' });
    await screen.findByText('0.2.0');

    await fireEvent.input(screen.getByLabelText('Discord-Rolle (ID)'), { target: { value: '123456789012345678' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Speichern' }));

    await vi.waitFor(() => expect(fetchMock.mock.calls.map(actionOf)).toContain('admin_mod_channel_update'));
    const call = fetchMock.mock.calls.find((c) => actionOf(c) === 'admin_mod_channel_update');
    expect(JSON.parse(call![1].body)).toEqual({ operator_key: 'geheim', channel_id: 2, discord_role_id: '123456789012345678' });
  });

  it('zeigt die Tester-Rolle gekürzt am Kanal', async () => {
    const withRole = structuredClone(releases);
    withRole.channels[0].discord_role_id = '123456789012345678';
    fetchMock.mockImplementation(() => Promise.resolve(jsonResponse(200, withRole)));
    render(AdminDownloads, { key: 'geheim' });

    await screen.findByText(/Tester-Rolle: 1234…5678/);
  });

  it('löscht eine Version erst nach Rückfrage', async () => {
    render(AdminDownloads, { key: 'geheim' });
    await screen.findByText('0.2.0');

    await fireEvent.click(screen.getByRole('button', { name: 'Löschen' }));
    expect(fetchMock.mock.calls.map(actionOf)).not.toContain('admin_mod_version_delete');
    answerConfirm(true);

    await vi.waitFor(() => expect(fetchMock.mock.calls.map(actionOf)).toContain('admin_mod_version_delete'));
  });

  it('sendet eine fehlgeschlagene Discord-Meldung erneut', async () => {
    const failed = structuredClone(releases);
    failed.channels[0].versions[0].discord_error = 'Discord antwortet 503';
    fetchMock.mockImplementation(() => Promise.resolve(jsonResponse(200, failed)));
    render(AdminDownloads, { key: 'geheim' });

    await screen.findByText(/Discord-Meldung fehlgeschlagen: Discord antwortet 503/);
    await fireEvent.click(screen.getByRole('button', { name: 'Erneut senden' }));

    await vi.waitFor(() => expect(fetchMock.mock.calls.map(actionOf)).toContain('admin_mod_version_announce'));
    const call = fetchMock.mock.calls.find((c) => actionOf(c) === 'admin_mod_version_announce');
    expect(JSON.parse(call![1].body)).toEqual({ operator_key: 'geheim', version_id: 5 });
  });
});
