<script lang="ts">
  import FaIcon from './FaIcon.svelte';
  import { Bed, Check, Hospital, ShieldPlus, X } from '../lib/fontawesome-icons';
  import { api } from '../lib/api';
  import { focusTrap } from '../lib/focus';
  import { hospitalBedFor } from '../lib/hospital-capacity';
  import { reservationAffectsCapacity } from '../lib/hospital-reservations';
  import { kapaCell, kapaPatient, kapaPatientSummary, kapaRefusal, kapaReserved, kapaUrgency } from '../lib/kapa';
  import { refreshState } from '../lib/polling';
  import { createRouteCalculator, formatDistance, type RouteDistance } from '../lib/routing';
  import { app, canWrite, showNotice } from '../lib/state.svelte';
  import type { Hospital as HospitalRow } from '../lib/types';
  import EmptyState from './EmptyState.svelte';

  const vehicleId = app.hospitalAssignmentVehicleId!;
  const vehicle = $derived(app.vehicles.find((item) => item.id === vehicleId));
  const routeFromVehicle = $derived(vehicle ? createRouteCalculator(vehicle, app.routing) : null);
  const current = $derived(app.hospitalReservations.find((item) => item.vehicle_id === vehicleId && item.status === 'reserved'));
  const patient = $derived(kapaPatient(vehicle));
  let busy = $state(false);
  let errorMsg = $state('');

  function distanceFor(hospital: HospitalRow): RouteDistance | null {
    if (!vehicle) return null;
    return routeFromVehicle?.(hospital, vehicle) ?? null;
  }

  function distanceMeters(hospital: HospitalRow): number | null {
    return distanceFor(hospital)?.meters ?? null;
  }

  function distanceText(hospital: HospitalRow): string {
    return formatDistance(distanceFor(hospital)) || 'Entfernung unbekannt';
  }

  const nearestHospitalId = $derived.by(() => {
    let nearest: { id: number; distance: number } | null = null;
    for (const hospital of app.hospitals) {
      const distance = distanceMeters(hospital);
      if (distance !== null && (!nearest || distance < nearest.distance)) nearest = { id: hospital.id, distance };
    }
    return nearest?.id ?? null;
  });

  function close(): void {
    if (!busy) app.hospitalAssignmentVehicleId = null;
  }

  function reserved(hospitalId: number, bedType: 'ward' | 'icu'): number {
    return app.hospitalReservations.filter((item) =>
      item.hospital_id === hospitalId
      && item.bed_type === bedType
      && item.vehicle_id !== vehicleId
      && reservationAffectsCapacity(item, app.vehicles),
    ).length;
  }

  function free(hospital: HospitalRow, bedType: 'ward' | 'icu'): number {
    const reported = bedType === 'icu' ? Number(hospital.icu_available) : Number(hospital.ward_available);
    return reported - reserved(hospital.id, bedType);
  }

  function bookable(hospital: HospitalRow, bedType: 'ward' | 'icu'): 'ward' | 'icu' | null {
    return hospitalBedFor(bedType, free(hospital, 'ward'), free(hospital, 'icu'));
  }

  function bedText(hospital: HospitalRow, bedType: 'ward' | 'icu'): string {
    const booked = bookable(hospital, bedType);
    return booked && booked !== bedType ? 'auf Intensiv' : `${Math.max(0, free(hospital, bedType))} frei`;
  }

  function refusal(hospital: HospitalRow): string | null {
    return kapaRefusal(hospital, patient?.area ?? null);
  }

  function areaCell(hospital: HospitalRow) {
    const area = patient?.area;
    return area ? kapaCell(hospital, area, kapaReserved(app.hospitalReservations, app.vehicles, hospital.id, area, vehicleId)) : null;
  }

  function areaText(cell: NonNullable<ReturnType<typeof areaCell>>): string {
    if (cell.level === 'always') return 'nimmt immer auf';
    if (cell.level === 'none') return 'nicht vorhanden';
    return `${Math.max(0, cell.free)} von ${cell.total} frei`;
  }

  async function assign(hospital: HospitalRow, bedType: 'ward' | 'icu'): Promise<void> {
    if (busy || !bookable(hospital, bedType) || refusal(hospital)) return;
    busy = true;
    errorMsg = '';
    try {
      const result = await api<{ bed_type?: 'ward' | 'icu' }>('hospital_reservation_set', { vehicle_id: vehicleId, hospital_id: hospital.id, bed_type: bedType });
      await refreshState();
      const onIcu = result?.bed_type === 'icu' && bedType === 'ward' ? ' (Intensiv)' : '';
      showNotice(`${vehicle?.name || vehicle?.game_vehicle_id} für ${hospital.name || 'Klinik'} vorgemerkt${onIcu}`);
      app.hospitalAssignmentVehicleId = null;
    } catch (error) {
      errorMsg = (error as Error).message;
    } finally {
      busy = false;
    }
  }

  async function clear(): Promise<void> {
    if (busy) return;
    busy = true;
    errorMsg = '';
    try {
      await api('hospital_reservation_clear', { vehicle_id: vehicleId });
      await refreshState();
      showNotice('Klinikvormerkung aufgehoben');
      app.hospitalAssignmentVehicleId = null;
    } catch (error) {
      errorMsg = (error as Error).message;
    } finally {
      busy = false;
    }
  }
</script>

<div class="backdrop" role="presentation" onclick={(event) => event.target === event.currentTarget && close()} onkeydown={(event) => event.key === 'Escape' && close()} use:focusTrap={{ initial: '[data-autofocus]' }} tabindex="-1">
  <div class="dialog" role="dialog" aria-modal="true" aria-labelledby="hospital-assignment-title">
    <header>
      <FaIcon icon={Hospital} size={16} />
      <div>
        <h3 id="hospital-assignment-title">{current ? 'Klinikzuweisung ändern' : 'Klinik zuweisen'}</h3>
        <span>{vehicle?.name || vehicle?.game_vehicle_id || 'Fahrzeug'}</span>
      </div>
      <button class="ghost" data-autofocus data-tooltip="Schließen" aria-label="Schließen" disabled={busy} onclick={close}><FaIcon icon={X} size={16} /></button>
    </header>

    <div class="body">
      {#if patient}
        <div class="patient urgency-{kapaUrgency(patient.code)}">{kapaPatientSummary(patient)}</div>
      {/if}
      <p>
        {#if current}
          Aktuell: {current.hospital_name || 'Klinik'} · {current.bed_type === 'icu' ? 'Intensiv' : 'Normal'}. Eine andere Auswahl ersetzt diese Zuweisung.
        {:else}
          Die Auswahl reserviert rechnerisch einen Platz, bis EM4 die neue Bettenzahl nach der Ankunft bestätigt.
        {/if}
      </p>
      <div class="hospital-list">
        <div class="hospital-list-head"><span>Klinik</span><span>Normal</span><span>Intensiv</span></div>
        {#each app.hospitals as hospital (hospital.id)}
          {@const cell = areaCell(hospital)}
          {@const reason = refusal(hospital)}
          <div class="hospital-row" class:refused={reason}>
            <div class="hospital-name">
              <strong>
                {#if cell}<span class="kapa-dot {cell.level}" aria-label={areaText(cell)} data-tooltip={areaText(cell)}></span>{/if}
                {hospital.name || 'Krankenhaus'}
              </strong>
              <span class:nearest={hospital.id === nearestHospitalId}>{distanceText(hospital)}</span>
              {#if hospital.id === nearestHospitalId}<small>Am nächsten</small>{/if}
              {#if reason}<span class="refusal">{reason}</span>{/if}
            </div>
            <button
              class:active={current?.hospital_id === hospital.id && current?.bed_type === 'ward'}
              class:switch={bookable(hospital, 'ward') === 'icu'}
              disabled={busy || !canWrite() || !bookable(hospital, 'ward') || !!reason}
              onclick={() => void assign(hospital, 'ward')}
            >
              {#if current?.hospital_id === hospital.id && current?.bed_type === 'ward'}<FaIcon icon={Check} size={14} />{:else}<FaIcon icon={Bed} size={14} />{/if}
              <span class="bed-label">Normal</span><span>{bedText(hospital, 'ward')}</span>
            </button>
            <button
              class:active={current?.hospital_id === hospital.id && current?.bed_type === 'icu'}
              disabled={busy || !canWrite() || !bookable(hospital, 'icu') || !!reason}
              onclick={() => void assign(hospital, 'icu')}
            >
              {#if current?.hospital_id === hospital.id && current?.bed_type === 'icu'}<FaIcon icon={Check} size={14} />{:else}<FaIcon icon={ShieldPlus} size={14} />{/if}
              <span class="bed-label">Intensiv</span><span>{bedText(hospital, 'icu')}</span>
            </button>
          </div>
        {/each}
        {#if !app.hospitals.length}<EmptyState title="Keine Kliniken gemeldet" description="Sobald EM4 Kliniken übermittelt, können hier Plätze reserviert werden." />{/if}
      </div>
      {#if errorMsg}<div class="error" role="alert">{errorMsg}</div>{/if}
    </div>

    <footer>
      {#if current}
        <button class="danger" disabled={busy || !canWrite()} onclick={() => void clear()}>Zuweisung aufheben</button>
      {/if}
      <span></span>
      <button disabled={busy} onclick={close}>Abbrechen</button>
    </footer>
  </div>
</div>

<style>
  .backdrop { position: fixed; inset: 0; z-index: 80; display: grid; place-items: center; padding: 18px; background: rgba(4, 6, 10, 0.6); }
  .dialog { width: min(680px, 96vw); max-height: min(760px, 92vh); display: flex; flex-direction: column; overflow: hidden; background: var(--panel); border: 1px solid var(--border-strong); border-radius: var(--radius); box-shadow: var(--shadow); }
  header { display: flex; align-items: center; gap: 9px; padding: 11px 14px; border-bottom: 1px solid var(--border); background: var(--panel-header); color: var(--accent); }
  header div { flex: 1; min-width: 0; }
  h3 { margin: 0; color: var(--text); font-size: 14px; }
  header span { color: var(--text-dim); font-size: 11px; }
  .body { padding: 14px; overflow: auto; }
  p { margin: 0 0 12px; color: var(--text-dim); font-size: 12px; }
  .hospital-list { border: 1px solid var(--border); }
  .hospital-list-head { position: sticky; top: -14px; z-index: 1; display: grid; grid-template-columns: minmax(140px, 1fr) 150px 150px; gap: 7px; padding: 6px 8px; border-bottom: 1px solid var(--border-strong); background: var(--panel-header); color: var(--text-dim); font-size: 10px; font-weight: 600; }
  .hospital-row { display: grid; grid-template-columns: minmax(140px, 1fr) 150px 150px; gap: 7px; align-items: center; padding: 8px; border-bottom: 1px solid var(--border); }
  .hospital-row:last-child { border-bottom: 0; }
  .hospital-name { display: flex; flex-direction: column; min-width: 0; }
  .hospital-name strong { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13px; }
  .hospital-name span { flex: 0 0 auto; color: var(--text-dim); font-size: 11px; font-weight: 400; }
  .hospital-name span.nearest { color: var(--good-text); font-weight: 700; }
  .hospital-name small { color: var(--good-text); font-size: 9px; }
  .hospital-row button { justify-content: flex-start; font-size: 12px; }
  .hospital-row button span:last-child { margin-left: auto; color: var(--text-dim); font-size: 10px; }
  .hospital-row button .bed-label { color: inherit; font-size: 11px; }
  .hospital-row button.switch span:last-child { color: var(--danger-text); }
  .hospital-row button.active { border-color: var(--selection); background: var(--accent-soft); }
  .patient { margin: 0 0 10px; padding: 8px 10px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--bg-raised); color: var(--text); font-size: 13px; font-weight: 600; }
  .patient.urgency-1 { border-left: 4px solid var(--danger); }
  .patient.urgency-2 { border-left: 4px solid var(--hospital-capacity-low); }
  .patient.urgency-3 { border-left: 4px solid var(--good); }
  .kapa-dot { display: inline-block; width: 9px; height: 9px; margin-right: 5px; border-radius: 50%; vertical-align: 1px; }
  .kapa-dot.ok { background: var(--good); }
  .kapa-dot.low { background: var(--hospital-capacity-low); }
  .kapa-dot.full { background: var(--danger); }
  .kapa-dot.always { background: var(--status-5-border); }
  .kapa-dot.none { border: 1px dashed var(--border-strong); }
  .hospital-row.refused .hospital-name strong { color: var(--text-dim); }
  .hospital-name .refusal { color: var(--danger-text); font-weight: 600; }
  .error { margin-top: 10px; padding: 8px 10px; border-left: 3px solid var(--danger); background: rgba(255, 82, 82, 0.08); color: var(--danger); font-size: 12px; }
  footer { display: flex; gap: 8px; padding: 10px 14px; border-top: 1px solid var(--border); }
  footer span { flex: 1; }
  .danger { color: var(--danger); }
  @media (max-width: 620px) { .hospital-list-head { display: none; } .hospital-row { grid-template-columns: 1fr 1fr; } .hospital-name { grid-column: 1 / -1; } }
</style>
