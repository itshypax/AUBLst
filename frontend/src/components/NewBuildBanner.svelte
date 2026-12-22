<script lang="ts">
  import FaIcon from './FaIcon.svelte';
  import { RefreshCw } from '../lib/fontawesome-icons';

  let { onDismiss }: { onDismiss: () => void } = $props();
</script>

<div class="new-build" role="status">
  <FaIcon icon={RefreshCw} size={14} aria-hidden="true" />
  <div><strong>Neue Version verfügbar</strong><span>Die Sitzung bleibt beim Neuladen erhalten.</span></div>
  <button class="reload" onclick={() => location.reload()}>Neu laden</button>
  <button onclick={onDismiss}>Später</button>
</div>

<style>
  .new-build { min-height: 38px; flex: 0 0 auto; display: flex; align-items: center; justify-content: center; gap: 9px; padding: 5px 12px; border-bottom: 1px solid var(--border-strong); background: var(--panel-header); color: var(--text); font-size: 12px; }
  .new-build > div { display: flex; align-items: baseline; gap: 6px; }
  .new-build div span { color: var(--text-dim); }
  button { min-height: 25px; padding: 3px 9px; font-size: 12px; }
  .reload { border-color: var(--accent); background: var(--accent); color: #fff; font-weight: 600; }
  .reload:hover:not(:disabled) { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 85%, #000); }
  @media (max-width: 640px) { .new-build { justify-content: flex-start; } .new-build > div { flex: 1; flex-direction: column; gap: 0; } }
</style>
