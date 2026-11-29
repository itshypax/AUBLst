import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/svelte';
import { tick } from 'svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { app, resetSessionData } from '../lib/state.svelte';
import CurrentEventPanel from './CurrentEventPanel.svelte';

const mocks = vi.hoisted(() => ({ api: vi.fn(), refreshState: vi.fn() }));
vi.mock('../lib/api', () => ({ api: mocks.api }));
vi.mock('../lib/polling', () => ({ refreshState: mocks.refreshState }));

beforeEach(() => {
  resetSessionData();
  app.sessionToken = 'demo';
  app.stateHealthy = true;
  app.lastSuccessfulSync = Date.now();
  const event = {
    id: 1030,
    game_event_id: '30',
    name: 'Verkehrsunfall',
    x: 100,
    y: 200,
    status: 'active' as const,
    created_by: 'game' as const,
  };
  app.events = [event];
  app.assignEvent = event;
  app.vehicles = [
    {
      id: 4,
      game_vehicle_id: '4_RTW_B',
      name: '4-RTW-B',
      type: 'RTW',
      modes: null,
      x: 0,
      y: 0,
      status: 5,
      assigned_player_id: null,
    },
  ];
  app.assignments = [{ event_id: 1030, vehicle_id: 4 }];
  app.logs = [
    {
      id: 21,
      type: 'vehicle',
      entity_id: '4_RTW_B',
      event_id: 1030,
      message: 'Sprechwunsch',
      long_message: 'Rettung Auenburg 4-RTW-B mit Sprechwunsch',
      state: 'active',
      created_at: '2026-08-11 20:00:00',
      updated_at: '2026-08-11 20:00:00',
    },
  ];
  mocks.api.mockReset().mockResolvedValue({ feedback: [] });
  mocks.refreshState.mockReset().mockResolvedValue(undefined);
});

afterEach(() => cleanup());

describe('Aktueller Einsatz', () => {
  it('setzt den zuständigen Spieler und zeigt den gesetzten an', async () => {
    app.players = [
      { id: 2, player_id: 'uid-2', name: 'Lena' },
      { id: 3, player_id: 'uid-3', name: 'Tim' },
    ];
    const event = { ...app.assignEvent!, assigned_player_id: 3 };
    app.events = [event];
    app.assignEvent = event;

    const { container } = render(CurrentEventPanel);

    const select = container.querySelector<HTMLSelectElement>('.incident-player select')!;
    expect(select.value).toBe('3');

    await fireEvent.change(select, { target: { value: '2' } });

    await waitFor(() =>
      expect(mocks.api).toHaveBeenCalledWith('events_set_player', { event_id: 1030, player_id: 2 }),
    );
  });


  it('zeigt das Stichwort im Titel und die Spielmeldung klein darunter', () => {
    const event = { ...app.assignEvent!, keyword: 'B3 Gebäudebrand' };
    app.assignEvent = event;
    app.events = [event];

    const { container } = render(CurrentEventPanel);

    expect(container.querySelector('.event-title strong')?.textContent).toBe('B3 Gebäudebrand');
    expect(container.querySelector('.event-title .game-title')?.textContent).toBe(app.assignEvent.name);
  });

  it('zeigt Position und Zeit gemeinsam links vom Alarmieren-Button', () => {
    const timedEvent = { ...app.assignEvent!, created_at: '2026-08-15 18:36:42' };
    app.assignEvent = timedEvent;
    app.events = [timedEvent];

    const { container } = render(CurrentEventPanel);

    const meta = screen.getByText('Position 100.0, 200.0').closest('.event-meta');
    expect(meta?.textContent).toContain('18:36:42');
    expect(container.querySelector('.event-summary')?.children).toHaveLength(3);
    expect(container.querySelector('.event-summary')?.lastElementChild).toBe(
      screen.getByRole('button', { name: 'Alarmieren' }),
    );
  });

  it('zeigt ohne Suchtext alle verfügbaren Fahrzeuge im Dropdown', async () => {
    app.assignments = [];
    app.vehicles = Array.from({ length: 12 }, (_, index) => ({
      id: index + 1,
      game_vehicle_id: `${index + 1}_HLF_1`,
      name: `${index + 1}-HLF-1`,
      type: '200',
      modes: null,
      x: 0,
      y: 0,
      status: 2,
      assigned_player_id: null,
    }));
    render(CurrentEventPanel);

    await fireEvent.focus(screen.getByPlaceholderText('Fahrzeug suchen …'));

    expect(screen.getAllByText(/^\d+-HLF-1$/)).toHaveLength(12);
  });

  it('schließt die Fahrzeugauswahl bei einem Klick außerhalb', async () => {
    app.assignments = [];
    app.vehicles = [{ ...app.vehicles[0], status: 2 }];
    render(CurrentEventPanel);

    await fireEvent.focus(screen.getByPlaceholderText('Fahrzeug suchen …'));
    expect(screen.getByRole('button', { name: '4-RTW-B' })).toBeTruthy();

    await fireEvent.pointerDown(screen.getByRole('heading', { name: 'Aktueller Einsatz' }));

    expect(screen.queryByRole('button', { name: '4-RTW-B' })).toBeNull();
  });

  it('zeigt Entfernungen, aber weder Aktionsobjekte noch Status für versteckte Einheiten', async () => {
    app.assignments = [];
    app.vehicles = [
      {
        id: 1,
        game_vehicle_id: '1_HLF_1',
        name: '1-HLF-1',
        type: '200',
        modes: null,
        x: 0,
        y: 0,
        status: 2,
        assigned_player_id: null,
      },
      {
        id: 2,
        game_vehicle_id: 'JA',
        name: 'Jaeger',
        type: 'None',
        modes: null,
        x: -1000000,
        y: -1000000,
        status: 2,
        assigned_player_id: null,
      },
      {
        id: 3,
        game_vehicle_id: 'FS_LST_1',
        name: 'AuenPort',
        type: 'None',
        modes: 'Schiffsverkehr sperren',
        x: -1000000,
        y: -1000000,
        status: 2,
        assigned_player_id: null,
      },
      {
        id: 4,
        game_vehicle_id: 'FS_LST_2',
        name: 'SWA Bahn',
        type: 'None',
        modes: 'Tramverkehr einstellen',
        x: -1000000,
        y: -1000000,
        status: 2,
        assigned_player_id: null,
      },
    ];
    render(CurrentEventPanel);

    await fireEvent.focus(screen.getByPlaceholderText('Fahrzeug suchen …'));

    expect(screen.getByText('22 m')).toBeTruthy();
    expect(screen.queryByText('AuenPort')).toBeNull();
    expect(screen.queryByText('SWA Bahn')).toBeNull();
    expect(screen.queryByText('None')).toBeNull();
    expect(screen.getByRole('button', { name: 'Jaeger' }).querySelector('.status-badge')).toBeNull();
  });

  it('zeigt Sprechwünsche im Verlauf ohne eigene Aktion', () => {
    render(CurrentEventPanel);

    expect(screen.getByText('Rettung Auenburg 4-RTW-B mit Sprechwunsch')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /Sprechwunsch .* abarbeiten/ })).toBeNull();
  });

  it('trennt Leitstellenrückmeldungen von manuellen und automatischen EL-Wechseln', async () => {
    mocks.api.mockImplementation(async (action: string) => {
      if (action !== 'events_get_feedback') return {};
      return {
        feedback: [
          { id: 1, event_id: 1030, content: 'DLK Rettung benötigt', created_at: '2026-08-28 23:49:00' },
          {
            id: 2,
            event_id: 1030,
            content: 'Einsatzleiter FW gewechselt: 1-HLF-1 → 1-ELW-1',
            created_at: '2026-08-28 23:48:00',
          },
          {
            id: 3,
            event_id: 1030,
            content: 'Einsatzleiter RD automatisch bestimmt: 4-RTW-A',
            created_at: '2026-08-28 23:47:00',
          },
        ],
      };
    });

    render(CurrentEventPanel);

    const controlRoomNote = await screen.findByText('DLK Rettung benötigt');
    const manualLeaderChange = screen.getByText('Einsatzleiter FW gewechselt: 1-HLF-1 → 1-ELW-1');
    const automaticLeaderChange = screen.getByText('Einsatzleiter RD automatisch bestimmt: 4-RTW-A');
    expect(controlRoomNote.closest('.timeline-row')?.classList.contains('feedback')).toBe(true);
    expect(controlRoomNote.closest('.timeline-row')?.textContent).toContain('Leitstelle');
    expect(manualLeaderChange.closest('.timeline-row')?.classList.contains('command')).toBe(true);
    expect(manualLeaderChange.closest('.timeline-row')?.textContent).toContain('Einsatzleitung');
    expect(automaticLeaderChange.closest('.timeline-row')?.classList.contains('system')).toBe(true);
    expect(automaticLeaderChange.closest('.timeline-row')?.textContent).toContain('System');
  });

  it('zeigt Vormerkungen ohne separate Dispositionsspalte', () => {
    app.assignments = [];
    app.vehicles = [{ ...app.vehicles[0], status: 2 }];
    app.dispatchVehicleIds = [4];

    const { container } = render(CurrentEventPanel);

    expect(screen.queryByText('Disposition')).toBeNull();
    expect(screen.queryByText('Vorgemerkt')).toBeNull();
    expect(screen.queryByText('Alarmiert')).toBeNull();
    expect(screen.getByRole('button', { name: '4-RTW-B entfernen' })).toBeTruthy();
    expect(container.querySelector('.vehicle-row.staged')).not.toBeNull();
  });

  it('zeigt beide Einsatzleiter ausgeschrieben unter den Einsatzdaten', () => {
    app.vehicles = [
      {
        id: 1,
        game_vehicle_id: '1_HLF_1',
        name: '1-HLF-1',
        type: 'HLF',
        modes: null,
        x: 0,
        y: 0,
        status: 3,
        assigned_player_id: null,
      },
      {
        id: 2,
        game_vehicle_id: '1_RTW_A',
        name: '1-RTW-A',
        type: 'RTW',
        modes: null,
        x: 0,
        y: 0,
        status: 4,
        assigned_player_id: null,
      },
    ];
    app.assignments = [
      { event_id: 1030, vehicle_id: 1, leader_role: 'fire' },
      { event_id: 1030, vehicle_id: 2, leader_role: 'medical' },
    ];
    const { container } = render(CurrentEventPanel);

    const command = screen.getByLabelText('Einsatzleitung');
    expect(command.textContent).toContain('Einsatzleiter FW1-HLF-1');
    expect(command.textContent).toContain('Einsatzleiter RD1-RTW-A');
    expect(command.querySelector('.leader-dot.fire')).toBeTruthy();
    expect(command.querySelector('.leader-dot.rescue')).toBeTruthy();
    const rows = Array.from(container.querySelectorAll<HTMLElement>('.vehicle-row.assigned'));
    const fireBadge = rows.find((row) => row.textContent?.includes('1-HLF-1'))?.querySelector('.leader-badge');
    const rescueBadge = rows.find((row) => row.textContent?.includes('1-RTW-A'))?.querySelector('.leader-badge');
    expect(fireBadge?.textContent).toContain('EL-FW');
    expect(fireBadge?.querySelector('.leader-dot.fire')).toBeTruthy();
    expect(fireBadge?.parentElement?.lastElementChild).toBe(fireBadge);
    expect(rescueBadge?.textContent).toContain('EL-RD');
    expect(rescueBadge?.querySelector('.leader-dot.rescue')).toBeTruthy();
    expect(container.querySelector('.leader-toggle')).toBeNull();
  });

  it('merkt Polizei, Bestatter und Abschlepper über die Schnellwahl vor', async () => {
    app.logs = [];
    app.assignments = [];
    app.vehicles = [
      {
        id: 31,
        game_vehicle_id: 'ASF',
        name: 'Abschleppwagen',
        type: 'ASF',
        modes: '1,2,3,4,Masterlift,Tieflader',
        x: -1000000,
        y: -1000000,
        status: 6,
        assigned_player_id: null,
      },
      {
        id: 32,
        game_vehicle_id: 'FuSTW',
        name: 'Streifenwagen',
        type: 'FUSTW',
        modes: '1,2,3',
        x: -1000000,
        y: -1000000,
        status: 0,
        assigned_player_id: null,
      },
      {
        id: 33,
        game_vehicle_id: 'BSW',
        name: 'Bestatter',
        type: 'BSW',
        modes: '1,2,3,4',
        x: -1000000,
        y: -1000000,
        status: 2,
        assigned_player_id: null,
      },
    ];
    render(CurrentEventPanel);

    expect(screen.queryByText(/Oder in der Fahrzeugübersicht/)).toBeNull();
    await fireEvent.click(screen.getByRole('button', { name: 'Streifenwagen vormerken' }));
    await fireEvent.click(screen.getByRole('button', { name: 'Bestatter vormerken' }));
    await fireEvent.click(screen.getByRole('button', { name: 'Abschleppwagen vormerken' }));

    expect(app.dispatchVehicleIds).toEqual([32, 33, 31]);
    expect(
      screen.getByRole('button', { name: 'Streifenwagen aus Vormerkung entfernen' }).getAttribute('aria-pressed'),
    ).toBe('true');

    await fireEvent.click(screen.getByRole('button', { name: 'Bestatter aus Vormerkung entfernen' }));
    expect(app.dispatchVehicleIds).toEqual([32, 31]);
  });

  it('zeigt ein wieder alarmierbares Einsatzfahrzeug als frühere Beteiligung und merkt es per Klick erneut vor', async () => {
    app.vehicles = [{ ...app.vehicles[0], status: 1 }];

    const { container } = render(CurrentEventPanel);

    const previousRow = container.querySelector('.vehicle-row.assigned.previous');
    expect(previousRow).not.toBeNull();
    expect(previousRow?.querySelector('.status-badge')).toBeNull();

    await fireEvent.click(screen.getByRole('button', { name: '4-RTW-B erneut vormerken' }));

    expect(app.dispatchVehicleIds).toEqual([4]);
    expect(container.querySelector('.vehicle-row.assigned.previous')).toBeNull();
    expect(container.querySelector('.vehicle-row.staged')).not.toBeNull();
    expect(screen.getByRole('button', { name: '4-RTW-B entfernen' })).toBeTruthy();
  });

  it('zeigt ein frisch alarmiertes Fahrzeug während der Spielübernahme normal mit seinem letzten Status', async () => {
    app.assignments = [];
    app.vehicles = [{ ...app.vehicles[0], status: 2 }];
    app.dispatchVehicleIds = [4];
    mocks.api.mockImplementation(async (action: string) => {
      if (action === 'state') return { vehicles: app.vehicles };
      if (action === 'events_get_feedback') return { feedback: [] };
      return {};
    });
    mocks.refreshState.mockImplementation(async () => {
      app.assignments = [{ event_id: 1030, vehicle_id: 4 }];
    });

    const { container } = render(CurrentEventPanel);
    await fireEvent.click(screen.getByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(container.querySelector('.vehicle-row.assigned')).not.toBeNull());
    const assignedRow = container.querySelector('.vehicle-row.assigned');
    expect(assignedRow?.classList.contains('previous')).toBe(false);
    expect(assignedRow?.querySelector('.status-badge')?.textContent).toContain('2');
    expect(screen.queryByRole('button', { name: '4-RTW-B erneut vormerken' })).toBeNull();

    app.vehicles = [{ ...app.vehicles[0], status: 3 }];
    await waitFor(() => expect(assignedRow?.querySelector('.status-badge')?.textContent).toContain('3'));
    app.vehicles = [{ ...app.vehicles[0], status: 1 }];
    await waitFor(() => expect(container.querySelector('.vehicle-row.assigned.previous')).not.toBeNull());
  });

  it('öffnet für ein aktives Einsatzfahrzeug das gemeinsame Fahrzeugmenü', async () => {
    const { container } = render(CurrentEventPanel);
    const row = container.querySelector('.vehicle-row.assigned');
    expect(row).not.toBeNull();

    await fireEvent.contextMenu(row!, { clientX: 140, clientY: 85 });

    expect(app.contextMenu).toEqual({ vehicleId: 4, eventId: 1030, x: 140, y: 85 });
  });

  it('öffnet für eine frühere kursive Beteiligung kein Fahrzeugmenü', async () => {
    app.vehicles = [{ ...app.vehicles[0], status: 1 }];
    const { container } = render(CurrentEventPanel);
    const row = container.querySelector('.vehicle-row.assigned.previous');
    expect(row).not.toBeNull();

    await fireEvent.contextMenu(row!, { clientX: 140, clientY: 85 });

    expect(app.contextMenu).toBeNull();
  });

  it('zeigt den alarmierten Dropdown-Wert in Klammern hinter dem Fahrzeug', () => {
    app.vehicles = [
      {
        id: 41,
        game_vehicle_id: '1_WLF_1',
        name: '1-WLF-1',
        type: 'WLF',
        modes: 'AB-Rüst,AB-Atemschutz',
        x: 0,
        y: 0,
        status: 4,
        assigned_player_id: null,
      },
    ];
    app.assignments = [{ event_id: 1030, vehicle_id: 41, alarm_modes: ['AB-Rüst'] }];

    const { container } = render(CurrentEventPanel);

    expect(container.querySelector('.vehicle-row.assigned')?.textContent).toContain('1-WLF-1 (AB-Rüst)');
  });

  it('zeigt das Klinikziel eines zugeordneten RTW unter dem Fahrzeugnamen', () => {
    app.vehicles = [{ ...app.vehicles[0], status: 4 }];
    app.hospitalReservations = [
      {
        id: 11,
        vehicle_id: 4,
        hospital_id: 2,
        bed_type: 'ward',
        status: 'reserved',
        created_at: '2026-08-16 20:00:00',
        updated_at: '2026-08-16 20:00:00',
        arrived_at: null,
        game_vehicle_id: '4_RTW_B',
        vehicle_name: '4-RTW-B',
        hospital_name: 'Uniklinik',
      },
    ];

    const { container } = render(CurrentEventPanel);

    const destination = screen.getByText('→ Uniklinik');
    expect(destination.classList.contains('destination')).toBe(true);
    expect(container.querySelector('.vehicle-row.assigned')?.getAttribute('aria-label')).toBe(
      '4-RTW-B, Ziel Uniklinik',
    );
  });

  it('zeigt getrennte Alarmierungen derselben Einheit einzeln an', () => {
    app.logs = [];
    app.vehicles = [
      {
        id: 42,
        game_vehicle_id: 'ASF',
        name: 'Abschleppwagen',
        type: 'ASF',
        modes: '1,2,3,4,Masterlift,Tieflader',
        x: -1000000,
        y: -1000000,
        status: 2,
        assigned_player_id: null,
      },
    ];
    app.assignments = [{ event_id: 1030, vehicle_id: 42, alarm_modes: ['1', '2'] }];

    const { container } = render(CurrentEventPanel);

    expect(container.querySelector('.vehicle-row.assigned')?.textContent).toContain('Abschleppwagen (1) (2)');
  });

  it('zeigt nicht getrackte Einheiten normal und alarmiert sie nur über Schnellwahl oder Suche erneut', async () => {
    app.logs = [];
    app.vehicles = [
      {
        id: 31,
        game_vehicle_id: 'ASF',
        name: 'Abschleppwagen',
        type: 'ASF',
        modes: '1,2,3,4,Masterlift,Tieflader',
        x: -1000000,
        y: -1000000,
        status: 6,
        assigned_player_id: null,
      },
      {
        id: 32,
        game_vehicle_id: 'FuSTW',
        name: 'Streifenwagen',
        type: 'FUSTW',
        modes: '1,2,3',
        x: -1000000,
        y: -1000000,
        status: 0,
        assigned_player_id: null,
      },
      {
        id: 33,
        game_vehicle_id: 'TD',
        name: 'Stadtwerke',
        type: 'TD',
        modes: null,
        x: -1000000,
        y: -1000000,
        status: 4,
        assigned_player_id: null,
      },
    ];
    app.assignments = app.vehicles.map((vehicle) => ({ event_id: 1030, vehicle_id: vehicle.id }));

    const { container } = render(CurrentEventPanel);

    expect(container.querySelectorAll('.vehicle-row.assigned')).toHaveLength(3);
    expect(container.querySelector('.vehicle-row.assigned.previous')).toBeNull();
    expect(container.querySelector('.status-badge')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Abschleppwagen erneut vormerken' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Streifenwagen erneut vormerken' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Stadtwerke erneut vormerken' })).toBeNull();

    await fireEvent.click(screen.getByRole('button', { name: 'Abschleppwagen vormerken' }));
    await fireEvent.change(screen.getByRole('combobox', { name: 'Ausrückmodus für Abschleppwagen' }), {
      target: { value: '3' },
    });

    expect(app.dispatchVehicleIds).toEqual([31]);
    expect(container.querySelector('.vehicle-row.staged .status-badge')).toBeNull();
    expect(screen.getByRole('button', { name: 'Alarmieren (3)' })).toBeTruthy();
  });

  it('merkt eine bereits zugeordnete versteckte Einheit über die Suche erneut vor', async () => {
    app.logs = [];
    app.vehicles = [
      {
        id: 33,
        game_vehicle_id: 'TD',
        name: 'Stadtwerke',
        type: 'TD',
        modes: null,
        x: -1000000,
        y: -1000000,
        status: 4,
        assigned_player_id: null,
      },
    ];
    app.assignments = [{ event_id: 1030, vehicle_id: 33 }];
    render(CurrentEventPanel);

    const search = screen.getByPlaceholderText('Fahrzeug suchen …');
    await fireEvent.focus(search);
    await fireEvent.input(search, { target: { value: 'Stadtwerke' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Stadtwerke' }));

    expect(app.dispatchVehicleIds).toEqual([33]);
    expect(screen.getByRole('button', { name: 'Stadtwerke entfernen' })).toBeTruthy();
  });

  it('hat keinen eigenen Schließen-Knopf', () => {
    render(CurrentEventPanel);

    expect(screen.queryByRole('button', { name: 'Einsatzansicht schließen' })).toBeNull();
  });
});

describe('Stichworte', () => {
  const vehicle = (id: number, gameVehicleId: string, status: number) => ({
    id,
    game_vehicle_id: gameVehicleId,
    name: gameVehicleId.replace(/_/g, '-'),
    type: gameVehicleId.split('_')[1],
    modes: null,
    x: 0,
    y: 0,
    status,
    assigned_player_id: null,
  });

  function setEvent(extra: Record<string, unknown>): void {
    const event = { ...app.assignEvent!, ...extra };
    app.events = [event];
    app.assignEvent = event;
  }

  function stubAlarmApi(): void {
    mocks.api.mockImplementation(async (action: string) => {
      if (action === 'state') return { vehicles: app.vehicles };
      if (action === 'events_get_feedback') return { feedback: [] };
      return {};
    });
  }

  const callsTo = (action: string) =>
    mocks.api.mock.calls.filter(([name]) => name === action).map(([, body]) => body as Record<string, unknown>);

  beforeEach(() => {
    app.logs = [];
    app.assignments = [];
    app.vehicles = [vehicle(1, '1_RTW_A', 2), vehicle(2, '1_NEF_1', 1), vehicle(3, '1_DLK_1', 3)];
  });

  it('shows no keyword fields in the request without pills', async () => {
    stubAlarmApi();
    app.dispatchVehicleIds = [1];
    render(CurrentEventPanel);

    await fireEvent.click(screen.getByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(1));
    expect(callsTo('events_assign')[0]).not.toHaveProperty('keyword');
    expect(callsTo('events_assign')[0]).not.toHaveProperty('keyword_signal');
  });

  it('adds a pill from a suggestion and applies the AAO', async () => {
    render(CurrentEventPanel);

    const input = screen.getByRole('combobox', { name: 'Stichwort hinzufügen' });
    await fireEvent.focus(input);
    await fireEvent.input(input, { target: { value: 'rd2' } });
    await fireEvent.click(screen.getByRole('option', { name: 'RD2 Notfall mit NA' }));
    await fireEvent.click(screen.getByRole('button', { name: 'Vorschlag übernehmen' }));

    expect([...app.dispatchVehicleIds].sort()).toEqual([1, 2]);
  });

  it('adds a free pill on Enter', async () => {
    const { container } = render(CurrentEventPanel);

    const input = screen.getByRole('combobox', { name: 'Stichwort hinzufügen' });
    await fireEvent.input(input, { target: { value: 'Person vermisst' } });
    await fireEvent.keyDown(input, { key: 'Enter' });

    expect(container.querySelector('.pill.free')?.textContent).toContain('Person vermisst');
    expect((input as HTMLInputElement).value).toBe('');

    await fireEvent.keyDown(input, { key: 'Backspace' });
    expect(container.querySelector('.pill')).toBeNull();
  });

  it('sends keyword, text, signal and category with the alarm', async () => {
    stubAlarmApi();
    app.dispatchVehicleIds = [1];
    render(CurrentEventPanel);

    const input = screen.getByRole('combobox', { name: 'Stichwort hinzufügen' });
    await fireEvent.focus(input);
    await fireEvent.input(input, { target: { value: 'RD2' } });
    await fireEvent.keyDown(input, { key: 'ArrowDown' });
    await fireEvent.keyDown(input, { key: 'Enter' });
    await fireEvent.input(screen.getByRole('textbox', { name: 'Einsatztext' }), {
      target: { value: 'Person am Fenster' },
    });
    await fireEvent.click(screen.getByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(1));
    expect(callsTo('events_assign')[0]).toMatchObject({
      keyword: 'RD2 Notfall mit NA',
      keyword_text: 'Person am Fenster',
      keyword_signal: 1,
      keyword_category: 'medical',
    });

    const bell = screen.getByRole('button', { name: 'Sondersignal' });
    expect(bell.getAttribute('aria-pressed')).toBe('true');
    await fireEvent.click(bell);
    expect(bell.getAttribute('aria-pressed')).toBe('false');
    app.dispatchVehicleIds = [1];
    await fireEvent.click(await screen.findByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(2));
    expect(callsTo('events_assign')[1]).toMatchObject({ keyword: 'RD2 Notfall mit NA', keyword_signal: 0 });
  });

  it('escalates a pill', async () => {
    setEvent({ keyword: 'B3 Gebäudebrand' });
    const { container } = render(CurrentEventPanel);

    await fireEvent.click(screen.getByRole('button', { name: 'Erhöhen auf B4 Gebäudebrand MiG' }));

    const pills = Array.from(container.querySelectorAll('.pill'));
    expect(pills).toHaveLength(1);
    expect(pills[0].textContent).toContain('B4 Gebäudebrand MiG');
    expect(pills[0].classList.contains('fire')).toBe(true);
  });

  it('restores pills from the event and saves without alarm', async () => {
    setEvent({ keyword: 'B3 Gebäudebrand + Person vermisst', keyword_text: 'Rauch', keyword_signal: 1 });
    const { container } = render(CurrentEventPanel);

    expect(container.querySelectorAll('.pill')).toHaveLength(2);
    expect(container.querySelector('.pill.free')?.textContent).toContain('Person vermisst');
    expect(screen.queryByRole('button', { name: 'Stichwort speichern' })).toBeNull();

    await fireEvent.click(screen.getAllByRole('button', { name: 'Stichwort entfernen' })[1]);
    await fireEvent.click(screen.getByRole('button', { name: 'Stichwort speichern' }));

    await waitFor(() =>
      expect(mocks.api).toHaveBeenCalledWith('events_set_keyword', {
        event_id: 1030,
        keyword: 'B3 Gebäudebrand',
        keyword_text: 'Rauch',
        keyword_signal: 1,
        keyword_category: 'fire',
      }),
    );
    expect(mocks.refreshState).toHaveBeenCalled();
    expect(callsTo('events_assign')).toHaveLength(0);
  });

  it('takes server keywords while untouched and keeps local edits across polls', async () => {
    setEvent({ keyword: 'B3 Gebäudebrand' });
    const { container } = render(CurrentEventPanel);
    const pillNames = () => Array.from(container.querySelectorAll('.pill-name')).map((el) => el.textContent);

    app.events = [{ ...app.events[0], keyword: 'RD1 Notfall' }];
    await waitFor(() => expect(pillNames()).toEqual(['RD1 Notfall']));

    await fireEvent.click(screen.getByRole('button', { name: 'Stichwort entfernen' }));
    const input = screen.getByRole('combobox', { name: 'Stichwort hinzufügen' }) as HTMLInputElement;
    await fireEvent.input(input, { target: { value: 'Person' } });
    app.events = [{ ...app.events[0], keyword: 'B3 Gebäudebrand' }];
    await tick();

    expect(screen.getByRole('button', { name: 'Stichwort speichern' })).toBeTruthy();
    expect(pillNames()).toEqual([]);
    expect(input.value).toBe('Person');
  });

  it('blocks text over the byte limit', async () => {
    app.dispatchVehicleIds = [1];
    const { container } = render(CurrentEventPanel);

    // 60 characters, but the umlaut becomes "ue" for the game.
    await fireEvent.input(screen.getByRole('textbox', { name: 'Einsatztext' }), {
      target: { value: `ü${'a'.repeat(59)}` },
    });

    expect(container.querySelector('.remaining.over')?.textContent).toBe('-1');
    expect((screen.getByRole('button', { name: 'Alarmieren (1)' }) as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('button', { name: 'Stichwort speichern' }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('blocks keywords over the byte limit', async () => {
    app.dispatchVehicleIds = [1];
    const { container } = render(CurrentEventPanel);

    const input = screen.getByRole('combobox', { name: 'Stichwort hinzufügen' });
    await fireEvent.input(input, { target: { value: `Brand ${'x'.repeat(29)}` } });
    await fireEvent.keyDown(input, { key: 'Enter' });
    await fireEvent.input(input, { target: { value: 'Öl' } });
    await fireEvent.keyDown(input, { key: 'Enter' });

    // "Brand xxx… + Oel" is 41 bytes after conversion.
    expect(container.querySelector('.remaining.over')?.textContent).toBe('-1');
    expect((screen.getByRole('button', { name: 'Alarmieren (1)' }) as HTMLButtonElement).disabled).toBe(true);
    expect((screen.getByRole('button', { name: 'Stichwort speichern' }) as HTMLButtonElement).disabled).toBe(true);
  });

  it('sends the bell again once it is back on after an alarm without signal', async () => {
    stubAlarmApi();
    app.dispatchVehicleIds = [1];
    render(CurrentEventPanel);

    const bell = screen.getByRole('button', { name: 'Sondersignal' });
    await fireEvent.click(bell);
    await fireEvent.click(screen.getByRole('button', { name: 'Alarmieren (1)' }));
    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(1));
    expect(callsTo('events_assign')[0]).toMatchObject({ keyword_signal: 0 });

    setEvent({ keyword_signal: 0 });
    await tick();
    await fireEvent.click(bell);
    app.dispatchVehicleIds = [1];
    await fireEvent.click(await screen.findByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(2));
    expect(callsTo('events_assign')[1]).toMatchObject({ keyword_signal: 1 });
  });

  it('keeps the saved category when the local AAO does not know the keyword', async () => {
    stubAlarmApi();
    setEvent({ keyword: 'X', keyword_category: 'fire' });
    app.dispatchVehicleIds = [1];
    render(CurrentEventPanel);

    await fireEvent.click(screen.getByRole('button', { name: 'Alarmieren (1)' }));

    await waitFor(() => expect(callsTo('events_assign')).toHaveLength(1));
    expect(callsTo('events_assign')[0]).toMatchObject({ keyword: 'X', keyword_category: 'fire' });
  });

  it('is not dirty after saving text with double spaces', async () => {
    render(CurrentEventPanel);

    await fireEvent.input(screen.getByRole('textbox', { name: 'Einsatztext' }), { target: { value: ' a  b ' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Stichwort speichern' }));
    await waitFor(() => expect(callsTo('events_set_keyword')[0]).toMatchObject({ keyword_text: 'a b' }));
    setEvent({ keyword_text: 'a b' });
    await tick();

    expect(screen.queryByRole('button', { name: 'Stichwort speichern' })).toBeNull();
  });

  it('names what was not free', async () => {
    setEvent({ keyword: 'B3 Gebäudebrand' });
    render(CurrentEventPanel);

    await fireEvent.click(screen.getByRole('button', { name: 'Vorschlag übernehmen' }));

    expect(screen.getByText(/DLK: 1 nicht frei/).getAttribute('role')).toBe('status');
    expect(app.dispatchVehicleIds).toEqual([1]);
  });
});
