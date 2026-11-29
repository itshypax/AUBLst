<script lang="ts">
  import {
    em4ByteLength,
    KEYWORD_MAX_BYTES,
    KEYWORD_TEXT_MAX_BYTES,
    pillsSignal,
    pillsToText,
    type Aao,
    type AaoKeyword,
    type KeywordPill,
  } from '../lib/aao';
  import { ArrowUp, Save, Siren, X } from '../lib/fontawesome-icons';
  import type { EventItem } from '../lib/types';
  import FaIcon from './FaIcon.svelte';

  let {
    event,
    aao,
    pills = $bindable(),
    text = $bindable(),
    signal = $bindable(),
    dirty,
    disabled,
    hint,
    onApply,
    onSave,
  }: {
    event: EventItem;
    aao: Aao;
    pills: KeywordPill[];
    text: string;
    signal: boolean;
    dirty: boolean;
    disabled: boolean;
    hint: string;
    onApply: () => void;
    onSave: () => void;
  } = $props();

  const listId = `keyword-suggestions-${Math.random().toString(36).slice(2)}`;
  let query = $state('');
  let open = $state(false);
  let active = $state(-1);

  const keywordLeft = $derived(KEYWORD_MAX_BYTES - em4ByteLength(pillsToText(pills)));
  const textLeft = $derived(KEYWORD_TEXT_MAX_BYTES - em4ByteLength(text));
  const tooLong = $derived(keywordLeft < 0 || textLeft < 0);
  const suggestions = $derived.by(() => {
    const q = query.trim().toLocaleLowerCase('de');
    const used = new Set(pills.flatMap((p) => (p.kind === 'aao' ? [p.keyword.id] : [])));
    return aao.keywords
      .filter((k) => !used.has(k.id) && k.name.toLocaleLowerCase('de').includes(q))
      .slice(0, 8);
  });
  const hasAaoPill = $derived(pills.some((p) => p.kind === 'aao'));

  // Polls replace the event object; only a different event should clear the half-typed keyword.
  const eventId = $derived(event.id);
  $effect(() => {
    void eventId;
    query = '';
    open = false;
  });

  function setPills(next: KeywordPill[]): void {
    pills = next;
    signal = pillsSignal(next);
  }

  function addPill(pill: KeywordPill): void {
    setPills([...pills, pill]);
    query = '';
    open = false;
    active = -1;
  }

  function addFromInput(): void {
    const value = query.trim();
    if (!value) return;
    const known = aao.keywords.find((k) => k.name.toLocaleLowerCase('de') === value.toLocaleLowerCase('de'));
    addPill(known ? { kind: 'aao', keyword: known } : { kind: 'free', text: value });
  }

  function escalationOf(keyword: AaoKeyword): AaoKeyword | undefined {
    return keyword.escalation ? aao.keywords.find((k) => k.id === keyword.escalation) : undefined;
  }

  function escalate(index: number, target: AaoKeyword): void {
    const present = pills.some((p) => p.kind === 'aao' && p.keyword.id === target.id);
    setPills(pills.flatMap((p, i) => (i !== index ? [p] : present ? [] : [{ kind: 'aao', keyword: target }])));
  }

  function onKeydown(e: KeyboardEvent): void {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      open = true;
      const step = e.key === 'ArrowDown' ? 1 : -1;
      active = suggestions.length ? (active + step + suggestions.length) % suggestions.length : -1;
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (open && suggestions[active]) addPill({ kind: 'aao', keyword: suggestions[active] });
      else addFromInput();
    } else if (e.key === 'Escape') {
      open = false;
      active = -1;
    } else if (e.key === 'Backspace' && !query && pills.length) {
      setPills(pills.slice(0, -1));
    }
  }
</script>

<div class="keyword-bar">
  <div class="keyword-row">
    <div class="pill-box">
      {#each pills as pill, index (index)}
        {@const target = pill.kind === 'aao' ? escalationOf(pill.keyword) : undefined}
        <span class="pill {pill.kind === 'aao' ? pill.keyword.category : 'free'}">
          <span class="pill-name">{pill.kind === 'aao' ? pill.keyword.name : pill.text}</span>
          {#if target}
            <button
              class="pill-action"
              aria-label={`Erhöhen auf ${target.name}`}
              data-tooltip={`Erhöhen auf ${target.name}`}
              onclick={() => escalate(index, target)}><FaIcon icon={ArrowUp} size={10} /></button
            >
          {/if}
          <button
            class="pill-action"
            aria-label="Stichwort entfernen"
            data-tooltip="Stichwort entfernen"
            onclick={() => setPills(pills.filter((_, i) => i !== index))}><FaIcon icon={X} size={10} /></button
          >
        </span>
      {/each}
      <input
        type="text"
        role="combobox"
        aria-label="Stichwort hinzufügen"
        aria-autocomplete="list"
        aria-expanded={open && suggestions.length > 0}
        aria-controls={listId}
        aria-activedescendant={open && suggestions[active] ? `${listId}-${active}` : undefined}
        placeholder={pills.length ? '' : 'Stichwort hinzufügen …'}
        autocomplete="off"
        bind:value={query}
        onfocus={() => (open = true)}
        oninput={() => {
          open = true;
          active = -1;
        }}
        onblur={() => (open = false)}
        onkeydown={onKeydown}
      />
      {#if open && suggestions.length}
        <div class="suggestions" id={listId} role="listbox" aria-label="Stichwörter der AAO">
          {#each suggestions as keyword, index (keyword.id)}
            <!-- Keys are handled on the combobox input through aria-activedescendant. -->
            <!-- svelte-ignore a11y_click_events_have_key_events -->
            <div
              id={`${listId}-${index}`}
              class="suggestion"
              class:active={index === active}
              role="option"
              tabindex="-1"
              aria-selected={index === active}
              onmousedown={(e) => e.preventDefault()}
              onclick={() => addPill({ kind: 'aao', keyword })}
            >
              <i class="dot {keyword.category}" aria-hidden="true"></i>{keyword.name}
            </div>
          {/each}
        </div>
      {/if}
    </div>
    <small class="remaining" class:over={keywordLeft < 0} title="Verbleibende Zeichen im Stichwort">{keywordLeft}</small>
    <button
      class="square"
      aria-label="Vorschlag übernehmen"
      data-tooltip="Vorschlag der AAO vormerken"
      disabled={!hasAaoPill}
      onclick={onApply}>»</button
    >
    <button
      class="square signal"
      class:on={signal}
      aria-label="Sondersignal"
      aria-pressed={signal}
      data-tooltip={signal ? 'Sondersignal an' : 'Sondersignal aus'}
      onclick={() => (signal = !signal)}><FaIcon icon={Siren} size={14} /></button
    >
  </div>
  <div class="keyword-row">
    <input
      class="incident-text"
      type="text"
      aria-label="Einsatztext"
      placeholder="Einsatztext für die Spieler (optional)"
      autocomplete="off"
      bind:value={text}
    />
    <small class="remaining" class:over={textLeft < 0} title="Verbleibende Zeichen im Einsatztext">{textLeft}</small>
    {#if dirty}
      <button disabled={disabled || tooLong} onclick={onSave}><FaIcon icon={Save} size={13} />Stichwort speichern</button>
    {/if}
  </div>
  {#if hint}<div class="hint" role="status">{hint}</div>{/if}
</div>

<style>
  .keyword-bar {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 7px 8px;
    border-bottom: 1px solid var(--border);
  }
  .keyword-row {
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .pill-box {
    position: relative;
    display: flex;
    flex: 1;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px;
    min-width: 0;
    min-height: 29px;
    padding: 2px 5px;
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    background: var(--bg-raised);
  }
  .pill-box:focus-within {
    border-color: var(--border-strong);
  }
  .pill-box input {
    flex: 1;
    min-width: 120px;
    padding: 2px;
    border: 0;
    background: transparent;
    box-shadow: none;
  }
  .pill {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 1px 2px 1px 7px;
    border: 1px solid var(--cat, var(--border-strong));
    border-radius: 11px;
    background: color-mix(in srgb, var(--cat, var(--border-strong)) 24%, transparent);
    font-size: 11px;
    font-weight: 600;
    white-space: nowrap;
  }
  .pill.free {
    border-style: dashed;
    background: transparent;
    color: var(--text-dim);
  }
  .fire {
    --cat: var(--danger);
  }
  .hazard {
    --cat: var(--warn);
  }
  .thl {
    --cat: var(--accent);
  }
  .water {
    --cat: var(--water);
  }
  .medical {
    --cat: var(--good);
  }
  .info {
    --cat: var(--text-dim);
  }
  .other {
    --cat: var(--cat-other);
  }
  .pill-action {
    width: 18px;
    height: 18px;
    justify-content: center;
    padding: 0;
    border: 0;
    border-radius: 50%;
    background: transparent;
    color: inherit;
  }
  .suggestions {
    position: absolute;
    z-index: 9;
    top: calc(100% + 3px);
    left: 0;
    right: 0;
    padding: 3px;
    border: 1px solid var(--border-strong);
    border-radius: var(--radius-sm);
    background: var(--panel-header);
    box-shadow: var(--shadow);
  }
  .suggestion {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 4px 7px;
    border-radius: var(--radius-sm);
    cursor: pointer;
  }
  .suggestion:hover,
  .suggestion.active {
    background: var(--accent-soft);
  }
  .suggestion.active {
    box-shadow: inset 2px 0 0 var(--accent);
  }
  .dot {
    width: 8px;
    height: 8px;
    flex: 0 0 auto;
    border-radius: 50%;
    background: var(--cat, var(--text-dim));
  }
  .square {
    width: 29px;
    height: 29px;
    justify-content: center;
    padding: 0;
    font-size: 15px;
    font-weight: 700;
  }
  .signal {
    color: var(--text-dim);
  }
  .signal.on {
    border-color: var(--danger);
    color: var(--danger-text);
  }
  .incident-text {
    flex: 1;
    min-width: 0;
  }
  .remaining {
    min-width: 20px;
    color: var(--text-dim);
    font-size: 10px;
    font-variant-numeric: tabular-nums;
    text-align: right;
  }
  .remaining.over {
    color: var(--danger-text);
    font-weight: 700;
  }
  .hint {
    padding: 5px 8px;
    border: 1px solid var(--attention-border);
    border-radius: var(--radius-sm);
    background: var(--attention-bg);
    color: var(--attention-text);
    font-size: 11px;
  }
</style>
