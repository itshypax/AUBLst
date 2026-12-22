# Deployment

## Docker Compose

Die produktive Compose-Datei startet MariaDB und eine Apache/PHP-Instanz. Das Frontend liegt unter `/`, die API unter `/backend/api.php`. Alte Aufrufe von `/frontend/` werden unter Erhalt aller URL-Parameter nach `/` umgeleitet.

```bash
cp .env.docker.example .env
# Passwörter in .env ändern
docker compose up -d --build
```

`APP_TIMEZONE` (Standard `Europe/Berlin`) legt die Zeitzone für PHP und die
Datenbankverbindung fest; die Container selbst laufen in UTC. Beim Start
spielt der App-Container ausstehende Migrationen ein. Danach ist die Leitstelle unter `http://localhost:8080/` erreichbar. Die Datenbank liegt im Volume `aublst-db`. Vor einem Update sollte dieses Volume gesichert werden.

```bash
docker compose exec db mariadb-dump -uaublst -p game_ops_dashboard > aublst-backup.sql
docker compose pull
docker compose up -d --build
```

### Update ohne Unterbrechung

`docker compose up -d --build` ersetzt den Container, dabei ist die Leitstelle einige Sekunden weg. Hinter Caddy geht es ohne Pause:

```bash
APP_VERSION=$(git rev-parse --short=8 HEAD) sh docker/rollout.sh
```

Das Skript startet die neue Version als `app-next` neben der alten, ersetzt dann `app` und entfernt `app-next` wieder. Das dauert bis zu zweieinhalb Minuten, weil beide Male offene Live-Verbindungen auslaufen. Startet die neue Version nicht, bleibt die alte in Betrieb.

Dafür muss Caddy selbst als Container im Docker-Netz der Leitstelle laufen und beide Container kennen, eine Vorlage liegt in `docker/Caddyfile.example`. Über veröffentlichte Ports wie `127.0.0.1:8080` klappt der Wechsel nicht: Docker nimmt dort Verbindungen auch dann noch an, wenn Apache schon keine mehr annimmt.

Die alte Version läuft weiter, während die neue ihre Migrationen einspielt. Migrationen dürfen deshalb nur ergänzen. Entfernt oder ändert eine etwas, das die alte Version noch braucht, das Update mit `docker compose up -d --build` in einer spielfreien Zeit einspielen.

Antwortet gar kein Container, liefert Caddy mit der Vorlage `deployment/wartung.html` aus. Die Datei gehört dafür nach `/srv/aublst/` im Caddy-Container. Der Hub bekommt in dieser Zeit eine Antwort mit `retry: true` und hebt seine Daten auf.

Offene Leitstellen merken innerhalb einer Minute, dass es eine neue Version gibt, und bieten das Neuladen an. Der Alarmmonitor lädt in Chrome und Edge von selbst neu, sobald kein Alarm mehr steht, im Vollbild zeigt er nur den Hinweis.

## Plesk oder klassisches Webhosting

Für Plesk bleibt `scripts/build-release.ps1` der kürzeste Weg. Das ZIP wird direkt ins Document Root entpackt. Es enthält den Frontend-Build auf oberster Ebene, `backend/`, die Weiterleitungsregeln und eine kleine `/frontend/`-Rückfallseite. `backend/config.local.php` und Tests werden ausgelassen.

Nach dem Upload einmal ausführen:

```bash
php backend/bin/maintenance.php migrate
```

Für die Bereinigung eignet sich ein Cronjob im Abstand von fünf Minuten:

```bash
php /pfad/zum/document-root/backend/bin/maintenance.php cleanup
```

Ohne Cronjob bleiben alte Sitzungen liegen; normale API-Anfragen übernehmen die Bereinigung bewusst nicht mehr.

Die API braucht PHP 8.3 mit `pdo_mysql`. Für SSE sollte der Webserver Antworten vom Typ `text/event-stream` nicht puffern. Bei nginx gehört in den API-Standort beispielsweise `proxy_buffering off;`. Die Verbindung endet nach spätestens 55 Sekunden und wird vom Browser neu aufgebaut. Ist APCu geladen (im Docker-Image der Fall, `capabilities` meldet `revision_cache: true`), liest der Stream die Revisionen alle 250 ms aus dem Speicher und fragt die Datenbank nur alle fünf Sekunden; ohne APCu bleibt es bei einer Abfrage pro Sekunde und Verbindung. Jede offene Leitstelle und jeder Alarmmonitor belegt für die Dauer des Streams einen PHP-Worker. `pm.max_children` (PHP-FPM) beziehungsweise `MaxRequestWorkers` (Apache) sollte deshalb mindestens der Zahl gleichzeitig offener Bildschirme plus etwa zehn für normale Anfragen entsprechen; bei drei Leitstellen und acht Monitoren also mindestens 21. Falls das Hosting lang laufende PHP-Anfragen blockiert, kann `ENABLE_REALTIME_STREAM=false` gesetzt werden; das Frontend schaltet selbst auf HTTP-Polling zurück.

Nach dem Upload prüfen:

1. `backend/api.php?action=capabilities` liefert JSON.
2. Eine Sitzung lässt sich verbinden und zeigt `Verbunden`.
3. Ein zweites Browserfenster erhält einen neuen Einsatz ohne manuelles Neuladen.
4. `backend/config.local.php` ist nicht öffentlich abrufbar und enthält einen eingeschränkten DB-Benutzer.

### SSE auf Webhosting testen

`capabilities` zeigt nur, dass EMDispatch den Stream eingeschaltet hat. Ob der
Webserver ihn unverzüglich überträgt, lässt sich mit einem gültigen
Sitzungscode prüfen:

```powershell
$body = '{"session_token":"a1b2","last_revision":-1}'
curl.exe --silent --show-error --no-buffer --http1.1 --max-time 15 `
  -H 'Accept: text/event-stream' `
  -H 'Content-Type: application/json' `
  --data-raw $body `
  'https://example.org/backend/api.php?action=stream'
```

`retry:` und das erste `event: change` müssen sofort erscheinen. Nach etwa zehn
Sekunden folgt ein `: heartbeat`. Kommt bis zum Abbruch kein Byte an, puffert
PHP oder ein vorgeschalteter Webserver die Antwort. EMDispatch versucht beim
Start, übliche PHP- und 4-KiB-Proxy-Puffer zu leeren. Bleibt das Problem nach
einem erneuten Upload bestehen, muss der Hoster die Pufferung für
`text/event-stream` abschalten; das Frontend nutzt bis dahin automatisch
Polling.

## Anonyme Metriken

Die Tagesaggregate sind standardmäßig aktiv. Sie liegen in der Tabelle
`anonymous_metrics` derselben MariaDB-Datenbank wie Sitzungen und Einsätze. Es
gibt drei Messwerte:

- `events_created`: Zahl der an diesem Tag neu angelegten Einsätze
- `state_load_ms`: Dauer eines Zustandsabrufs; `value_sum / sample_count` ist der Mittelwert
- `active_events`: Zahl der beim Abruf sichtbaren Einsätze; ebenfalls als Mittelwert und Maximum

Pro Tag und Messwert gibt es genau eine Tabellenzeile mit `sample_count`,
`value_sum` und `value_max`. Tokens, PINs, IP-Adressen und einzelne Requests
werden dort nicht gespeichert. Es findet kein Versand an einen externen Dienst
statt. Eine einfache Kontrolle ist direkt in MariaDB möglich:

```sql
SELECT metric_day, metric_name, sample_count, value_sum, value_max,
       value_sum / sample_count AS average_value
FROM anonymous_metrics
ORDER BY metric_day DESC, metric_name;
```

Dieselben Zahlen zeigt die Zentrale unter `/admin/` im Bereich Messwerte als
Tabelle je Tag mit kleinen Balken. In die Zentrale kommt man mit Discord, wenn
die Discord-Anmeldung eingerichtet ist (`DISCORD_CLIENT_ID` und Co.) und
`DISCORD_ADMIN_ROLE_ID` oder `DISCORD_ADMIN_USER_IDS` gesetzt ist. Die
Rückleitung ist dieselbe wie beim Hub (`DISCORD_REDIRECT_URI`), in Discord ist
also nichts neu einzutragen. Als Rückfall fragt sie den `OPERATOR_KEY` ab und
merkt ihn für den Tab. Falsche Eingaben zählen wie falsche PINs in die Sperre.

Mit `ENABLE_ANONYMOUS_METRICS=false` lässt sich die Sammlung vollständig
abschalten. Vorhandene Zeilen werden dabei nicht automatisch gelöscht.

## Lasttest

Der Smoke-Test legt ohne angegebenen Sitzungscode eine kurzlebige Testsitzung
mit 60 Fahrzeugen an und prüft parallel zwei Leitstellen, fünf Alarmmonitore
und fünf Positionsabrufe. Er testet dabei auch Alarmierung,
Disponentenprotokoll, die erste Positionsaufzeichnung, dass eine reine
Positionsänderung nur die Positionsrevision erhöht, und öffnet den SSE-Stream
einmal, um zu messen, wie schnell ein Positionsupdate als Ereignis ankommt:

```bash
node scripts/load-smoke.mjs https://example.org/backend/api.php '' 40
```

Der Test schlägt bei Requestfehlern oder einer p95-Laufzeit über 500 ms fehl.
