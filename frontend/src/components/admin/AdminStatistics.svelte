<script lang="ts">
  import AdminMetrics from './AdminMetrics.svelte';
  import {
    fetchStatistics,
    formatCount,
    formatDecimal,
    formatMinutes,
    HEATMAP_WEEKDAYS,
    kpiChange,
    shortDay,
    STATISTICS_RANGES,
    statisticsCategories,
    statisticsHeatmap,
    statisticsKeywords,
    statisticsKpis,
    statisticsModShares,
    statisticsMods,
    statisticsSessionColumns,
    statisticsTrend,
    statisticsVehicleTypes,
    type Kpi,
    type ModFilter,
    type StatisticsSummary,
    type TrendBucket,
    type TrendMetric,
    type TrendPoint,
  } from '../../lib/admin-statistics';

  const { key }: { key: string } = $props();

  let days = $state(30);
  let mod = $state<ModFilter>(null);
  let metric = $state<TrendMetric>('events');
  let bucket = $state<TrendBucket>('day');
  let summary = $state<StatisticsSummary | null>(null);
  let error = $state('');
  let hovered = $state<TrendPoint | null>(null);
  let hoveredCell = $state<{ day: number; hour: number } | null>(null);

  $effect(() => {
    void load(key, days);
  });

  async function load(current: string, range: number): Promise<void> {
    try {
      summary = await fetchStatistics(current, range);
      error = '';
    } catch (cause) {
      error = (cause as Error).message;
    }
  }

  const METRICS: { id: TrendMetric; label: string }[] = [
    { id: 'events', label: 'Einsätze' },
    { id: 'sessions', label: 'Sitzungen' },
    { id: 'alarms', label: 'Alarme' },
  ];
  const HEAT_RAMP = ['#1c2a44', '#24427a', '#2f5fb3', '#4c8dff', '#9cc0ff'];

  const mods = $derived(summary ? statisticsMods(summary) : []);
  const visibleMods = $derived(mods.filter((entry) => mod === null || entry.id === mod));
  const kpis = $derived(summary ? statisticsKpis(summary, mod) : []);
  const trend = $derived(summary ? statisticsTrend(summary, mod, metric, bucket) : []);
  const trendPeak = $derived(Math.max(1, ...trend.map((point) => point.total)));
  const trendTotal = $derived(trend.reduce((total, point) => total + point.total, 0));
  const shares = $derived(summary ? statisticsModShares(summary) : []);
  const heatmap = $derived(summary ? statisticsHeatmap(summary, mod) : []);
  const heatPeak = $derived(Math.max(0, ...heatmap.flat()));
  const busiest = $derived.by(() => {
    let best = { day: 0, hour: 0, count: 0 };
    heatmap.forEach((row, day) =>
      row.forEach((count, hour) => {
        if (count > best.count) best = { day, hour, count };
      }),
    );
    return best;
  });
  const categories = $derived(summary ? statisticsCategories(summary, mod) : []);
  const categoryPeak = $derived(Math.max(1, ...categories.map((entry) => entry.count)));
  const keywords = $derived(summary ? statisticsKeywords(summary, mod) : []);
  const vehicleTypes = $derived(summary ? statisticsVehicleTypes(summary, mod) : []);
  const vehiclePeak = $derived(Math.max(1, ...vehicleTypes.map((entry) => entry.count)));
  const sessionColumns = $derived(summary ? statisticsSessionColumns(summary) : []);
  const metricLabel = $derived(METRICS.find((entry) => entry.id === metric)?.label ?? '');

  function formatKpi(kpi: Kpi): string {
    if (kpi.format === 'minutes') return kpi.value ? formatMinutes(kpi.value) : '0 min';
    return kpi.format === 'decimal' ? formatDecimal(kpi.value) : formatCount(kpi.value);
  }

  function heatColor(count: number): string {
    if (!count || !heatPeak) return 'var(--bg-raised)';
    return HEAT_RAMP[Math.min(HEAT_RAMP.length - 1, Math.floor((count / heatPeak) * HEAT_RAMP.length))];
  }

  function hourRange(hour: number): string {
    return `${hour} bis ${hour + 1} Uhr`;
  }
</script>

{#if error}<p class="error" role="alert">{error}</p>{/if}

<div class="filters">
  <div class="seg" role="group" aria-label="Zeitraum">
    {#each STATISTICS_RANGES as range (range.days)}
      <button class:on={days === range.days} aria-pressed={days === range.days} onclick={() => (days = range.days)}
        >{range.label}</button
      >
    {/each}
  </div>
  {#if mods.length > 1}
    <div class="seg" role="group" aria-label="Mod">
      <button class:on={mod === null} aria-pressed={mod === null} onclick={() => (mod = null)}>Alle Mods</button>
      {#each mods as entry (entry.id)}
        <button class:on={mod === entry.id} aria-pressed={mod === entry.id} onclick={() => (mod = entry.id)}
          >{entry.label}</button
        >
      {/each}
    </div>
  {/if}
  {#if summary}
    <span class="since">
      {summary.since
        ? `Erfasst seit ${shortDay(summary.since)}${summary.since.slice(0, 4)}`
        : 'Noch keine Sitzung erfasst'}
    </span>
  {/if}
</div>

{#if summary}
  {#if !summary.enabled}
    <p class="hint">
      Die Sammlung ist abgeschaltet (ENABLE_ANONYMOUS_METRICS=false). Angezeigt werden nur ältere Daten.
    </p>
  {/if}

  <div class="kpis">
    {#each kpis as kpi (kpi.label)}
      {@const change = kpiChange(kpi)}
      <section class="kpi">
        <div class="label">{kpi.label}</div>
        <div class="value">{formatKpi(kpi)}</div>
        <div class="delta" class:up={change !== null && change > 0} class:down={change !== null && change < 0}>
          {change === null ? 'Kein Vorzeitraum' : `${change > 0 ? '+' : ''}${change} % zum Vorzeitraum`}
        </div>
      </section>
    {/each}
  </div>

  <div class="row wide-left">
    <section>
      <h2>Verlauf</h2>
      <div class="controls">
        <div class="seg small" role="group" aria-label="Wert">
          {#each METRICS as entry (entry.id)}
            <button
              class:on={metric === entry.id}
              aria-pressed={metric === entry.id}
              onclick={() => (metric = entry.id)}>{entry.label}</button
            >
          {/each}
        </div>
        <div class="seg small" role="group" aria-label="Einteilung">
          <button class:on={bucket === 'day'} aria-pressed={bucket === 'day'} onclick={() => (bucket = 'day')}
            >Tag</button
          >
          <button class:on={bucket === 'week'} aria-pressed={bucket === 'week'} onclick={() => (bucket = 'week')}
            >Woche</button
          >
        </div>
      </div>
      <p class="readout" aria-live="polite">
        {#if hovered}
          <strong>{hovered.label}:</strong>
          {formatCount(hovered.total)}
          {metricLabel}
          {#each visibleMods as entry (entry.id)}
            <span class="item"
              ><i style={`background:${entry.color}`}></i>{entry.label}
              {formatCount(hovered.values[entry.id] ?? 0)}</span
            >
          {/each}
        {:else}
          <strong>{formatCount(trendTotal)} {metricLabel}</strong> im Zeitraum, höchstens {formatCount(trendPeak)}
          {bucket === 'week' ? 'je Woche' : 'am Tag'}
        {/if}
      </p>
      <div
        class="chart"
        style={`gap:${trend.length > 180 ? 0 : trend.length > 60 ? 1 : 2}px`}
        role="img"
        aria-label={`${metricLabel} je ${bucket === 'week' ? 'Woche' : 'Tag'}`}
        onmouseleave={() => (hovered = null)}
      >
        {#each trend as point (point.key)}
          <div class="col" role="presentation" onmouseenter={() => (hovered = point)}>
            {#each visibleMods as entry (entry.id)}
              {#if point.values[entry.id]}
                <span style={`height:${(point.values[entry.id] / trendPeak) * 100}%;background:${entry.color}`}></span>
              {/if}
            {/each}
          </div>
        {/each}
      </div>
      {#if trend.length}
        <div class="axis">
          <span>{trend[0].label}</span>
          <span>{trend[trend.length - 1].label}</span>
        </div>
      {/if}
      {#if visibleMods.length > 1}
        <div class="legend">
          {#each visibleMods as entry (entry.id)}
            <span><i style={`background:${entry.color}`}></i>{entry.label}</span>
          {/each}
        </div>
      {/if}
    </section>

    <section>
      <h2>Anteil der Mods</h2>
      {#each shares as share (share.label)}
        <div class="share">
          <div class="share-head"><span>{share.label}</span><span>{formatCount(share.total)}</span></div>
          <div class="stack">
            {#each share.parts as part (part.mod.id)}
              {#if part.count}<span
                  style={`width:${part.percent}%;background:${part.mod.color}`}
                  title={`${part.mod.label}: ${formatCount(part.count)}`}
                ></span>{/if}
            {/each}
          </div>
          <ul>
            {#each share.parts as part (part.mod.id)}
              <li>
                <span><i style={`background:${part.mod.color}`}></i>{part.mod.label}</span><b>{part.percent} %</b>
              </li>
            {/each}
          </ul>
        </div>
      {/each}
      <p class="hint small">Gilt immer für alle Mods.</p>
    </section>
  </div>

  <section>
    <h2>Wann gespielt wird <span class="sub">Einsätze nach Wochentag und Uhrzeit</span></h2>
    <div
      class="heat"
      role="img"
      aria-label="Einsätze nach Wochentag und Uhrzeit"
      onmouseleave={() => (hoveredCell = null)}
    >
      <span></span>
      {#each Array.from({ length: 24 }, (_, hour) => hour) as hour (hour)}
        <span class="hour">{hour % 3 === 0 ? hour : ''}</span>
      {/each}
      {#each heatmap as row, day (day)}
        <span class="weekday">{HEATMAP_WEEKDAYS[day]}</span>
        {#each row as count, hour (hour)}
          <span
            class="cell"
            role="presentation"
            style={`background:${heatColor(count)}`}
            onmouseenter={() => (hoveredCell = { day, hour })}
          ></span>
        {/each}
      {/each}
    </div>
    <div class="heat-foot">
      <span>
        {#if hoveredCell}
          {HEATMAP_WEEKDAYS[hoveredCell.day]}, {hourRange(hoveredCell.hour)}: {formatCount(
            heatmap[hoveredCell.day][hoveredCell.hour],
          )} Einsätze
        {:else if busiest.count}
          Spitzenzeit: {HEATMAP_WEEKDAYS[busiest.day]}, {hourRange(busiest.hour)} ({formatCount(busiest.count)} Einsätze)
        {:else}
          Keine Einsätze im Zeitraum.
        {/if}
      </span>
      <span class="ramp"
        >wenig {#each HEAT_RAMP as color (color)}<i style={`background:${color}`}></i>{/each} viel</span
      >
    </div>
  </section>

  <div class="row wide-right">
    <section>
      <h2>Einsatzarten</h2>
      {#if categories.length}
        <div class="hbars">
          {#each categories as entry (entry.key)}
            <div class="hbar" title={`${entry.label}: ${formatCount(entry.count)} Einsätze`}>
              <span>{entry.label}</span>
              <div class="track">
                <div
                  class="fill"
                  style={`width:${(entry.count / categoryPeak) * 100}%;background:${entry.color}`}
                ></div>
              </div>
              <b>{entry.percent} %</b>
            </div>
          {/each}
        </div>
      {:else}
        <p class="hint">Keine Einsätze im Zeitraum.</p>
      {/if}
    </section>
    <section class="sheet">
      <h2>Häufigste Stichworte</h2>
      {#if keywords.length}
        <table>
          <thead><tr><th>Stichwort</th><th>Einsätze</th><th>Anteil</th><th>Ø Dauer</th><th>Ø Alarme</th></tr></thead>
          <tbody>
            {#each keywords as entry (entry.name)}
              <tr>
                <td><i style={`background:${entry.color}`}></i>{entry.name}</td>
                <td>{formatCount(entry.count)}</td>
                <td>{entry.percent} %</td>
                <td>{entry.averageMinutes === null ? 'offen' : formatMinutes(entry.averageMinutes)}</td>
                <td>{formatDecimal(entry.averageAlarms)}</td>
              </tr>
            {/each}
          </tbody>
        </table>
      {:else}
        <p class="hint">Keine Einsätze im Zeitraum.</p>
      {/if}
    </section>
  </div>

  <div class="row wide-right">
    <section>
      <h2>Meistalarmierte Fahrzeugtypen</h2>
      {#if vehicleTypes.length}
        <div class="hbars">
          {#each vehicleTypes as entry (entry.type)}
            <div class="hbar">
              <span>{entry.type}</span>
              <div class="track">
                <div class="fill neutral" style={`width:${(entry.count / vehiclePeak) * 100}%`}></div>
              </div>
              <b>{formatCount(entry.count)}</b>
            </div>
          {/each}
        </div>
      {:else}
        <p class="hint">Keine Alarme im Zeitraum.</p>
      {/if}
    </section>
    <section class="sheet">
      <h2>Sitzungen je Mod</h2>
      {#if sessionColumns.length}
        <table>
          <thead>
            <tr>
              <th>Kennzahl</th>
              {#each sessionColumns as column (column.label)}<th>{column.label}</th>{/each}
            </tr>
          </thead>
          <tbody>
            <tr
              ><td>Sitzungen</td>{#each sessionColumns as c (c.label)}<td>{formatCount(c.sessions)}</td>{/each}</tr
            >
            <tr
              ><td>Ø Dauer</td>{#each sessionColumns as c (c.label)}<td>{formatMinutes(c.averageMinutes)}</td
                >{/each}</tr
            >
            <tr
              ><td>Längste Sitzung</td>{#each sessionColumns as c (c.label)}<td>{formatMinutes(c.longestMinutes)}</td
                >{/each}</tr
            >
            <tr
              ><td>Mehrspieler-Anteil</td>{#each sessionColumns as c (c.label)}<td>{c.multiplayerPercent} %</td
                >{/each}</tr
            >
            <tr
              ><td>Einsätze je Sitzung</td>{#each sessionColumns as c (c.label)}<td
                  >{formatDecimal(c.eventsPerSession)}</td
                >{/each}</tr
            >
            <tr
              ><td>Einsätze je Stunde</td>{#each sessionColumns as c (c.label)}<td>{formatDecimal(c.eventsPerHour)}</td
                >{/each}</tr
            >
          </tbody>
        </table>
      {:else}
        <p class="hint">Keine Sitzungen im Zeitraum.</p>
      {/if}
    </section>
  </div>
{:else if !error}
  <p class="hint">Statistik wird geladen.</p>
{/if}

<details class="tech">
  <summary>Technik: Ladezeit und sichtbare Einsätze</summary>
  <div class="tech-body"><AdminMetrics {key} /></div>
</details>

<style>
  .filters {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
  }
  .since {
    margin-left: auto;
    font-size: 13px;
    color: var(--text-dim);
  }
  .seg {
    display: inline-flex;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    overflow: hidden;
  }
  .seg button {
    padding: 6px 12px;
    border: 0;
    background: none;
    color: var(--text-dim);
    font: inherit;
    font-size: 13px;
    cursor: pointer;
  }
  .seg button + button {
    border-left: 1px solid var(--border);
  }
  .seg button:hover {
    color: var(--text);
  }
  .seg button.on {
    background: var(--panel-header);
    color: var(--text);
  }
  section {
    min-width: 0;
    padding: 12px 14px;
    border: 1px solid var(--border);
    border-radius: var(--radius);
    background: var(--panel);
  }
  h2 {
    margin: 0 0 10px;
    font-size: 14px;
    font-weight: 600;
  }
  .sub {
    margin-left: 6px;
    font-weight: 400;
    color: var(--text-dim);
  }
  i {
    display: inline-block;
    width: 10px;
    height: 10px;
    margin-right: 6px;
    border-radius: 2px;
    vertical-align: -1px;
  }
  .kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
    gap: 12px;
  }
  .kpi .label {
    font-size: 13px;
    color: var(--text-dim);
  }
  .kpi .value {
    margin-top: 2px;
    font-size: 24px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }
  .delta {
    font-size: 12px;
    color: var(--text-dim);
  }
  .delta.up {
    color: var(--good-text);
  }
  .delta.down {
    color: var(--danger-text);
  }
  .row {
    display: grid;
    gap: 16px;
  }
  .wide-left {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  }
  .wide-right {
    grid-template-columns: minmax(0, 1fr) minmax(0, 2fr);
  }
  @media (max-width: 860px) {
    .wide-left,
    .wide-right {
      grid-template-columns: minmax(0, 1fr);
    }
  }
  .controls {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 10px;
  }
  .readout {
    min-height: 20px;
    margin: 0 0 8px;
    font-size: 14px;
    color: var(--text);
  }
  .readout .item {
    margin-left: 12px;
    color: var(--text-dim);
  }
  .chart {
    display: flex;
    align-items: flex-end;
    gap: 2px;
    height: 180px;
    border-bottom: 1px solid var(--border-strong);
  }
  .col {
    display: flex;
    flex: 1 1 0;
    flex-direction: column-reverse;
    gap: 2px;
    min-width: 0;
    height: 100%;
  }
  .col span:last-child {
    border-radius: 3px 3px 0 0;
  }
  .col:hover {
    background: var(--accent-soft);
  }
  .axis,
  .legend {
    display: flex;
    justify-content: space-between;
    margin-top: 6px;
    font-size: 13px;
    color: var(--text-dim);
  }
  .legend {
    justify-content: flex-start;
    gap: 16px;
  }
  .share {
    margin-bottom: 14px;
  }
  .share-head,
  .share li {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
  }
  .share-head {
    margin-bottom: 4px;
    color: var(--text-dim);
  }
  .stack {
    display: flex;
    gap: 2px;
    height: 14px;
    border-radius: 3px;
    overflow: hidden;
    background: var(--bg-raised);
  }
  .share ul {
    display: grid;
    gap: 2px;
    margin: 6px 0 0;
    padding: 0;
    list-style: none;
  }
  .share b,
  .hbar b {
    font-weight: 600;
    font-variant-numeric: tabular-nums;
  }
  .heat {
    display: grid;
    grid-template-columns: 28px repeat(24, minmax(0, 1fr));
    gap: 2px;
    font-size: 12px;
    color: var(--text-dim);
  }
  .heat .cell {
    height: 22px;
    border-radius: 2px;
  }
  .heat .cell:hover {
    outline: 1px solid var(--text);
  }
  .heat .weekday {
    display: flex;
    align-items: center;
  }
  .heat .hour {
    text-align: center;
  }
  .heat-foot {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;
    margin-top: 8px;
    font-size: 13px;
    color: var(--text-dim);
  }
  .ramp i {
    width: 18px;
    margin: 0 1px;
  }
  .hbars {
    display: grid;
    gap: 8px;
    font-size: 13px;
  }
  .hbar {
    display: grid;
    grid-template-columns: 100px minmax(0, 1fr) 48px;
    gap: 8px;
    align-items: center;
  }
  .hbar b {
    text-align: right;
  }
  .track {
    height: 10px;
  }
  .fill {
    height: 100%;
    border-radius: 0 3px 3px 0;
  }
  .fill.neutral {
    background: var(--text-dim);
  }
  .sheet {
    overflow-x: auto;
  }
  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 13px;
  }
  th,
  td {
    padding: 6px 10px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    white-space: nowrap;
  }
  th {
    font-weight: 600;
    color: var(--text-dim);
  }
  td:not(:first-child),
  th:not(:first-child) {
    text-align: right;
    font-variant-numeric: tabular-nums;
  }
  tbody tr:last-child td {
    border-bottom: 0;
  }
  .tech summary {
    cursor: pointer;
    font-size: 13px;
    color: var(--text-dim);
  }
  .tech-body {
    display: flex;
    flex-direction: column;
    gap: 16px;
    margin-top: 12px;
  }
  .error {
    margin: 0;
    color: var(--danger-text);
    font-size: 13px;
  }
  .hint {
    margin: 0;
    color: var(--text-dim);
    font-size: 13px;
  }
  .hint.small {
    font-size: 12px;
  }
</style>
