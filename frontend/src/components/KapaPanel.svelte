<script lang="ts">
  import { compareHospitalNames } from '../lib/hospital-capacity';
  import {
    KAPA_AREAS,
    hasKapaData,
    kapaAreaName,
    kapaCell,
    kapaCodeText,
    kapaPatient,
    kapaReserved,
    kapaUrgency,
    reservationArea,
    type KapaArea,
    type KapaCell,
  } from '../lib/kapa';
  import { app } from '../lib/state.svelte';
  import type { Hospital, HospitalReservation } from '../lib/types';

  let tab = $state<'capacity' | 'registrations'>('capacity');

  const hospitals = $derived([...app.hospitals].sort((left, right) => compareHospitalNames(left.name, right.name)));

  function cellFor(hospital: Hospital, area: KapaArea): KapaCell | null {
    return kapaCell(hospital, area, kapaReserved(app.hospitalReservations, app.vehicles, hospital.id, area));
  }

  function cellLabel(cell: KapaCell, area: KapaArea): string {
    const name = kapaAreaName(area);
    if (cell.level === 'none') return `${name}: nicht vorhanden`;
    if (cell.level === 'always') return `${name}: nimmt immer auf`;
    return `${name}: ${Math.max(0, cell.free)} frei von ${cell.total}`;
  }

  function patientFor(reservation: HospitalReservation) {
    return kapaPatient(app.vehicles.find((vehicle) => vehicle.id === reservation.vehicle_id));
  }
</script>

<section class="panel">
  <div class="panel-header">
    <h2>KAPA</h2>
    <div class="tabs" role="tablist">
      <button class="tab" class:active={tab === 'capacity'} role="tab" aria-selected={tab === 'capacity'} onclick={() => (tab = 'capacity')}>
        Behandlungskapazitäten
      </button>
      <button
        class="tab"
        class:active={tab === 'registrations'}
        role="tab"
        aria-selected={tab === 'registrations'}
        onclick={() => (tab = 'registrations')}
      >
        Anmeldungen <span class="count">{app.hospitalReservations.length}</span>
      </button>
    </div>
  </div>

  <div class="panel-body table-wrap" role="tabpanel">
    {#if tab === 'capacity'}
      <table class="matrix" aria-label="Behandlungskapazitäten">
        <thead>
          <tr>
            <th class="hospital">Klinik</th>
            {#each KAPA_AREAS as area (area.id)}
              <th data-tooltip={`${area.name}, Codes ${area.group}`}>
                <strong>{area.short}</strong>
                <span>{area.name}</span>
                <small>{area.group}</small>
              </th>
            {/each}
          </tr>
        </thead>
        <tbody>
          {#each hospitals as hospital (hospital.id)}
            <tr>
              <td class="hospital">{hospital.name || 'Krankenhaus'}</td>
              {#if hasKapaData(hospital)}
                {#each KAPA_AREAS as area (area.id)}
                  {@const cell = cellFor(hospital, area.id)}
                  <td>
                    {#if cell}
                      <div class="cell {cell.level}" aria-label={cellLabel(cell, area.id)} data-tooltip={cellLabel(cell, area.id)}>
                        {#if cell.level === 'none'}
                          <span class="value">-</span>
                        {:else if cell.level === 'always'}
                          <span class="value">immer</span>
                        {:else}
                          <span class="value"><strong>{Math.max(0, cell.free)}</strong> <small>von {cell.total}</small></span>
                        {/if}
                      </div>
                    {/if}
                  </td>
                {/each}
              {:else}
                <td class="no-data" colspan={KAPA_AREAS.length}>keine KAPA-Daten</td>
              {/if}
            </tr>
          {/each}
        </tbody>
      </table>
      {#if !hospitals.length}<div class="empty-hint">Keine Krankenhäuser gemeldet</div>{/if}
    {:else}
      <table class="list" aria-label="Anmeldungen">
        <thead>
          <tr><th>Fahrzeug</th><th>Code</th><th>Notarzt</th><th>Ziel</th><th>Fachbereich</th><th>Herkunft</th><th>Stand</th></tr>
        </thead>
        <tbody>
          {#each app.hospitalReservations as reservation (reservation.id)}
            {@const patient = patientFor(reservation)}
            <tr>
              <td>{reservation.vehicle_name || reservation.game_vehicle_id}</td>
              <td>
                {#if patient}
                  <span class="code urgency-{kapaUrgency(patient.code)}">{patient.code}</span> {kapaCodeText(patient.code)}
                {:else}-{/if}
              </td>
              <td>{patient ? (patient.doctor ? 'ja' : 'nein') : '-'}</td>
              <td>{reservation.hospital_name || 'Klinik'}</td>
              <td>{kapaAreaName(reservationArea(reservation, app.vehicles)) || '-'}</td>
              <td>{reservation.assigned_by === 'orgl' ? 'OrgL' : 'Leitstelle'}</td>
              <td>{reservation.status === 'arrived' ? 'angekommen' : 'reserviert'}</td>
            </tr>
          {/each}
        </tbody>
      </table>
      {#if !app.hospitalReservations.length}<div class="empty-hint">Keine Anmeldungen</div>{/if}
    {/if}
  </div>
</section>

<style>
  .tabs {
    display: flex;
    gap: 4px;
  }

  .tab {
    padding: 4px 10px;
    font-size: 12px;
    border-radius: var(--radius-sm);
    background: transparent;
    border-color: transparent;
    color: var(--text-dim);
  }

  .tab.active {
    background: var(--accent-soft);
    border-color: var(--selection);
    color: var(--text);
  }

  .count {
    font-size: 11px;
    color: var(--text-dim);
    background: var(--bg-raised);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    padding: 0 6px;
  }

  .table-wrap {
    padding: 0;
  }

  table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
  }

  th {
    padding: 4px 5px;
    color: var(--text-dim);
    font-size: 10px;
    font-weight: 500;
    text-align: left;
    vertical-align: bottom;
    border-bottom: 1px solid var(--border);
    background: var(--panel-header);
    position: sticky;
    top: 0;
  }

  td {
    padding: 4px 5px;
    border-bottom: 1px solid var(--border);
    color: var(--text);
  }

  /* Gleich breite Fachbereichsspalten, sonst macht "Schockraum/Intensiv" SI breiter als den Rest. */
  .matrix {
    table-layout: fixed;
  }

  .matrix th.hospital {
    width: 9.5rem;
  }

  .matrix th:not(.hospital) {
    text-align: center;
    overflow-wrap: anywhere;
  }

  .matrix th strong,
  .matrix th span,
  .matrix th small {
    display: block;
  }

  .matrix th strong {
    color: var(--text);
    font-size: 11px;
  }

  .matrix th small {
    font-variant-numeric: tabular-nums;
  }

  td.hospital {
    font-weight: 600;
    white-space: nowrap;
  }

  .no-data {
    color: var(--text-dim);
    font-style: italic;
  }

  .cell {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 26px;
    border: 1px solid var(--border);
    border-left-width: 4px;
    border-radius: var(--radius-sm);
    background: var(--bg-raised);
    font-variant-numeric: tabular-nums;
  }

  .cell small {
    color: var(--text-dim);
    font-size: 9px;
  }

  .cell.ok {
    border-left-color: var(--good);
  }

  .cell.ok strong {
    color: var(--good-text);
  }

  .cell.low {
    border-left-color: var(--hospital-capacity-low);
  }

  .cell.low strong {
    color: var(--hospital-capacity-low-text);
  }

  .cell.full {
    border-color: var(--danger);
  }

  .cell.full strong {
    color: var(--danger-text);
  }

  .cell.none {
    border: 1px dashed var(--border-strong);
    background: transparent;
    color: var(--text-dim);
  }

  .cell.always {
    border-left-color: var(--status-5-border);
    color: var(--status-5-border);
    font-weight: 600;
  }

  .list td {
    white-space: nowrap;
  }

  .code {
    display: inline-block;
    padding: 0 4px;
    border: 1px solid var(--border-strong);
    border-radius: var(--radius-sm);
    font:
      600 11px ui-monospace,
      'Cascadia Mono',
      Consolas,
      monospace;
  }

  .code.urgency-1 {
    border-color: var(--danger);
    color: var(--danger-text);
  }

  .code.urgency-2 {
    border-color: var(--hospital-capacity-low);
    color: var(--hospital-capacity-low-text);
  }

  .code.urgency-3 {
    border-color: var(--good);
    color: var(--good-text);
  }
</style>
