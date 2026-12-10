<script lang="ts">
  import { untrack } from 'svelte';
  import FaIcon from './FaIcon.svelte';
  import { Axe, Biohazard, CircleCheck, Cross, Flame, Grid3X3, MessageSquareText, RadioTower, Search, TriangleAlert, Waves } from '../lib/fontawesome-icons';
  import { api } from '../lib/api';
  import { eventCategory, type EventCategory } from '../lib/classify';
  import { refreshState } from '../lib/polling';
  import { app, askConfirm, canWrite, openAssign, setHighlightedEvent, showNotice } from '../lib/state.svelte';
  import type { EventItem } from '../lib/types';
  import { EVENTS_FILTERS, type EventsFilter } from '../lib/workspaces';
  import EmptyState from './EmptyState.svelte';

  let {
    filterSettings = null,
    onFilterSettingsChange,
  }: {
    filterSettings?: EventsFilter[] | null;
    onFilterSettingsChange?: (filters: EventsFilter[]) => void;
  } = $props();

  let query = $state('');
  type EventFilter = EventsFilter;

  let filters = $state<Set<EventFilter>>(new Set(EVENTS_FILTERS));

  // Filter aus dem Layout übernehmen; ohne Vorgabe gelten beide.
  $effect(() => {
    const settings = filterSettings;
    untrack(() => {
      filters = new Set(settings ?? EVENTS_FILTERS);
    });
  });
  let tableView = $state(localStorage.getItem('eventsView') === 'table');
  let now = $state(Date.now());
  let finishing = $state<Set<number>>(new Set());

  $effect(() => {
    const timer = setInterval(() => (now = Date.now()), 30_000);
    return () => clearInterval(timer);
  });

  const counts = $derived({
    new: app.events.filter((event) => event.status === 'active' && assignedCount(event.id) === 0).length,
    current: app.events.filter((event) => event.status === 'active' && assignedCount(event.id) > 0).length,
  });

  const sorted = $derived(
    [...app.events]
      .filter((event) => event.status === 'active')
      .filter((event) => filters.has(eventFilter(event)))
      .filter((event) => `${event.name ?? ''} ${event.id}`.toLocaleLowerCase('de').includes(query.trim().toLocaleLowerCase('de')))
      .sort((a, b) => (b.created_at ?? '').localeCompare(a.created_at ?? '') || b.id - a.id)
  );

  const categoryIcon = { fire: Flame, hazard: Biohazard, water: Waves, thl: Axe, medical: Cross, info: MessageSquareText, other: TriangleAlert };
  const categoryTitle: Record<EventCategory, string> = {
    fire: 'Brandeinsatz',
    hazard: 'Gefahrguteinsatz',
    water: 'Wassereinsatz',
    thl: 'Hilfeleistung',
    medical: 'Medizinischer Einsatz',
    info: 'Info-Meldung',
    other: 'Einsatz',
  };

  async function finish(ev: EventItem, e: MouseEvent): Promise<void> {
    e.stopPropagation();
    if (finishing.has(ev.id)) return;
    if (!(await askConfirm(`Einsatz „${ev.name}“ wirklich abschließen?`))) return;
    finishing = new Set(finishing).add(ev.id);
    try {
      await api('events_finish', { event_id: ev.id });
      showNotice(`Einsatz "${ev.name || ev.id}" abgeschlossen`);
      await refreshState();
    } catch (err) {
      app.lastError = (err as Error).message;
    } finally {
      const next = new Set(finishing);
      next.delete(ev.id);
      finishing = next;
    }
  }

  function ageText(ev: EventItem): string {
    if (!ev.created_at) return '';
    const elapsed = Math.max(0, now - new Date(ev.created_at.replace(' ', 'T')).getTime());
    const minutes = Math.floor(elapsed / 60_000);
    if (minutes < 1) return 'gerade angelegt';
    if (minutes < 60) return `seit ${minutes} Min.`;
    return `seit ${Math.floor(minutes / 60)} Std. ${minutes % 60} Min.`;
  }

  function assignedCount(id: number): number {
    return app.assignments.filter((item) => Number(item.event_id) === id).length;
  }

  function eventFilter(event: EventItem): EventFilter {
    return assignedCount(event.id) === 0 ? 'new' : 'current';
  }

  function toggleTableView(): void {
    tableView = !tableView;
    localStorage.setItem('eventsView', tableView ? 'table' : 'cards');
  }

  function toggleFilter(filter: EventFilter): void {
    const next = new Set(filters);
    if (next.has(filter)) next.delete(filter);
    else next.add(filter);
    filters = next;
    onFilterSettingsChange?.(EVENTS_FILTERS.filter((item) => next.has(item)));
  }

</script>

<section class="panel">
  <div class="panel-header">
    <h2>Einsätze</h2>
    <span class="spacer"></span>
    <label class="event-search">
      <FaIcon icon={Search} size={13} />
      <span class="sr-only">Einsätze filtern</span>
      <input type="text" bind:value={query} placeholder="Filtern" />
    </label>
    <button class="ghost" aria-pressed={tableView} data-tooltip={tableView ? 'Als Karten anzeigen' : 'Als Tabelle anzeigen'} aria-label="Einsätze als Tabelle anzeigen" onclick={toggleTableView}>
      <FaIcon icon={Grid3X3} size={14} />
    </button>
    <span class="count">{sorted.length}</span>
  </div>
  <div class="event-filters" aria-label="Einsatzstatus">
    <button class:active={filters.has('new')} aria-pressed={filters.has('new')} onclick={() => toggleFilter('new')}>Neu <span>{counts.new}</span></button>
    <button class:active={filters.has('current')} aria-pressed={filters.has('current')} onclick={() => toggleFilter('current')}>Aktuell <span>{counts.current}</span></button>
  </div>
  <div class="panel-body" class:table={tableView}>
    {#if tableView && sorted.length}
      <div class="table-head" aria-hidden="true"><span>Nr</span><span></span><span>Einsatz</span><span>Alter</span><span>Fz</span></div>
    {/if}
    {#each sorted as ev (ev.id)}
      {@const cat = eventCategory(ev.name)}
      {@const isControlRoomEvent = ev.created_by === 'frontend'}
      {@const Icon = isControlRoomEvent ? RadioTower : categoryIcon[cat]}
      {@const iconTitle = isControlRoomEvent ? 'Leitstellen-Einsatz' : categoryTitle[cat]}
      {@const isAvailableInGame = !isControlRoomEvent || (ev.game_event_id !== null && String(ev.game_event_id).trim() !== '')}
      {@const age = ageText(ev)}
      <div class="row {cat}" role="group" class:control-room={isControlRoomEvent} class:highlighted={app.highlightedEventId === ev.id} class:open={app.assignEvent?.id === ev.id} onmouseenter={() => setHighlightedEvent(ev.id)} onmouseleave={() => setHighlightedEvent(null)}>
        <button class="event-open" onclick={() => openAssign(ev)}>
          {#if tableView}<span class="cell-id">{ev.id}</span>{/if}
          <span class="cat {cat}" class:control-room={isControlRoomEvent} data-tooltip={iconTitle} aria-label={iconTitle}><FaIcon icon={Icon} size={tableView ? 14 : 16} /></span>
          {#if tableView}
            <span class="name">{ev.name || 'Einsatz'}</span>
            <span class="cell-age">{age.replace(/^seit /, '').replace('gerade angelegt', 'neu')}</span>
            <span class="cell-count" aria-label={`${assignedCount(ev.id)} Fahrzeuge`}>{assignedCount(ev.id)}</span>
          {:else}
          <span class="details">
            <span class="name">{ev.name || 'Einsatz'}</span>
            <span class="meta">
              {#if age}{age} · {/if}#{ev.id} · {assignedCount(ev.id)} {assignedCount(ev.id) === 1 ? 'Fahrzeug' : 'Fahrzeuge'}
              {#if isControlRoomEvent} · {isAvailableInGame ? 'Leitstelle' : 'wird ans Spiel übertragen'}{/if}
            </span>
          </span>
          {/if}
        </button>
        {#if isControlRoomEvent}
          <button class="ghost finish" data-tooltip="Einsatz abschließen" aria-label="Einsatz abschließen" disabled={finishing.has(ev.id) || !canWrite()} onclick={(e) => void finish(ev, e)}>
            <FaIcon icon={CircleCheck} size={15} />
          </button>
        {/if}
      </div>
    {/each}
    {#if !sorted.length}
      <EmptyState
        compact
        search={Boolean(query.trim())}
        title={query.trim() ? 'Keine passenden Einsätze' : filters.size === 0 ? 'Keine Statusfilter ausgewählt' : 'Keine Einsätze in dieser Auswahl'}
        description={query.trim() ? 'Suchbegriff oder Statusauswahl ändern.' : filters.size === 0 ? 'Mindestens einen Status auswählen, um Einsätze anzuzeigen.' : 'Neue Änderungen erscheinen hier automatisch.'}
      />
    {/if}
  </div>
</section>

<style>
  .count {
    font-size: 11px;
    color: var(--text-dim);
    background: var(--bg-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 1px 7px;
  }

  .event-filters { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); border-bottom: 1px solid var(--border); background: var(--panel-header); }
  .event-filters button { min-height: 34px; justify-content: center; border: 0; border-radius: 0; border-bottom: 2px solid transparent; background: transparent; color: var(--text-dim); font-size: 12px; font-weight: 650; }
  .event-filters button:hover { background: var(--accent-soft); color: var(--text); }
  .event-filters button.active { border-bottom-color: var(--accent); background: var(--accent-soft); color: var(--text); }
  .event-filters span { min-width: 19px; padding: 1px 5px; border: 1px solid var(--border); border-radius: 999px; font-size: 10px; font-variant-numeric: tabular-nums; }

  .row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 6px 8px;
    margin-bottom: 4px;
    border-radius: var(--radius-sm);
    border: 1px solid var(--border);
    border-left-width: 3px;
    border-left-color: var(--text-dim);
    background: var(--bg-raised);
  }

  .row:hover,
  .row.highlighted {
    border-top-color: var(--selection);
    border-right-color: var(--selection);
    border-bottom-color: var(--selection);
    background: var(--accent-soft);
  }

  .row.fire { border-left-color: var(--danger); }
  .row.hazard { border-left-color: var(--warn); }
  .row.thl { border-left-color: var(--accent); }
  .row.water { border-left-color: var(--water); }
  .row.medical { border-left-color: var(--good); }
  .row.control-room { border-left-color: var(--accent); }
  .row.open { border-color: var(--accent); background: var(--row-selected); box-shadow: inset 3px 0 0 var(--accent); }

  .table { padding: 0; }
  .table .row { display: grid; grid-template-columns: minmax(0, 1fr) 28px; gap: 4px; margin: 0; padding: 2px 6px 2px 8px; border-radius: 0; border-width: 0 0 1px 3px; border-bottom-color: var(--border); background: transparent; }
  .table .row.open { border-top: 0; border-right: 0; border-bottom-color: var(--accent); background: var(--row-selected); }
  .table-head, .table .event-open { display: grid; grid-template-columns: 34px 16px minmax(0, 1fr) 72px 24px; align-items: center; gap: 6px; }
  .table-head { position: sticky; top: 0; z-index: 1; padding: 3px 38px 3px 11px; background: var(--panel-header); border-bottom: 1px solid var(--border-strong); color: var(--text-dim); font-size: 11.5px; font-weight: 600; }
  .table .event-open { min-height: 24px; }
  .cell-id, .cell-age, .cell-count { font-size: 12px; color: var(--text-dim); white-space: nowrap; }
  .cell-count { text-align: right; }
  .table .row.open :is(.cell-id, .cell-age, .cell-count) { color: var(--text); }
  .event-open { flex: 1; min-width: 0; justify-content: flex-start; padding: 0; border: 0; background: transparent; text-align: left; }
  .event-open:hover:not(:disabled) { background: transparent; border-color: transparent; }
  .finish { flex: 0 0 auto; }
  .event-search { display: flex; align-items: center; gap: 5px; color: var(--text-dim); }
  .event-search input { width: 110px; padding: 4px 7px; font-size: 12px; }

  .cat {
    display: inline-flex;
    flex: 0 0 auto;
    color: var(--text-dim);
  }

  .cat.fire {
    color: var(--danger);
  }

  .cat.hazard {
    color: var(--warn);
  }

  .cat.thl {
    color: var(--accent);
  }

  .cat.water {
    color: var(--water);
  }

  .cat.medical {
    color: var(--good);
  }

  .cat.control-room {
    color: var(--accent);
  }

  .details {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
    flex: 1;
  }

  .name {
    font-weight: 600;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .meta {
    font-size: 12px;
    color: var(--text-dim);
  }

  @media (max-width: 560px) {
    .panel-header { flex-wrap: wrap; }
    .event-search { order: 3; width: calc(100% - 34px); }
    .event-search input { flex: 1; }
  }
</style>
