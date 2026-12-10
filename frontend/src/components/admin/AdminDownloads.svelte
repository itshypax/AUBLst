<script lang="ts">
  import {
    copyModVersion,
    createChannel,
    createChannelCode,
    deleteChannelCode,
    deleteModVersion,
    fetchDiscordRoles,
    fetchModReleases,
    formatBytes,
    formatLogTime,
    MOD_VERSION_STATUS_LABELS,
    parseNotes,
    resendModAnnouncement,
    saveMod,
    setModVersionNotes,
    setModVersionStatus,
    updateChannel,
    type AdminModChannel,
    type AdminModCode,
    type AdminModReleases,
    type AdminModVersion,
    type DiscordRole,
  } from '../../lib/admin';
  import { askConfirm } from '../../lib/state.svelte';

  const { key }: { key: string } = $props();

  // Wie MOD_ANNOUNCED_CHANNEL im Backend: nur dieser Kanal meldet sich bei Discord.
  const ANNOUNCED_CHANNEL = 'Stabil';

  let data = $state<AdminModReleases | null>(null);
  let roles = $state<DiscordRole[]>([]);
  let error = $state('');
  let busy = $state(false);
  let shownCode = $state<{ channelId: number; label: string; value: string } | null>(null);
  let codeLabels = $state<Record<number, string>>({});
  let roleDrafts = $state<Record<number, string>>({});
  let rename = $state<{ target: string; value: string } | null>(null);
  let newChannel = $state<{ modId: string; value: string } | null>(null);
  let notes = $state<{ version: AdminModVersion; channel: string; value: string } | null>(null);

  // Kanäle kommen flach vom Server, die Seite zeigt sie je Mod.
  const mods = $derived.by(() => {
    const groups = new Map<string, AdminModChannel[]>();
    for (const channel of data?.channels ?? []) groups.set(channel.mod_id, [...(groups.get(channel.mod_id) ?? []), channel]);
    return [...groups].map(([modId, channels]) => ({
      modId,
      name: data?.mod_names[modId] ?? modId,
      channels,
      drafts: channels.flatMap((channel) => channel.versions.filter((v) => v.status === 'draft').map((version) => ({ channel, version }))),
    }));
  });

  $effect(() => {
    void load(key);
    fetchDiscordRoles(key).then(
      (list) => (roles = list),
      () => (roles = []),
    );
  });

  async function load(current: string): Promise<void> {
    try {
      data = await fetchModReleases(current);
      error = '';
    } catch (cause) {
      error = (cause as Error).message;
    }
  }

  async function run(task: () => Promise<unknown>): Promise<void> {
    busy = true;
    try {
      await task();
      await load(key);
    } catch (cause) {
      // Neu laden, damit Felder wie die Rollenauswahl wieder den Stand des Servers zeigen.
      const message = (cause as Error).message;
      await load(key);
      error = message;
    } finally {
      busy = false;
    }
  }

  function siblings(channel: AdminModChannel): AdminModChannel[] {
    return data?.channels.filter((c) => c.mod_id === channel.mod_id && c.id !== channel.id) ?? [];
  }

  function hasVersion(channel: AdminModChannel, version: string): boolean {
    return channel.versions.some((v) => v.version === version);
  }

  function copyTargets(channel: AdminModChannel, version: AdminModVersion): AdminModChannel[] {
    return version.status === 'published' ? siblings(channel).filter((c) => !hasVersion(c, version.version)) : [];
  }

  function stableTarget(channel: AdminModChannel, version: AdminModVersion): AdminModChannel | undefined {
    return copyTargets(channel, version).find((c) => c.name === ANNOUNCED_CHANNEL);
  }

  function alsoIn(channel: AdminModChannel, version: AdminModVersion): string[] {
    return siblings(channel)
      .filter((c) => c.versions.some((v) => v.version === version.version && v.status === 'published'))
      .map((c) => c.name);
  }

  function roleName(id: string): string {
    return roles.find((role) => role.id === id)?.name ?? `${id.slice(0, 4)}…${id.slice(-4)}`;
  }

  function togglePublic(channel: AdminModChannel): Promise<void> {
    return run(async () => {
      if (!channel.public) {
        const ok = await askConfirm(
          `Kanal ${channel.name} öffentlich machen? Jeder Hub sieht dann die neueste Version, ohne Code.`,
        );
        if (!ok) return;
      }
      await updateChannel(key, channel.id, { public: !channel.public });
    });
  }

  function saveRename(save: () => Promise<void>): Promise<void> {
    return run(async () => {
      await save();
      rename = null;
    });
  }

  function addChannel(): Promise<void> {
    const draft = newChannel;
    if (!draft) return Promise.resolve();
    return run(async () => {
      await createChannel(key, draft.modId, draft.value.trim());
      newChannel = null;
    });
  }

  function setRole(channel: AdminModChannel, roleId: string): Promise<void> {
    return run(async () => {
      await updateChannel(key, channel.id, { discord_role_id: roleId.trim() });
      delete roleDrafts[channel.id];
    });
  }

  function makeCode(channel: AdminModChannel): Promise<void> {
    const label = (codeLabels[channel.id] ?? '').trim();
    return run(async () => {
      shownCode = { channelId: channel.id, label, value: await createChannelCode(key, channel.id, label) };
      codeLabels[channel.id] = '';
    });
  }

  function blockCode(channel: AdminModChannel, code: AdminModCode): Promise<void> {
    return run(async () => {
      const ok = await askConfirm(`Code für ${code.label} in ${channel.name} sperren? Wer ihn eingetragen hat, sieht den Kanal dann nicht mehr.`);
      if (ok) await deleteChannelCode(key, code.id);
    });
  }

  function setStatus(version: AdminModVersion, status: 'published' | 'withdrawn'): Promise<void> {
    return run(() => setModVersionStatus(key, version.id, status));
  }

  function promote(version: AdminModVersion, target: AdminModChannel): Promise<void> {
    return run(async () => {
      const who = target.public ? `Jeder Hub sieht ${version.version} dann ohne Code.` : `Wer ${target.name} sehen darf, bekommt ${version.version}.`;
      const discord = target.name === ANNOUNCED_CHANNEL ? ' Die Discord-Meldung für Stabil geht raus.' : '';
      const ok = await askConfirm(
        `${version.version} nach ${target.name} befördern? ${who} Es wird nichts neu hochgeladen, wer ${version.version} schon hat, ist aktuell.${discord}`,
      );
      if (ok) await copyModVersion(key, version.id, target.id);
    });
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

  function saveNotes(): Promise<void> {
    const edit = notes;
    if (!edit) return Promise.resolve();
    return run(async () => {
      await setModVersionNotes(key, edit.version.id, edit.value);
      notes = null;
    });
  }

  function closeMenu(event: Event): void {
    (event.currentTarget as HTMLElement).closest('details')?.removeAttribute('open');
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
      sind noch offen{/if}. Neue Versionen kommen mit AUBPlusHub.exe --publish.
  </p>

  {#each mods as mod (mod.modId)}
    <div class="modhead">
      {#if rename?.target === `mod:${mod.modId}`}
        <form class="inline" onsubmit={(event) => { event.preventDefault(); void saveRename(() => saveMod(key, { mod_id: mod.modId, name: rename?.value.trim() ?? '' })); }}>
          <input aria-label="Anzeigename" bind:value={rename.value} placeholder={mod.modId} />
          <button type="submit" class="primary" disabled={busy}>Speichern</button>
          <button type="button" class="ghost" onclick={() => (rename = null)}>Abbrechen</button>
        </form>
      {:else}
        <h2>{mod.name}</h2>
        {#if mod.name !== mod.modId}<code>{mod.modId}</code>{/if}
        <button class="ghost small" disabled={busy} onclick={() => (rename = { target: `mod:${mod.modId}`, value: data?.mod_names[mod.modId] ?? '' })}>Umbenennen</button>
      {/if}
      <span class="actions">
        {#if newChannel?.modId === mod.modId}
          <form class="inline" onsubmit={(event) => { event.preventDefault(); void addChannel(); }}>
            <input aria-label="Name des neuen Kanals" bind:value={newChannel.value} placeholder="z. B. Beta" />
            <button type="submit" class="primary" disabled={busy || !newChannel.value.trim()}>Anlegen</button>
            <button type="button" class="ghost" onclick={() => (newChannel = null)}>Abbrechen</button>
          </form>
        {:else}
          <button class="ghost" disabled={busy} onclick={() => (newChannel = { modId: mod.modId, value: '' })}>Kanal anlegen</button>
        {/if}
      </span>
    </div>

    {#each mod.drafts as { channel, version } (version.id)}
      <div class="draft">
        <span>Entwurf <b>{version.version}</b> für {channel.name}, angelegt {formatLogTime(version.created_at)}, {version.file_count} Dateien</span>
        <span class="actions">
          <button class="ghost" disabled={busy} onclick={() => (notes = { version, channel: channel.name, value: version.notes })}>Hinweise</button>
          <button class="ghost danger" disabled={busy} onclick={() => remove(channel, version)}>Löschen</button>
          <button class="primary" disabled={busy} onclick={() => setStatus(version, 'published')}>Veröffentlichen</button>
        </span>
      </div>
    {/each}

    {#each mod.channels as channel (channel.id)}
      {@const listed = channel.versions.filter((v) => v.status !== 'draft')}
      <section class="sheet">
        <header>
          {#if rename?.target === `channel:${channel.id}`}
            <form class="inline" onsubmit={(event) => { event.preventDefault(); void saveRename(() => updateChannel(key, channel.id, { name: rename?.value.trim() ?? '' })); }}>
              <input aria-label="Kanalname" bind:value={rename.value} />
              <button type="submit" class="primary" disabled={busy || !rename.value.trim()}>Speichern</button>
              <button type="button" class="ghost" onclick={() => (rename = null)}>Abbrechen</button>
            </form>
          {:else}
            <h3>{channel.name}</h3>
          {/if}
          <span class="badge" class:public={channel.public}>{channel.public ? 'Öffentlich' : 'Privat'}</span>
          <span class="hint">{channel.public ? 'Jeder Hub sieht die neueste Version.' : 'Nur mit Code oder Tester-Rolle.'}</span>
          <span class="actions">
            <button class="ghost" disabled={busy} onclick={() => (rename = { target: `channel:${channel.id}`, value: channel.name })}>Umbenennen</button>
            <button class="ghost" disabled={busy} onclick={() => togglePublic(channel)}>
              {channel.public ? 'Privat machen' : 'Öffentlich machen'}
            </button>
          </span>
        </header>

        {#if !channel.public}
          <div class="access">
            <div>
              <h4>Discord-Rolle</h4>
              {#if roles.length}
                <select
                  aria-label="Discord-Rolle für {channel.name}"
                  value={channel.discord_role_id ?? ''}
                  disabled={busy}
                  onchange={(event) => setRole(channel, event.currentTarget.value)}
                >
                  <option value="">Keine Rolle</option>
                  {#if channel.discord_role_id && !roles.some((r) => r.id === channel.discord_role_id)}
                    <option value={channel.discord_role_id}>{roleName(channel.discord_role_id)}</option>
                  {/if}
                  {#each roles as role (role.id)}<option value={role.id}>{role.name}</option>{/each}
                </select>
              {:else}
                <div class="inline">
                  <input
                    aria-label="Discord-Rolle (ID) für {channel.name}"
                    inputmode="numeric"
                    value={roleDrafts[channel.id] ?? channel.discord_role_id ?? ''}
                    oninput={(event) => (roleDrafts[channel.id] = event.currentTarget.value)}
                  />
                  <button class="ghost" disabled={busy} onclick={() => setRole(channel, roleDrafts[channel.id] ?? channel.discord_role_id ?? '')}>Speichern</button>
                </div>
              {/if}
              <p class="hint">Wer die Rolle hat und im Hub mit Discord angemeldet ist, sieht den Kanal.</p>
            </div>
            <div>
              <h4>Zugangscodes</h4>
              {#if channel.codes.length}
                <table class="codes">
                  <thead><tr><th>Für</th><th>Angelegt</th><th>Zuletzt genutzt</th><th></th></tr></thead>
                  <tbody>
                    {#each channel.codes as code (code.id)}
                      <tr>
                        <td>{code.label}</td>
                        <td>{formatLogTime(code.created_at)}</td>
                        <td>{code.last_used_at ? formatLogTime(code.last_used_at) : 'noch nie'}</td>
                        <td class="actions"><button class="ghost danger" disabled={busy} onclick={() => blockCode(channel, code)}>Sperren</button></td>
                      </tr>
                    {/each}
                  </tbody>
                </table>
              {:else}
                <p class="hint">Noch kein Code.</p>
              {/if}
              <form class="inline" onsubmit={(event) => { event.preventDefault(); void makeCode(channel); }}>
                <input aria-label="Name für den neuen Code in {channel.name}" placeholder="Name, z. B. Tester" bind:value={codeLabels[channel.id]} />
                <button type="submit" class="ghost" disabled={busy || !(codeLabels[channel.id] ?? '').trim()}>Code erzeugen</button>
              </form>
              {#if shownCode?.channelId === channel.id}
                <p class="code" role="status">
                  Code für {shownCode.label}: <code>{shownCode.value}</code> Wird nur jetzt angezeigt.
                  <button class="ghost" onclick={() => void navigator.clipboard?.writeText(shownCode?.value ?? '')}>Kopieren</button>
                  <button class="ghost" onclick={() => (shownCode = null)}>Ausblenden</button>
                </p>
              {/if}
            </div>
          </div>
        {/if}

        <table>
          <thead>
            <tr>
              <th>Version</th>
              <th>Stand</th>
              <th>AUBMP</th>
              <th class="number">Download</th>
              <th>Veröffentlicht</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            {#each listed as version (version.id)}
              {@const stable = stableTarget(channel, version)}
              {@const targets = copyTargets(channel, version)}
              <tr class:dim={version.status !== 'published'}>
                <td>
                  <code>{version.version}</code>
                  {#each alsoIn(channel, version) as other (other)}<span class="tag">auch in {other}</span>{/each}
                </td>
                <td>{MOD_VERSION_STATUS_LABELS[version.status]}</td>
                <td>{version.base_label}</td>
                <td class="number">{formatBytes(version.download_bytes)}</td>
                <td>{version.published_at ? formatLogTime(version.published_at) : '–'}</td>
                <td class="actions">
                  <button class="ghost" disabled={busy} onclick={() => (notes = { version, channel: channel.name, value: version.notes })}>Hinweise</button>
                  {#if stable}
                    <button class="ghost" disabled={busy} onclick={() => promote(version, stable)}>Nach {stable.name}</button>
                  {/if}
                  {#if version.status === 'published'}
                    <button class="ghost" disabled={busy} onclick={() => setStatus(version, 'withdrawn')}>Zurückziehen</button>
                  {:else}
                    <button class="ghost" disabled={busy} onclick={() => setStatus(version, 'published')}>Veröffentlichen</button>
                  {/if}
                  <details class="more">
                    <summary class="ghost" aria-label="Weitere Aktionen zu {version.version}">⋯</summary>
                    <div class="menu">
                      {#each targets as target (target.id)}
                        <button disabled={busy} onclick={(event) => { closeMenu(event); void promote(version, target); }}>Nach {target.name} befördern</button>
                      {/each}
                      {#if targets.length}<hr />{/if}
                      <button class="danger" disabled={busy} onclick={(event) => { closeMenu(event); void remove(channel, version); }}>Löschen</button>
                    </div>
                  </details>
                </td>
              </tr>
              {#if version.discord_error}
                <tr>
                  <td colspan="6" class="discord">
                    Discord-Meldung fehlgeschlagen: {version.discord_error}
                    <button class="ghost" disabled={busy} onclick={() => resend(version)}>Erneut senden</button>
                  </td>
                </tr>
              {/if}
            {/each}
            {#if !listed.length}
              <tr><td colspan="6" class="hint">Keine Version in diesem Kanal.</td></tr>
            {/if}
          </tbody>
        </table>
      </section>
    {/each}
  {/each}
  {#if !data.channels.length}
    <p class="hint">Noch kein Kanal. Den ersten legt AUBPlusHub.exe --publish mit der ersten Version an.</p>
  {/if}
{:else if !error}
  <p class="hint">Downloads werden geladen.</p>
{/if}

<svelte:window onkeydown={(event) => notes && event.key === 'Escape' && (notes = null)} />

{#if notes}
  <div class="backdrop">
    <div
      class="dialog"
      role="dialog"
      aria-modal="true"
      aria-labelledby="notes-title"
      tabindex="-1"
    >
      <h3 id="notes-title">Hinweise zu {notes.version.version} ({notes.channel})</h3>
      <div class="cols">
        <!-- svelte-ignore a11y_autofocus -->
        <textarea aria-label="Versionshinweise" bind:value={notes.value} autofocus></textarea>
        <div class="preview" aria-label="Vorschau">
          {#each parseNotes(notes.value) as block, index (index)}
            {#if block.kind === 'heading'}<h4>{block.text}</h4>
            {:else if block.kind === 'item'}<p class="item">{block.text}</p>
            {:else}<p>{block.text}</p>{/if}
          {/each}
        </div>
      </div>
      <footer>
        <span class="hint">Gilt für diese Version in allen Kanälen. Hubs zeigen die neuen Hinweise beim nächsten Laden. Eine schon gesendete Discord-Meldung bleibt, wie sie ist.</span>
        <span class="actions">
          <button class="ghost" onclick={() => (notes = null)}>Abbrechen</button>
          <button class="primary" disabled={busy} onclick={saveNotes}>Speichern</button>
        </span>
      </footer>
    </div>
  </div>
{/if}

<style>
  .modhead {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
  }
  .modhead h2 {
    margin: 0;
    font-size: 16px;
  }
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
  h3 {
    margin: 0;
    font-size: 14px;
  }
  h4 {
    margin: 0 0 6px;
    font-size: 12px;
    font-weight: 600;
    color: var(--text-dim);
  }
  .badge,
  .tag {
    padding: 2px 8px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    font-size: 12px;
    color: var(--text-dim);
  }
  .tag {
    margin-left: 6px;
  }
  .badge.public {
    color: var(--text);
  }
  .draft {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
    border: 1px solid var(--warn-text);
    border-radius: var(--radius);
    font-size: 13px;
  }
  .access {
    display: grid;
    grid-template-columns: minmax(200px, 1fr) 2fr;
    gap: 20px;
    margin-bottom: 12px;
    padding-bottom: 12px;
    border-bottom: 1px solid var(--border);
    font-size: 13px;
  }
  .inline {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-top: 6px;
  }
  .modhead .inline,
  header .inline {
    margin-top: 0;
  }
  .actions {
    display: flex;
    gap: 6px;
    margin-left: auto;
  }
  td.actions {
    justify-content: flex-end;
  }
  .small {
    padding: 2px 8px;
    font-size: 12px;
  }
  .danger {
    color: var(--danger-text);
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
  .codes th,
  .codes td {
    padding: 5px 8px;
  }
  .number {
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  tr.dim td {
    color: var(--text-dim);
  }
  .more {
    position: relative;
  }
  .more summary {
    list-style: none;
    cursor: pointer;
    padding: 4px 10px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
  }
  .more summary::-webkit-details-marker {
    display: none;
  }
  .menu {
    position: absolute;
    right: 0;
    z-index: 5;
    display: flex;
    flex-direction: column;
    min-width: 200px;
    padding: 4px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
  }
  .menu button {
    border: 0;
    background: none;
    text-align: left;
  }
  .menu hr {
    width: 100%;
    margin: 4px 0;
    border: 0;
    border-top: 1px solid var(--border);
  }
  .code {
    margin: 8px 0 0;
    padding: 8px 10px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    font-size: 13px;
  }
  .code code {
    font-size: 15px;
    user-select: all;
  }
  .backdrop {
    position: fixed;
    inset: 0;
    z-index: 50;
    display: grid;
    place-items: center;
    background: rgb(0 0 0 / 50%);
  }
  .dialog {
    width: min(860px, calc(100vw - 32px));
    padding: 16px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
  }
  .cols {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
    margin: 12px 0;
  }
  textarea {
    min-height: 260px;
    font-family: var(--mono, monospace);
    font-size: 13px;
    resize: vertical;
  }
  .preview {
    max-height: 320px;
    overflow-y: auto;
    padding: 8px 12px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    font-size: 13px;
  }
  .preview h4 {
    margin: 10px 0 4px;
    color: var(--text);
  }
  .preview p {
    margin: 2px 0;
  }
  .preview .item::before {
    content: '• ';
  }
  footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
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
