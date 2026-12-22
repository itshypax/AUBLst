#!/bin/sh
# Wechselt die laufende Version ohne Unterbrechung: Die neue startet als app-next neben
# der alten, dann wird app ersetzt, danach verschwindet app-next wieder.
# Caddy muss beide Container kennen, siehe docs/DEPLOYMENT.md.
set -eu
cd "$(dirname "$0")/.."

wait_ready() {
  attempt=0
  until docker compose --profile rollout exec -T "$1" \
    php -r "exit(@file_get_contents('http://127.0.0.1/backend/api.php?action=capabilities') === false ? 1 : 0);" 2>/dev/null; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
      echo "$1 antwortet nicht:" >&2
      docker compose --profile rollout logs --tail 30 "$1" >&2
      return 1
    fi
    sleep 1
  done
}

docker compose build app
docker compose --profile rollout up -d --no-deps app-next
if ! wait_ready app-next; then
  docker compose --profile rollout rm -sf app-next
  echo "Abgebrochen, die bisherige Version läuft weiter." >&2
  exit 1
fi

# Ab hier bleibt app-next bei einem Fehler stehen und bedient die Anfragen.
# Apache nimmt beim Stoppen nichts Neues mehr an und bringt Laufendes zu Ende, Live-Verbindungen
# dauern bis 55 Sekunden. Neue Anfragen gibt Caddy so lange an den anderen Container.
docker compose stop -t 60 app
docker compose up -d --no-deps app
wait_ready app
# Solange app fehlte, hängt in Caddy noch eine Namensauflösung, bis zu 5 Sekunden.
sleep 8

docker compose --profile rollout stop -t 60 app-next
docker compose --profile rollout rm -f app-next
echo "Neue Version läuft."
