<script lang="ts">
  // Lagetafel unter der Kopfzeile des Alarmmonitors: alle sechs Lagen stehen
  // immer da, aktive leuchten. So sieht man auch, dass gerade alles normal ist.
  import FaIcon from './FaIcon.svelte';
  import { Ship, Siren, Train, TrainTram, TruckMedical, UserDoctor } from '../lib/fontawesome-icons';
  import { MONITOR_STATES, type MonitorStateId } from '../lib/alarm-monitor';

  let { active }: { active: ReadonlySet<MonitorStateId> } = $props();

  const ICONS = {
    'alarm-level': Siren,
    'ambulance-shortage': TruckMedical,
    'doctor-reduction': UserDoctor,
    ship: Ship,
    tram: TrainTram,
    train: Train,
  } as const;
</script>

<ul class="status-board" aria-label="Lage">
  {#each MONITOR_STATES as state (state.id)}
    {@const on = active.has(state.id)}
    <li class="tile {state.tone}" class:on aria-current={on ? 'true' : undefined}>
      <FaIcon icon={ICONS[state.id]} size={18} />
      <span>{state.label}</span>
      <span class="sr-only">{on ? 'aktiv' : 'normal'}</span>
    </li>
  {/each}
</ul>

<style>
  .status-board {
    display: grid;
    grid-template-columns: repeat(6, minmax(0, 1fr));
    gap: 1px;
    margin: 0;
    padding: 0;
    list-style: none;
    border-bottom: 1px solid var(--monitor-border, #2a2c30);
    background: var(--monitor-border, #2a2c30);
  }
  .tile {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding: 10px 16px;
    background: #16181a;
    color: #5a5e65;
    font-size: 15px;
    font-weight: 700;
  }
  .tile span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .tile :global(svg) {
    flex: 0 0 auto;
  }
  .tile.on {
    box-shadow: inset 0 -3px 0 var(--tone);
    background: var(--tone-bg);
    color: var(--tone);
  }
  .critical {
    --tone: #ff8a80;
    --tone-bg: #c62a2a;
  }
  .critical.on {
    color: #fff;
  }
  .warning {
    --tone: #ffb547;
    --tone-bg: #33250f;
  }
  .traffic {
    --tone: #7fb6ff;
    --tone-bg: #14243a;
  }
  @media (max-width: 1100px) {
    .status-board {
      grid-template-columns: repeat(3, minmax(0, 1fr));
    }
  }
</style>
