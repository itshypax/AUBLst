import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/svelte';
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


  it('zeigt Position und Zeit gemeinsam links vom Alarmieren-Button', () => {
    const timedEvent = { ...app.assignEvent!, created_at: '2026-08-15 18:36:42' };
    app.assignEvent = timedEvent;
    app.events = [timedEvent];

    const { container } = render(CurrentEventPanel);

    const meta = screen.getByText('Position 100.0, 200.0').closest('.event-meta');
    expect(meta?.textContent).toContain('18:36:42');
    expect(container.querySelector('.event-summary')?.children).toHaveLength(4);
    expect(container.querySelector('.event-summary')?.lastElementChild).toBe(
      screen.getByRole('button', { name: 'Alarmieren' }),
    );
  });

  describe('Sondersignal', () => {
    beforeEach(() => {
      app.assignments = [];
      app.vehicles = [{ ...app.vehicles[0], status: 2 }];
      app.dispatchVehicleIds = [4];
      mocks.api.mockImplementation(async (action: string) => {
        if (action === 'state') return { vehicles: app.vehicles };
        return { feedback: [] };
      });
    });

    const bell = () => screen.getByRole('button', { name: 'Sondersignal' });
    const assignPayloads = () =>
      mocks.api.mock.calls.filter(([action]) => action === 'events_assign').map(([, payload]) => payload);

    it('steht neben Alarmieren und ist zu Beginn an', () => {
      render(CurrentEventPanel);

      expect(bell().getAttribute('aria-pressed')).toBe('true');
      expect(bell().dataset.tooltip).toBe('Mit Sondersignal');
      expect(bell().nextElementSibling).toBe(screen.getByRole('button', { name: /^Alarmieren/ }));
    });

    it('schickt ohne Glocke signal 0 und bleibt für den Einsatz aus', async () => {
      render(CurrentEventPanel);

      await fireEvent.click(bell());
      expect(bell().getAttribute('aria-pressed')).toBe('false');
      expect(bell().dataset.tooltip).toBe('Ohne Sondersignal');
      await fireEvent.click(screen.getByRole('button', { name: /^Alarmieren/ }));

      await waitFor(() => expect(assignPayloads()).toHaveLength(1));
      expect(assignPayloads()[0]).toMatchObject({ event_id: 1030, vehicle_ids: [4], signal: 0 });
      expect(bell().getAttribute('aria-pressed')).toBe('false');
    });

    it('schickt mit Glocke kein signal', async () => {
      render(CurrentEventPanel);

      await fireEvent.click(screen.getByRole('button', { name: /^Alarmieren/ }));

      await waitFor(() => expect(assignPayloads()).toHaveLength(1));
      expect(assignPayloads()[0]).not.toHaveProperty('signal');
    });

    it('merkt sich die Glocke je Einsatz', async () => {
      render(CurrentEventPanel);
      await fireEvent.click(bell());
      expect(bell().getAttribute('aria-pressed')).toBe('false');

      const other = { ...app.assignEvent!, id: 1031, game_event_id: '31', name: 'Brand' };
      const first = app.assignEvent!;
      app.events = [...app.events, other];
      app.assignEvent = other;

      await waitFor(() => expect(bell().getAttribute('aria-pressed')).toBe('true'));
      app.assignEvent = first;
      await waitFor(() => expect(bell().getAttribute('aria-pressed')).toBe('false'));
    });
  });

  it('behält beim ITW die letzte Wahl, wie das Spiel sie meldet', async () => {
    app.assignments = [];
    app.vehicles = [{ ...app.vehicles[0], game_vehicle_id: '42_ITW_1', name: '42-ITW-1', type: 'ITW', status: 2, modes: 'Mit Notarzt,Ohne Notarzt', mode: 'Mit Notarzt' }];
    app.dispatchVehicleIds = [4];
    mocks.api.mockImplementation(async (action: string) => (action === 'state' ? { vehicles: app.vehicles } : { feedback: [] }));
    render(CurrentEventPanel);
    const mode = () => screen.getByRole<HTMLSelectElement>('combobox', { name: /^Ausrückmodus/ });
    expect(mode().value).toBe('Mit Notarzt');

    await fireEvent.change(mode(), { target: { value: 'Ohne Notarzt' } });
    await fireEvent.click(screen.getByRole('button', { name: /^Alarmieren/ }));

    await waitFor(() =>
      expect(mocks.api).toHaveBeenCalledWith('events_assign', expect.objectContaining({ modes: { 4: 'Ohne Notarzt' } })),
    );
    await waitFor(() => expect(app.dispatchVehicleIds).toEqual([]));
    app.vehicles = [{ ...app.vehicles[0], mode: 'Ohne Notarzt' }];
    app.dispatchVehicleIds = [4];
    await waitFor(() => expect(mode().value).toBe('Ohne Notarzt'));
    // Im Spiel wieder auf mit Notarzt gestellt.
    app.vehicles = [{ ...app.vehicles[0], mode: 'Mit Notarzt' }];
    await waitFor(() => expect(mode().value).toBe('Mit Notarzt'));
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

    await fireEvent.focus(screen.getByLabelText('Fahrzeug suchen und vormerken'));

    expect(screen.getAllByText(/^\d+-HLF-1$/)).toHaveLength(12);
  });

  it('schließt die Fahrzeugauswahl bei einem Klick außerhalb', async () => {
    app.assignments = [];
    app.vehicles = [{ ...app.vehicles[0], status: 2 }];
    render(CurrentEventPanel);

    await fireEvent.focus(screen.getByLabelText('Fahrzeug suchen und vormerken'));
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

    await fireEvent.focus(screen.getByLabelText('Fahrzeug suchen und vormerken'));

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

    const search = screen.getByLabelText('Fahrzeug suchen und vormerken');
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
  describe('Fahrzeuge zuordnen', () => {
    const free = (id: number, name: string, type: string, x: number) => ({
      id, game_vehicle_id: name.replaceAll('-', '_'), name, type, modes: null, x, y: 200, status: 2, assigned_player_id: null,
    });

    beforeEach(() => {
      app.assignments = [];
      app.vehicles = [free(1, '1-HLF-1', 'HLF', 4000), free(2, '2-HLF-1', 'HLF', 150), free(3, '1-DLK-1', 'DLK', 900), free(4, '4-RTW-B', 'RTW', 600)];
    });

    it('sortiert Treffer nach Entfernung und merkt mit Enter das nächste vor', async () => {
      render(CurrentEventPanel);
      const search = screen.getByLabelText('Fahrzeug suchen und vormerken');
      await fireEvent.focus(search);
      await fireEvent.input(search, { target: { value: 'hlf' } });

      expect([...document.querySelectorAll('.vehicle-results strong')].map((node) => node.textContent)).toEqual(['2-HLF-1', '1-HLF-1']);
      await fireEvent.keyDown(search, { key: 'Enter' });
      expect(app.dispatchVehicleIds).toEqual([2]);
    });

    it('merkt mit Anzahl und Typ mehrere Fahrzeuge auf einmal vor', async () => {
      render(CurrentEventPanel);
      const search = screen.getByLabelText('Fahrzeug suchen und vormerken');
      await fireEvent.focus(search);
      await fireEvent.input(search, { target: { value: '2 hlf 1 dlk 1 elw' } });

      expect(screen.getByText(/Enter merkt 3 vor/)).toBeTruthy();
      expect(screen.getByText('1 ELW nicht frei')).toBeTruthy();
      await fireEvent.keyDown(search, { key: 'Enter' });
      expect(app.dispatchVehicleIds).toEqual([2, 1, 3]);
    });

    it('wählt mit Pfeiltasten, markiert mit Leertaste und übernimmt mit Enter', async () => {
      render(CurrentEventPanel);
      const search = screen.getByLabelText('Fahrzeug suchen und vormerken');
      await fireEvent.focus(search);
      await fireEvent.keyDown(search, { key: 'ArrowDown' });
      await fireEvent.keyDown(search, { key: ' ' });
      await fireEvent.keyDown(search, { key: 'ArrowDown' });
      await fireEvent.keyDown(search, { key: 'ArrowDown' });
      await fireEvent.keyDown(search, { key: ' ' });

      expect(screen.getByRole('button', { name: '2-HLF-1' }).getAttribute('aria-pressed')).toBe('true');
      await fireEvent.keyDown(search, { key: 'Enter' });
      expect(app.dispatchVehicleIds).toEqual([2, 3]);
    });

    it('nimmt ein Fahrzeug per Ziehen und Ablegen auf', async () => {
      render(CurrentEventPanel);
      const panel = screen.getByRole('region', { name: 'Aktueller Einsatz' });
      const dataTransfer = { types: ['application/x-aublst-vehicle'], getData: () => '4', dropEffect: 'none' };

      await fireEvent.dragOver(panel, { dataTransfer });
      expect(panel.classList.contains('drop-active')).toBe(true);
      await fireEvent.drop(panel, { dataTransfer });
      expect(app.dispatchVehicleIds).toEqual([4]);
      expect(panel.classList.contains('drop-active')).toBe(false);
    });

    it('springt mit F2 in die Suche und alarmiert mit F3', async () => {
      render(CurrentEventPanel);
      await fireEvent.keyDown(window, { key: 'F2' });
      expect(document.activeElement).toBe(screen.getByLabelText('Fahrzeug suchen und vormerken'));

      mocks.api.mockImplementation(async (action: string) => (action === 'state' ? { vehicles: app.vehicles } : { feedback: [] }));
      app.dispatchVehicleIds = [2];
      await fireEvent.keyDown(window, { key: 'F3' });
      await waitFor(() => expect(mocks.api).toHaveBeenCalledWith('events_assign', expect.objectContaining({ vehicle_ids: [2] })));
    });
  });
});
