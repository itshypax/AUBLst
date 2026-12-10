<script lang="ts">
  import { onMount } from 'svelte';
  import AdminDownloads from './AdminDownloads.svelte';
  import AdminLog from './AdminLog.svelte';
  import AdminMods from './AdminMods.svelte';
  import AdminSessions from './AdminSessions.svelte';
  import AdminStatistics from './AdminStatistics.svelte';
  import ConfirmDialog from '../ConfirmDialog.svelte';
  import {
    adminLogout,
    discordLoginUrl,
    fetchAdminWhoami,
    loadOperatorKey,
    operatorPost,
    OperatorKeyError,
    onSessionExpired,
    saveOperatorKey,
  } from '../../lib/admin';
  import { app } from '../../lib/state.svelte';

  const tabs = [
    { id: 'mods', label: 'Mods' },
    { id: 'downloads', label: 'Downloads' },
    { id: 'sessions', label: 'Sitzungen' },
    { id: 'statistics', label: 'Statistik' },
    { id: 'log', label: 'Adapter-Log' },
  ] as const;

  type TabId = (typeof tabs)[number]['id'];

  function tabFromHash(): TabId {
    // Der Reiter hieß früher Messwerte, alte Lesezeichen landen trotzdem richtig.
    const id = location.hash === '#metrics' ? 'statistics' : location.hash.replace('#', '');
    return tabs.some((tab) => tab.id === id) ? (id as TabId) : 'mods';
  }

  const LOGIN_ERRORS: Record<string, string> = {
    denied: 'Dein Discord-Konto hat keine Betreiberrechte.',
    failed: 'Die Anmeldung mit Discord hat nicht geklappt. Bitte noch einmal versuchen.',
  };

  let key = $state(loadOperatorKey());
  let user = $state<{ name: string } | null>(null);
  let discord = $state(false);
  let ready = $state(false);
  let showKey = $state(false);
  let input = $state('');
  let error = $state('');
  let checking = $state(false);
  let tab = $state<TabId>(tabFromHash());
  // Mit Discord-Sitzung bleibt der Schlüssel leer, der Server erkennt das Cookie.
  const signedIn = $derived(user !== null || key !== '');

  async function init(): Promise<void> {
    const login = new URLSearchParams(location.search).get('login');
    if (login !== null) {
      error = LOGIN_ERRORS[login] ?? '';
      history.replaceState(null, '', location.pathname + location.hash);
    }
    const who = await fetchAdminWhoami();
    user = who.user;
    discord = who.discord;
    ready = true;
    if (!user && key) await check(key);
  }

  async function logout(): Promise<void> {
    await adminLogout().catch(() => undefined);
    user = null;
  }

  // Ein Abruf prüft den Schlüssel, bevor die Bereiche ihn benutzen; sonst
  // zählt ein Tippfehler in jedem Bereich als eigener Fehlversuch.
  async function check(candidate: string): Promise<void> {
    checking = true;
    error = '';
    try {
      await operatorPost('admin_mods', candidate);
      key = candidate;
      saveOperatorKey(candidate);
    } catch (cause) {
      error = (cause as Error).message;
      if (cause instanceof OperatorKeyError) forget();
    } finally {
      checking = false;
    }
  }

  function submit(event: SubmitEvent): void {
    event.preventDefault();
    const candidate = input.trim();
    input = '';
    if (candidate) void check(candidate);
  }

  function forget(): void {
    key = '';
    saveOperatorKey('');
  }

  function select(id: TabId): void {
    tab = id;
    history.replaceState(null, '', `#${id}`);
  }

  onMount(() => {
    onSessionExpired(() => {
      user = null;
      error = 'Deine Anmeldung ist abgelaufen oder die Betreiberrechte fehlen. Bitte neu anmelden.';
    });
    void init();
    const onHashChange = (): void => {
      tab = tabFromHash();
    };
    window.addEventListener('hashchange', onHashChange);
    return () => {
      window.removeEventListener('hashchange', onHashChange);
      onSessionExpired(null);
    };
  });
</script>

<header class="bar">
  <h1>Zentrale</h1>
  {#if signedIn}
    <nav>
      {#each tabs as entry (entry.id)}
        <button class="tab" class:active={tab === entry.id} onclick={() => select(entry.id)}>{entry.label}</button>
      {/each}
    </nav>
    <a class="back" href="../">Zur Leitstelle</a>
    {#if user}
      <span class="user">{user.name}</span>
      <button class="ghost" onclick={logout}>Abmelden</button>
    {:else}
      <button class="ghost" onclick={forget}>Schlüssel vergessen</button>
    {/if}
  {/if}
</header>

<main class="admin">
  {#if ready && !signedIn}
    <section class="login">
      <h2>Zentrale</h2>
      <p>Verwaltung von AUBLst und Auenburg+. Nur für Betreiber.</p>
      {#if discord}
        <a class="discord" href={discordLoginUrl()}>Mit Discord anmelden</a>
        {#if !showKey}
          <p class="fallback">
            Discord geht gerade nicht?
            <button class="link" onclick={() => (showKey = true)}>Mit Betreiberschlüssel anmelden</button>
          </p>
        {/if}
      {/if}
      {#if !discord || showKey}
        <form class="key-form" onsubmit={submit}>
          <label>
            <span>Betreiber-Schlüssel</span>
            <input type="password" bind:value={input} autocomplete="off" spellcheck="false" />
          </label>
          <button type="submit" class="primary" disabled={!input.trim() || checking}>Anmelden</button>
          <p>Der Schlüssel steht in der Backend-Konfiguration als OPERATOR_KEY. Er wird nur für diesen Tab gemerkt.</p>
        </form>
      {/if}
    </section>
  {/if}

  {#if error}<p class="error" role="alert">{error}</p>{/if}

  {#if signedIn}
    {#if tab === 'mods'}
      <AdminMods {key} />
    {:else if tab === 'downloads'}
      <AdminDownloads {key} />
    {:else if tab === 'sessions'}
      <AdminSessions {key} />
    {:else if tab === 'statistics'}
      <AdminStatistics {key} />
    {:else}
      <AdminLog {key} />
    {/if}
  {/if}
</main>

{#if app.confirmDialog}
  <ConfirmDialog />
{/if}

<style>
  /* Die Leitstelle sperrt das Scrollen, die Zentrale ist eine normale Seite. */
  :global(body) {
    overflow: auto;
  }
  :global(#app) {
    height: auto;
    min-height: 100vh;
  }
  .bar {
    position: sticky;
    top: 0;
    z-index: 2;
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 10px 20px;
    border-bottom: 1px solid var(--border);
    background: var(--panel);
  }
  h1 {
    margin: 0;
    font-size: 16px;
  }
  nav {
    display: flex;
    gap: 4px;
    margin-right: auto;
  }
  .tab {
    padding: 6px 12px;
    border: 1px solid transparent;
    border-radius: var(--radius);
    background: none;
    color: var(--text-dim);
    cursor: pointer;
  }
  .tab:hover {
    color: var(--text);
  }
  .tab.active {
    border-color: var(--border);
    background: var(--bg);
    color: var(--text);
  }
  .back {
    color: var(--text-dim);
    font-size: 13px;
  }
  /* #app ist eine Flex-Spalte; ohne feste Breite schrumpft der Bereich auf seinen Inhalt. */
  .admin {
    box-sizing: border-box;
    width: 100%;
    max-width: 1100px;
    margin: 0 auto;
    padding: 20px 20px 48px;
    display: flex;
    flex-direction: column;
    gap: 16px;
  }
  .login {
    display: flex;
    flex-direction: column;
    gap: 12px;
    width: 100%;
    max-width: 400px;
    margin: 40px auto 0;
    padding: 24px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
  }
  .login h2 {
    margin: 0;
    font-size: 17px;
  }
  .login > p {
    margin: 0;
    font-size: 13px;
    color: var(--text-dim);
  }
  .discord {
    padding: 9px 14px;
    border-radius: var(--radius);
    background: #5865f2;
    color: #fff;
    font-weight: 600;
    text-align: center;
    text-decoration: none;
  }
  .discord:hover,
  .discord:focus-visible {
    background: #4752c4;
  }
  .login > p.fallback {
    font-size: 12.5px;
  }
  .link {
    padding: 0;
    border: 0;
    background: none;
    color: var(--text);
    text-decoration: underline;
    cursor: pointer;
  }
  .user {
    font-size: 13px;
    color: var(--text-dim);
  }
  .key-form {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 10px;
    max-width: 480px;
  }
  .key-form label {
    display: flex;
    flex-direction: column;
    gap: 4px;
    flex: 1 1 220px;
    font-size: 12px;
    color: var(--text-dim);
  }
  .key-form p {
    flex-basis: 100%;
    margin: 0;
    font-size: 12px;
    color: var(--text-dim);
  }
  .error {
    margin: 0;
    color: var(--danger-text);
    font-size: 13px;
  }
</style>
