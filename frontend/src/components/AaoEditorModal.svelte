<script lang="ts">
  import FaIcon from './FaIcon.svelte';
  import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Copy,
    Download,
    FolderOpen,
    Plus,
    Save,
    Send,
    Siren,
    Trash2,
    Undo2,
    Upload,
    X,
  } from '../lib/fontawesome-icons';
  import { focusTrap } from '../lib/focus';
  import { em4ByteLength, KEYWORD_NAME_MAX_BYTES, keywordNameProblem, parseAao, saveAao, type Aao, type AaoKeyword, type AaoUnit } from '../lib/aao';
  import { DEFAULT_AAO } from '../lib/aao-default';
  import { fetchSharedAao, shareAao } from '../lib/aao-library';
  import { typeToken, type EventCategory } from '../lib/classify';
  import { app, askConfirm, canWrite, showNotice } from '../lib/state.svelte';

  const CATEGORIES: [EventCategory, string][] = [
    ['fire', 'Brand'],
    ['hazard', 'Gefahrgut'],
    ['water', 'Wasser'],
    ['thl', 'Technische Hilfe'],
    ['medical', 'Rettungsdienst'],
    ['info', 'Info'],
    ['other', 'Sonstiges'],
  ];
  const QUICK_TYPES = ['ELW', 'HLF', 'TLF', 'DLK', 'RW', 'RTW', 'NEF'];
  const SHARE_CODE_KEY = 'aublst.aao.share-code';

  let selectedId = $state(app.aao.keywords[0]?.id ?? '');
  let name = $state(app.aao.keywords[0]?.name ?? '');
  let query = $state('');
  let otherType = $state('');
  let loadCodeInput = $state('');
  let shareCode = $state(readShareCode());
  let error = $state('');
  let busy = $state(false);
  let fileInput = $state<HTMLInputElement>();

  const selected = $derived(app.aao.keywords.find((k) => k.id === selectedId));
  const nameLeft = $derived(KEYWORD_NAME_MAX_BYTES - em4ByteLength(name.trim()));
  const nameProblem = $derived(keywordNameProblem(name, app.aao.keywords.filter((k) => k.id !== selectedId).map((k) => k.name)));
  const nameInvalid = $derived(nameProblem !== null);
  const groups = $derived.by(() => {
    const q = query.trim().toLocaleLowerCase('de');
    const hits = app.aao.keywords.filter((k) => k.name.toLocaleLowerCase('de').includes(q));
    return CATEGORIES.map(([id, label]) => ({ id, label, keywords: hits.filter((k) => k.category === id) })).filter(
      (group) => group.keywords.length,
    );
  });
  const otherTypes = $derived(
    [...new Set([...app.vehicles.map(typeToken), ...DEFAULT_AAO.keywords.flatMap((k) => k.units.flatMap((u) => [u.type].flat()))])]
      .filter((t) => t && !QUICK_TYPES.includes(t))
      .sort(),
  );

  function readShareCode(): string {
    try {
      return localStorage.getItem(SHARE_CODE_KEY) ?? '';
    } catch {
      return '';
    }
  }

  function close(): void {
    app.aaoEditorOpen = false;
  }

  function pick(id: string): void {
    selectedId = id;
    name = app.aao.keywords.find((k) => k.id === id)?.name ?? '';
  }

  function commit(keywords: AaoKeyword[]): void {
    app.aao = { version: 1, keywords };
    saveAao(app.aao);
  }

  function updateSelected(patch: Partial<AaoKeyword>): void {
    commit(app.aao.keywords.map((k) => (k.id === selectedId ? { ...k, ...patch } : k)));
  }

  function updateUnit(index: number, change: (unit: AaoUnit) => AaoUnit): void {
    if (selected) updateSelected({ units: selected.units.map((u, i) => (i === index ? change(u) : u)) });
  }

  function newId(): string {
    let id: string;
    do id = `k${Math.random().toString(36).slice(2, 8)}`;
    while (app.aao.keywords.some((k) => k.id === id));
    return id;
  }

  function setName(value: string): void {
    name = value;
    if (!nameInvalid) updateSelected({ name: value.trim() });
  }

  // Counts up until the name is free, so pills can never resolve to the wrong keyword.
  function freeName(make: (n: number) => string): string {
    const names = app.aao.keywords.map((k) => k.name);
    let n = 1;
    while (keywordNameProblem(make(n), names)) n++;
    return make(n);
  }

  function create(): void {
    const name = freeName((n) => (n === 1 ? 'Neues Stichwort' : `Neues Stichwort ${n}`));
    const keyword: AaoKeyword = { id: newId(), name, category: 'other', escalation: null, signal: true, units: [] };
    commit([...app.aao.keywords, keyword]);
    query = '';
    pick(keyword.id);
  }

  function duplicate(): void {
    if (!selected) return;
    const source = selected;
    // The copy must stay a valid name, otherwise the whole AAO would fail to load next time.
    const fit = (suffix: string) => {
      let base = source.name;
      while (base && em4ByteLength(`${base.trim()}${suffix}`) > KEYWORD_NAME_MAX_BYTES) base = base.slice(0, -1);
      return `${base.trim()}${suffix}`.trim();
    };
    const name = freeName((n) => fit(n === 1 ? ' (Kopie)' : ` (Kopie ${n})`));
    const copy: AaoKeyword = { ...$state.snapshot(source), id: newId(), name };
    const index = app.aao.keywords.indexOf(source);
    commit([...app.aao.keywords.slice(0, index + 1), copy, ...app.aao.keywords.slice(index + 1)]);
    pick(copy.id);
  }

  async function remove(): Promise<void> {
    const keyword = selected;
    if (!keyword || !(await askConfirm(`Stichwort „${keyword.name}“ löschen?`))) return;
    const index = app.aao.keywords.findIndex((k) => k.id === keyword.id);
    const rest = app.aao.keywords
      .filter((k) => k.id !== keyword.id)
      .map((k) => (k.escalation === keyword.id ? { ...k, escalation: null } : k));
    commit(rest);
    pick(rest[Math.min(index, rest.length - 1)]?.id ?? '');
  }

  function sort(): void {
    commit([...app.aao.keywords].sort((a, b) => a.name.localeCompare(b.name, 'de', { numeric: true })));
  }

  function replaceAll(aao: Aao): void {
    commit(aao.keywords);
    pick(aao.keywords[0]?.id ?? '');
  }

  const splitList = (value: string) => value.split(',').map((s) => s.trim()).filter(Boolean);
  const typeText = (unit: AaoUnit) => [unit.type].flat().join(', ');
  const typesOf = (unit: AaoUnit) => [unit.type].flat().map((t) => t.toUpperCase());

  function addUnit(type: string): void {
    if (selected && type) updateSelected({ units: [...selected.units, { type, count: 1 }] });
  }

  function setType(index: number, input: HTMLInputElement, unit: AaoUnit): void {
    const types = splitList(input.value).map((t) => t.toUpperCase());
    if (!types.length) input.value = typeText(unit);
    else updateUnit(index, (u) => ({ ...u, type: types.length === 1 ? types[0] : types }));
  }

  function setCount(index: number, input: HTMLInputElement, unit: AaoUnit): void {
    const count = Number(input.value);
    if (Number.isInteger(count) && count >= 1 && count <= 20) updateUnit(index, (u) => ({ ...u, count }));
    else input.value = String(unit.count);
  }

  function setMode(index: number, value: string): void {
    updateUnit(index, (u) => ({ ...u, mode: value.trim() || undefined }));
  }

  function setPrefer(index: number, key: 'stations' | 'vehicles', value: string): void {
    updateUnit(index, (u) => {
      const prefer = { stations: u.prefer?.stations ?? [], vehicles: u.prefer?.vehicles ?? [], [key]: splitList(value) };
      return { ...u, prefer: prefer.stations.length || prefer.vehicles.length ? prefer : undefined };
    });
  }

  function moveUnit(index: number, step: number): void {
    if (!selected) return;
    const units = [...selected.units];
    [units[index], units[index + step]] = [units[index + step], units[index]];
    updateSelected({ units });
  }

  function removeUnit(index: number): void {
    if (selected) updateSelected({ units: selected.units.filter((_, i) => i !== index) });
  }

  const vehiclesOf = (unit: AaoUnit) => app.vehicles.filter((v) => typesOf(unit).includes(typeToken(v)));
  const modesOf = (unit: AaoUnit) => [
    ...new Set(vehiclesOf(unit).flatMap((v) => (v.modes ?? '').split(',').map((m) => m.trim()).filter(Boolean))),
  ];

  function exportFile(): void {
    const url = URL.createObjectURL(new Blob([JSON.stringify(app.aao, null, 2)], { type: 'application/json' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = 'aao.json';
    link.click();
    URL.revokeObjectURL(url);
  }

  async function importFile(input: HTMLInputElement): Promise<void> {
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    error = '';
    let parsed: Aao | null;
    try {
      parsed = parseAao(JSON.parse(await file.text()));
    } catch {
      parsed = null;
    }
    if (!parsed) {
      error = 'Die Datei ist keine gültige AAO.';
      return;
    }
    if (!(await askConfirm(`Die AAO aus „${file.name}“ mit ${parsed.keywords.length} Stichworten ersetzt die eigene. Fortfahren?`))) return;
    replaceAll(parsed);
    showNotice(`AAO aus „${file.name}“ übernommen`);
  }

  async function share(): Promise<void> {
    if (busy) return;
    busy = true;
    error = '';
    try {
      // Sharing again updates the same code, like layouts on the server.
      shareCode = await shareAao($state.snapshot(app.aao) as Aao, 'AAO', shareCode || undefined);
      try {
        localStorage.setItem(SHARE_CODE_KEY, shareCode);
      } catch {
        // without storage the next share simply gets a new code
      }
      showNotice(`AAO geteilt, Code ${shareCode}`);
    } catch (e) {
      error = (e as Error).message;
    } finally {
      busy = false;
    }
  }

  async function loadByCode(): Promise<void> {
    const code = loadCodeInput.trim().toUpperCase();
    if (busy || code.length !== 6) return;
    busy = true;
    error = '';
    try {
      const shared = await fetchSharedAao(code);
      const foreign =
        shared.modId && app.modId && shared.modId !== app.modId
          ? ` Achtung: Der Code stammt aus der Mod ${shared.modId}, diese Sitzung läuft mit ${app.modId}.`
          : '';
      const message = `„${shared.name}“ mit ${shared.aao.keywords.length} Stichworten ersetzt die eigene AAO.${foreign} Fortfahren?`;
      if (!(await askConfirm(message))) return;
      replaceAll(shared.aao);
      loadCodeInput = '';
      showNotice(`„${shared.name}“ geladen`);
    } catch (e) {
      error = (e as Error).message;
    } finally {
      busy = false;
    }
  }

  async function copyCode(): Promise<void> {
    try {
      await navigator.clipboard.writeText(shareCode);
      showNotice('Code kopiert');
    } catch {
      showNotice('Code konnte nicht kopiert werden, bitte aus dem Feld übernehmen', 'error');
    }
  }

  async function reset(): Promise<void> {
    if (await askConfirm('Die eigene AAO durch die Standard-AAO ersetzen? Eigene Stichworte gehen verloren.')) {
      replaceAll(structuredClone(DEFAULT_AAO));
    }
  }

  async function clearAll(): Promise<void> {
    if (await askConfirm('Alle Stichworte löschen? Das lässt sich nicht rückgängig machen.')) replaceAll({ version: 1, keywords: [] });
  }

  function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape') close();
  }
</script>

<div class="backdrop" role="presentation" onclick={(event) => event.target === event.currentTarget && close()} onkeydown={onKeydown} use:focusTrap={{ initial: '[data-autofocus]' }} tabindex="-1">
  <div class="modal" role="dialog" aria-modal="true" aria-labelledby="aao-title">
    <header>
      <FaIcon icon={Siren} size={17} />
      <h3 id="aao-title">Alarm- und Ausrückeordnung</h3>
      <button class="ghost icon-button" data-autofocus aria-label="Schließen" onclick={close}><FaIcon icon={X} size={18} /></button>
    </header>

    <div class="body">
      <aside class="side">
        <div class="side-head">
          <input type="text" aria-label="Stichwort suchen" placeholder="Stichwort suchen" bind:value={query} />
          <button class="icon-button" aria-label="Neu" data-tooltip="Neues Stichwort" onclick={create}><FaIcon icon={Plus} size={14} /></button>
          <button class="icon-button" aria-label="Kopieren" data-tooltip="Stichwort kopieren" disabled={!selected} onclick={duplicate}><FaIcon icon={Copy} size={14} /></button>
          <button class="icon-button" aria-label="Sortieren" data-tooltip="Alphabetisch sortieren" onclick={sort}><FaIcon icon={ArrowUpDown} size={14} /></button>
        </div>

        <div class="keyword-list">
          {#each groups as group (group.id)}
            <h4 id="aao-group-{group.id}">{group.label}</h4>
            <ul aria-labelledby="aao-group-{group.id}">
              {#each group.keywords as keyword (keyword.id)}
                <li>
                  <button class="keyword-row {keyword.category}" class:active={keyword.id === selectedId} aria-current={keyword.id === selectedId ? 'true' : undefined} onclick={() => pick(keyword.id)}>
                    <i class="dot" aria-hidden="true"></i>{keyword.name}
                  </button>
                </li>
              {/each}
            </ul>
          {:else}
            <p class="muted empty">{app.aao.keywords.length ? 'Kein Stichwort gefunden.' : 'Keine Stichworte.'}</p>
          {/each}
        </div>

        <div class="side-foot">
          <button onclick={exportFile}><FaIcon icon={Download} size={14} /> Exportieren</button>
          <button onclick={() => fileInput?.click()}><FaIcon icon={FolderOpen} size={14} /> Importieren</button>
          <input bind:this={fileInput} type="file" accept="application/json,.json" aria-label="AAO-Datei" hidden onchange={(event) => void importFile(event.currentTarget)} />
          <button disabled={busy || !canWrite()} data-tooltip={shareCode ? `Aktualisiert den Code ${shareCode}` : 'Lädt die AAO hoch und zeigt einen Code'} onclick={() => void share()}><FaIcon icon={Send} size={14} /> Teilen</button>
          <button onclick={() => void reset()}><FaIcon icon={Undo2} size={14} /> Zurücksetzen</button>
          <button class="delete" onclick={() => void clearAll()}><FaIcon icon={Trash2} size={14} /> Alle löschen</button>
          {#if shareCode}
            <div class="code-row">
              <input type="text" readonly aria-label="Teilen-Code" value={shareCode} onfocus={(event) => event.currentTarget.select()} />
              <button class="icon-button" aria-label="Code kopieren" data-tooltip="Code kopieren" onclick={() => void copyCode()}><FaIcon icon={Copy} size={14} /></button>
            </div>
          {/if}
          <form class="code-row" onsubmit={(event) => { event.preventDefault(); void loadByCode(); }}>
            <input type="text" maxlength="6" placeholder="ABC123" aria-label="AAO per Code laden" autocapitalize="characters" spellcheck="false" bind:value={loadCodeInput} disabled={busy} />
            <button type="submit" disabled={busy || loadCodeInput.trim().length !== 6}><FaIcon icon={Upload} size={14} /> Laden</button>
          </form>
          {#if error}<span class="error" role="alert">{error}</span>{/if}
        </div>
      </aside>

      <section class="main" aria-label="Stichwort bearbeiten">
        {#if selected}
          <div class="fields">
            <div class="name-field">
              <label for="aao-keyword-name">Name (im Spiel sichtbar)</label>
              <span class="name-input">
                <input id="aao-keyword-name" type="text" value={name} aria-invalid={nameInvalid} class:invalid={nameInvalid} oninput={(event) => setName(event.currentTarget.value)} />
                <small class="remaining" class:over={nameInvalid} data-tooltip="Verbleibende Zeichen im Spiel, Umlaute zählen doppelt">{nameLeft}</small>
              </span>
              {#if nameProblem}<small class="name-problem" role="status">{nameProblem}</small>{/if}
            </div>
            <label>
              <span>Kategorie</span>
              <select value={selected.category} onchange={(event) => updateSelected({ category: event.currentTarget.value as EventCategory })}>
                {#each CATEGORIES as [id, label] (id)}<option value={id}>{label}</option>{/each}
              </select>
            </label>
            <label>
              <span>Steigerung</span>
              <select value={selected.escalation ?? ''} onchange={(event) => updateSelected({ escalation: event.currentTarget.value || null })}>
                <option value="">keine</option>
                {#each app.aao.keywords.filter((k) => k.id !== selected.id) as other (other.id)}<option value={other.id}>{other.name}</option>{/each}
              </select>
            </label>
            <label class="check">
              <input type="checkbox" checked={selected.signal} onchange={(event) => updateSelected({ signal: event.currentTarget.checked })} />
              Sondersignal
            </label>
            <button class="ghost delete" aria-label="Stichwort löschen" data-tooltip="Stichwort löschen" onclick={() => void remove()}><FaIcon icon={Trash2} size={15} /></button>
          </div>

          <h4 class="units-title">Fahrzeuge</h4>
          <div class="quick">
            <span class="muted">Hinzufügen:</span>
            {#each QUICK_TYPES as type (type)}<button onclick={() => addUnit(type)}>{type}</button>{/each}
            <span class="other-type">
              <select aria-label="Sonstiger Typ" bind:value={otherType}>
                <option value="">Sonstige</option>
                {#each otherTypes as type (type)}<option value={type}>{type}</option>{/each}
              </select>
              <button class="icon-button" aria-label="Sonstigen Typ hinzufügen" data-tooltip="Sonstigen Typ hinzufügen" disabled={!otherType} onclick={() => addUnit(otherType)}><FaIcon icon={Plus} size={14} /></button>
            </span>
          </div>

          {#if selected.units.length}
            <table>
              <thead>
                <tr><th>Typ</th><th>Anzahl</th><th>Modus</th><th>Bevorzugte Wachen</th><th>Bevorzugte Fahrzeuge</th><th><span class="sr-only">Aktionen</span></th></tr>
              </thead>
              <tbody>
                {#each selected.units as unit, index (index)}
                  <tr>
                    <td><input type="text" aria-label="Typ" list="aao-types" value={typeText(unit)} onchange={(event) => setType(index, event.currentTarget, unit)} /></td>
                    <td><input class="count" type="number" min="1" max="20" aria-label="Anzahl" value={unit.count} onchange={(event) => setCount(index, event.currentTarget, unit)} /></td>
                    <td>
                      <input type="text" aria-label="Modus" placeholder="beliebig" list="aao-modes-{index}" value={unit.mode ?? ''} onchange={(event) => setMode(index, event.currentTarget.value)} />
                      <datalist id="aao-modes-{index}">{#each modesOf(unit) as mode (mode)}<option value={mode}></option>{/each}</datalist>
                    </td>
                    <td><input type="text" aria-label="Bevorzugte Wachen" placeholder="1, 2" value={unit.prefer?.stations.join(', ') ?? ''} onchange={(event) => setPrefer(index, 'stations', event.currentTarget.value)} /></td>
                    <td>
                      <input type="text" aria-label="Bevorzugte Fahrzeuge" placeholder="1_HLF_1" list="aao-vehicles-{index}" value={unit.prefer?.vehicles.join(', ') ?? ''} onchange={(event) => setPrefer(index, 'vehicles', event.currentTarget.value)} />
                      <datalist id="aao-vehicles-{index}">{#each vehiclesOf(unit) as vehicle (vehicle.id)}<option value={vehicle.game_vehicle_id}></option>{/each}</datalist>
                    </td>
                    <td class="row-actions">
                      <button class="ghost icon-button" aria-label="Nach oben" data-tooltip="Nach oben" disabled={index === 0} onclick={() => moveUnit(index, -1)}><FaIcon icon={ArrowUp} size={13} /></button>
                      <button class="ghost icon-button" aria-label="Nach unten" data-tooltip="Nach unten" disabled={index === selected.units.length - 1} onclick={() => moveUnit(index, 1)}><FaIcon icon={ArrowDown} size={13} /></button>
                      <button class="ghost icon-button delete" aria-label="Fahrzeug entfernen" data-tooltip="Fahrzeug entfernen" onclick={() => removeUnit(index)}><FaIcon icon={X} size={14} /></button>
                    </td>
                  </tr>
                {/each}
              </tbody>
            </table>
            <datalist id="aao-types">{#each [...QUICK_TYPES, ...otherTypes] as type (type)}<option value={type}></option>{/each}</datalist>
          {:else}
            <p class="muted">Keine Fahrzeuge, nur Stichwort.</p>
          {/if}
          <p class="muted note">
            Priorisierung: zuerst die genannten Fahrzeuge, dann die genannten Wachen, sonst das nächste freie Fahrzeug nach
            Straßenentfernung. Mehrere Typen in einer Zeile (etwa HLF, TLF) zählen als Alternative.
          </p>
        {:else}
          <p class="muted">Kein Stichwort ausgewählt.</p>
        {/if}
      </section>
    </div>

    <footer>
      <span class="spacer"></span>
      <button onclick={close}><FaIcon icon={Save} size={14} /> Schließen</button>
    </footer>
  </div>
</div>

<style>
  .backdrop { position: fixed; inset: 0; z-index: 80; display: flex; align-items: center; justify-content: center; background: rgba(4, 6, 10, 0.66); }
  .modal { width: min(1080px, 96vw); height: min(720px, 90vh); display: flex; flex-direction: column; overflow: hidden; background: var(--panel); border: 1px solid var(--border-strong); border-radius: var(--radius); box-shadow: var(--shadow); }
  header, footer { display: flex; align-items: center; gap: 9px; padding: 11px 14px; background: var(--panel-header); }
  header { border-bottom: 1px solid var(--border); }
  footer { border-top: 1px solid var(--border); }
  header :global(svg) { color: var(--text-dim); }
  h3 { margin: 0; flex: 1; font-size: 15px; }
  .body { flex: 1; min-height: 0; display: grid; grid-template-columns: 280px 1fr; }
  .side { min-height: 0; display: flex; flex-direction: column; border-right: 1px solid var(--border); }
  .side-head { display: flex; gap: 6px; padding: 8px; border-bottom: 1px solid var(--border); }
  .side-head input { flex: 1; min-width: 0; }
  .keyword-list { flex: 1; min-height: 0; overflow: auto; padding-bottom: 6px; }
  .keyword-list h4 { margin: 0; padding: 8px 10px 2px; color: var(--text-dim); font-size: 11px; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; }
  .keyword-list ul { margin: 0; padding: 0; list-style: none; }
  .keyword-row { width: 100%; gap: 8px; padding: 5px 10px; border: 0; border-radius: 0; background: transparent; text-align: left; }
  .keyword-row.active { background: var(--bg-raised); box-shadow: inset 3px 0 0 var(--accent); }
  .dot { width: 8px; height: 8px; flex: 0 0 auto; border-radius: 50%; background: var(--cat, var(--text-dim)); }
  .fire { --cat: var(--danger); }
  .hazard { --cat: var(--warn); }
  .thl { --cat: var(--accent); }
  .water { --cat: var(--water); }
  .medical { --cat: var(--good); }
  .info { --cat: var(--text-dim); }
  .other { --cat: var(--cat-other); }
  .empty { padding: 10px; }
  .side-foot { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; padding: 8px; border-top: 1px solid var(--border); }
  .side-foot > button { justify-content: center; }
  .code-row { grid-column: 1 / -1; display: flex; gap: 6px; }
  .code-row input { flex: 1; min-width: 0; font-family: ui-monospace, monospace; letter-spacing: 0.12em; text-transform: uppercase; }
  .error { grid-column: 1 / -1; color: var(--danger-text); font-size: 12px; }
  .main { min-height: 0; overflow: auto; padding: 14px 16px; }
  .fields { display: grid; grid-template-columns: 2fr 1fr 1fr auto auto; gap: 10px 14px; align-items: end; }
  label { display: flex; flex-direction: column; gap: 4px; color: var(--text-dim); font-size: 12px; }
  label select { width: 100%; }
  .name-field { display: flex; flex-direction: column; gap: 4px; }
  .name-input { display: flex; align-items: center; gap: 6px; }
  .name-input input { flex: 1; min-width: 0; }
  input.invalid { border-color: var(--danger); }
  .remaining { min-width: 20px; color: var(--text-dim); font-size: 10px; font-variant-numeric: tabular-nums; }
  .name-problem { color: var(--danger-text); font-size: 11px; }
  .remaining.over { color: var(--danger-text); font-weight: 700; }
  .check { flex-direction: row; align-items: center; gap: 6px; padding-bottom: 7px; color: var(--text); font-size: 13px; }
  .units-title { margin: 18px 0 8px; font-size: 13px; }
  .quick { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; margin-bottom: 10px; }
  .quick .other-type { display: inline-flex; gap: 4px; }
  table { width: 100%; border-collapse: collapse; }
  th { padding: 6px; border-bottom: 1px solid var(--border); color: var(--text-dim); font-size: 11px; font-weight: 500; text-align: left; }
  td { padding: 5px 6px; border-bottom: 1px solid var(--border); }
  td input { width: 100%; min-width: 0; }
  input.count { width: 58px; font: inherit; color: var(--text); background: var(--bg-raised); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 5px 6px; }
  .row-actions { white-space: nowrap; text-align: right; }
  .note { margin-top: 10px; font-size: 12px; }
  .muted { color: var(--text-dim); }
  .spacer { flex: 1; }
  .delete { color: var(--danger-text); }
  .icon-button { width: 28px; height: 28px; padding: 0; justify-content: center; }
  @media (max-width: 760px) {
    .body { grid-template-columns: 1fr; overflow: auto; }
    .side { border-right: 0; border-bottom: 1px solid var(--border); }
    .keyword-list { max-height: 240px; }
    .fields { grid-template-columns: 1fr 1fr; }
    .name-field { grid-column: 1 / -1; }
  }
</style>
