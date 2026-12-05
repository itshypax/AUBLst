<script lang="ts">
  import {
    deleteModVersion,
    fetchModReleases,
    formatBytes,
    formatLogTime,
    MOD_VERSION_STATUS_LABELS,
    newChannelCode,
    resendModAnnouncement,
    setChannelPublic,
    setChannelRole,
    setModVersionStatus,
    type AdminModChannel,
    type AdminModReleases,
    type AdminModVersion,
  } from '../../lib/admin';
  import { askConfirm } from '../../lib/state.svelte';

  const { key }: { key: string } = $props();

  let data = $state<AdminModReleases | null>(null);
  let error = $state('');
  let busy = $state(false);
  let code = $state<{ channel: string; value: string } | null>(null);
  let roleDrafts = $state<Record<number, string>>({});

  $effect(() => {
    void load(key);
  });

  async function load(current: string): Promise<void> {
    try {
      data = await fetchModReleases(current);
      error = '';
    } catch (cause) {
      error = (cause as Error).message;
    }
  }

  async function run(task: () => Promise<void>): Promise<void> {
    busy = true;
    try {
      await task();
      await load(key);
    } catch (cause) {
      error = (cause as Error).message;
    } finally {
      busy = false;
    }
  }

  function togglePublic(channel: AdminModChannel): Promise<void> {
    return run(async () => {
      if (!channel.public) {
        const ok = await askConfirm(
          `Kanal ${channel.name} öffentlich machen? Jeder Hub sieht dann die neueste Version, ohne Code.`,
        );
        if (!ok) return;
      }
      await setChannelPublic(key, channel.id, !channel.public);
    });
  }

  function makeCode(channel: AdminModChannel): Promise<void> {
    return run(async () => {
      if (channel.has_code) {
        const ok = await askConfirm(`Neuen Code für ${channel.name} erzeugen? Der bisherige Code gilt dann nicht mehr.`);
        if (!ok) return;
      }
      code = { channel: channel.name, value: await newChannelCode(key, channel.id) };
    });
  }

  function saveRole(channel: AdminModChannel): Promise<void> {
    return run(async () => {
      await setChannelRole(key, channel.id, (roleDrafts[channel.id] ?? channel.discord_role_id ?? '').trim());
      delete roleDrafts[channel.id];
    });
  }

  function shortRole(id: string): string {
    return `${id.slice(0, 4)}…${id.slice(-4)}`;
  }

  function toggleVersion(version: AdminModVersion): Promise<void> {
    return run(() => setModVersionStatus(key, version.id, version.status === 'published' ? 'withdrawn' : 'published'));
  }

  function resend(version: AdminModVersion): Promise<void> {
    return run(() => resendModAnnouncement(key, version.id));
  }

  function remove(channel: AdminModChannel, version: AdminModVersion): Promise<void> {
    return run(async () => {
      const ok = await askConfirm(
        `Version ${version.version} aus ${channel.name} löschen? Dateien, die keine andere Version braucht, räumt der Server danach weg.`,
      );
      if (ok) await deleteModVersion(key, version.id);
    });
  }
</script>

{#if error}<p class="error" role="alert">{error}</p>{/if}

{#if data}
  {#if !data.enabled}
    <p class="warn">
      Der Mod-Download ist auf diesem Server nicht eingerichtet. Dafür braucht die Backend-Konfiguration MOD_STORE_DIR und
      DL_SIGNING_KEY.
    </p>
  {/if}
  <p class="hint">
    Im Speicher liegen {data.store.files} Dateien mit {formatBytes(data.store.bytes)}{#if data.uploads}, {data.uploads} Uploads
      sind noch offen{/if}. Neue Versionen kommen mit AUBLstHub.exe --publish.
  </p>

  {#if code}
    <p class="code" role="status">
      Zugangscode für {code.channel}: <code>{code.value}</code>. Er wird nur jetzt angezeigt.
      <button class="ghost" onclick={() => (code = null)}>Ausblenden</button>
    </p>
  {/if}

  {#each data.channels as channel (channel.id)}
    <section class="sheet">
      <header>
        <h2>{channel.mod_id}, Kanal {channel.name}</h2>
        <span class="badge" class:public={channel.public}>{channel.public ? 'Öffentlich' : 'Privat'}</span>
        {#if !channel.public}
          <span class="hint">{channel.has_code ? 'mit Zugangscode' : 'noch ohne Zugangscode'}{#if channel.discord_role_id}, Tester-Rolle: {shortRole(channel.discord_role_id)}{/if}</span>
        {/if}
        <span class="actions">
          <button class="ghost" disabled={busy} onclick={() => makeCode(channel)}>
            {channel.has_code ? 'Neuen Code erzeugen' : 'Code erzeugen'}
          </button>
          <button class="ghost" disabled={busy} onclick={() => togglePublic(channel)}>
            {channel.public ? 'Privat machen' : 'Öffentlich machen'}
          </button>
        </span>
      </header>
      {#if !channel.public}
        <div class="role">
          <label for="role-{channel.id}">Discord-Rolle (ID)</label>
          <input
            id="role-{channel.id}"
            aria-label="Discord-Rolle (ID)"
            inputmode="numeric"
            value={roleDrafts[channel.id] ?? channel.discord_role_id ?? ''}
            oninput={(event) => (roleDrafts[channel.id] = event.currentTarget.value)}
          />
          <button class="ghost" disabled={busy} onclick={() => saveRole(channel)}>Speichern</button>
          <span class="hint">Leer lassen und speichern entfernt die Rolle.</span>
        </div>
      {/if}
      <table>
        <thead>
          <tr>
            <th>Version</th>
            <th>Stand</th>
            <th>AUBMP</th>
            <th>Dateien</th>
            <th>Download</th>
            <th>Angelegt</th>
            <th>Veröffentlicht</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          {#each channel.versions as version (version.id)}
            <tr class:dim={version.status !== 'published'}>
              <td><code>{version.version}</code></td>
              <td>{MOD_VERSION_STATUS_LABELS[version.status]}</td>
              <td>{version.base_label}</td>
              <td class="number">{version.file_count}</td>
              <td class="number">{formatBytes(version.download_bytes)}</td>
              <td>{formatLogTime(version.created_at)}</td>
              <td>{version.published_at ? formatLogTime(version.published_at) : '–'}</td>
              <td class="actions">
                <button class="ghost" disabled={busy} onclick={() => toggleVersion(version)}>
                  {version.status === 'published' ? 'Zurückziehen' : 'Veröffentlichen'}
                </button>
                <button class="ghost" disabled={busy} onclick={() => remove(channel, version)}>Löschen</button>
              </td>
            </tr>
            {#if version.discord_error}
              <tr>
                <td colspan="8" class="discord">
                  Discord-Meldung fehlgeschlagen: {version.discord_error}
                  <button class="ghost" disabled={busy} onclick={() => resend(version)}>Erneut senden</button>
                </td>
              </tr>
            {/if}
          {/each}
          {#if !channel.versions.length}
            <tr><td colspan="8" class="hint">Keine Version in diesem Kanal.</td></tr>
          {/if}
        </tbody>
      </table>
    </section>
  {/each}
  {#if !data.channels.length}
    <p class="hint">Noch kein Kanal. Den ersten legt AUBLstHub.exe --publish mit der ersten Version an.</p>
  {/if}
{:else if !error}
  <p class="hint">Downloads werden geladen.</p>
{/if}

<style>
  .sheet {
    padding: 12px 14px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
    overflow-x: auto;
  }
  header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 8px;
  }
  h2 {
    margin: 0;
    font-size: 14px;
  }
  .badge {
    padding: 2px 8px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    font-size: 12px;
    color: var(--text-dim);
  }
  .badge.public {
    color: var(--text);
  }
  .role {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
    font-size: 13px;
  }
  .role input {
    width: 200px;
  }
  header .actions {
    margin-left: auto;
  }
  .actions {
    display: flex;
    gap: 6px;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }
  th,
  td {
    padding: 8px 10px;
    text-align: left;
    border-bottom: 1px solid var(--border);
    white-space: nowrap;
  }
  th {
    font-weight: 600;
    color: var(--text-dim);
  }
  .number {
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  tr.dim td {
    color: var(--text-dim);
  }
  .code {
    margin: 0;
    padding: 10px 14px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
    font-size: 13px;
  }
  .code code {
    font-size: 15px;
    user-select: all;
  }
  .error {
    margin: 0;
    color: var(--danger-text);
    font-size: 13px;
  }
  .discord {
    color: var(--danger-text);
  }
  .warn {
    margin: 0;
    color: var(--warn-text);
    font-size: 13px;
  }
  .hint {
    margin: 0;
    color: var(--text-dim);
    font-size: 13px;
  }
</style>
