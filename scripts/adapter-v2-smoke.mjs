// Prüft die Adapter-API v2 gegen einen laufenden Server mit Datenbank:
// Takt mit Sync, Ack und Befehlen, Fehlerformat, und dass v1 unverändert antwortet.
import { gzipSync } from "node:zlib";

const apiBase = process.argv[2] ?? "http://127.0.0.1:8080/backend/api.php";
const adapterBase = apiBase.replace(/api\.php$/, "adapter.php");

function check(condition, message) {
  if (!condition) throw new Error(message);
}

async function request(url, { method = "POST", token, body } = {}) {
  const headers = { "Content-Type": "application/json" };
  if (token) headers.Authorization = `Bearer ${token}`;
  const response = await fetch(url, {
    method,
    headers,
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  return { status: response.status, data: await response.json() };
}

const tick = (token, body) =>
  request(`${adapterBase}/v2/session/tick`, {
    token,
    body: { schema: 2, mod_id: "AUBPlus", ...body },
  });

const capabilities = await request(`${apiBase}?action=capabilities`, {
  method: "GET",
});
check(capabilities.data.adapter_api === 2, "capabilities meldet nicht adapter_api 2");

const created = await request(`${adapterBase}/v2/sessions`, {
  body: { mod_id: "AUBPlus" },
});
check(created.status === 200, `v2/sessions: ${created.status}`);
const token = created.data.session_token;

const first = await tick(token, {
  sync: {
    vehicles: [{ game_vehicle_id: "V2_1", name: "1-RTW-1", type: "RTW", status: 2, x: 1, y: 2 }],
    time: { h: 12, m: 30 },
  },
  status: { game: true, round: true, version: "smoke" },
  log: [{ time: new Date().toISOString(), level: "info", text: "Smoke" }],
  want_commands: true,
});
check(first.status === 200 && first.data.ok === true, `Takt 1: ${JSON.stringify(first.data)}`);
check(first.data.synced === true && first.data.log_stored === 1, "Takt 1 hat Sync oder Log nicht übernommen");
check(Array.isArray(first.data.commands) && first.data.poll_ms > 0, "Takt 1 ohne Befehlsliste oder poll_ms");

const event = await request(`${apiBase}?action=events_create`, {
  body: { session_token: token, name: "Smoke", x: 10, y: 20 },
});
check(event.status === 200, `events_create: ${event.status}`);

const second = await tick(token, { want_commands: true });
const ids = second.data.commands.map((command) => String(command.id));
check(second.data.synced === false && ids.length > 0, "Takt 2 liefert den neuen Befehl nicht");

const third = await tick(token, { ack: ids, want_commands: true });
check(third.data.acked === ids.length, `Ack: ${third.data.acked} statt ${ids.length}`);
check(
  !third.data.commands.some((command) => ids.includes(String(command.id))),
  "Bestätigte Befehle kommen noch einmal",
);

const invalid = await tick(token, { sync: { time: { h: "zwölf" } } });
check(
  invalid.status === 422 &&
    invalid.data.error?.code === "invalid_payload" &&
    invalid.data.error.field === "sync.time" &&
    invalid.data.error.retry === false,
  `Ungültiger Takt: ${invalid.status} ${JSON.stringify(invalid.data)}`,
);
const otherMod = await request(`${adapterBase}/v2/session/tick`, {
  token,
  body: { schema: 2, mod_id: "AUBMP" },
});
check(otherMod.status === 422 && otherMod.data.error?.field === "mod_id", "Fremde Mod wird nicht abgewiesen");
const noToken = await request(`${adapterBase}/v2/session/tick`, { body: {} });
check(noToken.status === 401 && noToken.data.error?.code === "unauthorized", "v2 ohne Code nicht 401 mit Fehlerobjekt");

const crash = (body) => request(`${adapterBase}/v2/session/crash`, { token, body });
const crashed = await crash({ log: gzipSync("!GameLoop : 1 seconds\n").toString("base64"), time: new Date().toISOString() });
check(crashed.status === 200 && crashed.data.ok === true, `Absturz-Log: ${JSON.stringify(crashed.data)}`);
const unpacked = await crash({ log: "GameLoop" });
check(unpacked.status === 400 && unpacked.data.error?.retry === false, "Ungepacktes Absturz-Log wird nicht abgewiesen");

// v1 bleibt beim Text-Fehler und nimmt den Sync wie bisher.
const v1Error = await request(`${adapterBase}/v1/session/sync`, { body: {} });
check(v1Error.status === 401 && typeof v1Error.data.error === "string", "v1-Fehler ist kein Text mehr");
const v1Sync = await request(`${adapterBase}/v1/session/sync`, {
  token,
  body: { mod_id: "AUBPlus", vehicles: [{ game_vehicle_id: "V2_1", status: 3 }] },
});
check(v1Sync.status === 200 && v1Sync.data.ok === true, "v1-Sync schlägt fehl");

console.log("Adapter-API v2: alles in Ordnung");
