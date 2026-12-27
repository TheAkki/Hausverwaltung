# Verschlüsseltes Backup per Cronjob

[hv-backup.sh](hv-backup.sh) lädt auf dem Docker-Host regelmäßig ein Backup über die
REST-API herunter. Der Server verschlüsselt es mit **AES-256** (ZIP nach WinZip-Standard,
lesbar z. B. mit 7-Zip). Das Skript braucht nur `sh`, `curl` und die üblichen
Systemwerkzeuge.

Token und Backup-Passwort stehen nur in einer curl-Konfigurationsdatei mit den Rechten
`0600`. Sie erscheinen nicht

- in der Prozessliste (`ps`), denn curl liest sie mit `--config` aus der Datei,
- in der crontab und in der Shell-History,
- in der Adresse und damit in keinem Protokoll von Apache oder nginx. Das Passwort geht
  im Header `X-Backup-Password` zum Server, und der Server lehnt ein Passwort in der
  Adresse ab.

Ein Restrisiko bleibt: Wer auf dem Host `root` ist, kann die Datei lesen. Ein Skript, das
ohne Zutun verschlüsselt, braucht das Passwort nun einmal auf diesem Rechner.

Das Backup entsteht auf dem Server im Hintergrund. Das Skript startet es
(`POST /api/backup/exports`), fragt alle `HV_BACKUP_POLL_SECONDS` Sekunden nach, ob es
fertig ist, lädt es herunter und löscht es danach auf dem Server. Es wartet also, bis
die Datei vollständig im Zielverzeichnis liegt – ein nachfolgender Befehl im Cronjob
(z. B. das Kopieren auf ein NAS) findet sie dort fertig vor. Ein älterer Server ohne
diese Endpunkte liefert das Backup wie früher direkt.

Wer ohne Netz und ohne Token sichern möchte, nimmt die Artisan-Befehle im Container,
siehe [„Backup auf dem Server“](#backup-auf-dem-server).

## Einrichten

### 1. Token anlegen

Im Web unter **Profil → API-Zugang** einen Token anlegen, z. B. „Backup Server“. Hake
nur **Export** an: Mit diesem Token lässt sich nichts ändern.

- Für das **Gesamt-Backup** (alle Benutzer und Gruppen, Standard) muss der Token dem
  Administrator gehören (`ADMIN_EMAIL`).
- Für das eigene Backup eines Benutzers reicht dessen Token. Dazu `HV_BACKUP_TYPE=user`
  setzen.

### 2. Passwort erzeugen und Dateien ablegen

```bash
openssl rand -base64 33          # Backup-Passwort, z. B. im Passwortmanager ablegen

sudo install -d -m 700 /etc/hausverwaltung
sudo install -m 600 docker/backup/backup.curl.example /etc/hausverwaltung/backup.curl
sudo editor /etc/hausverwaltung/backup.curl     # <TOKEN> und <PASSWORT> ersetzen
sudo install -m 755 docker/backup/hv-backup.sh /usr/local/bin/hv-backup.sh
```

Das Passwort muss mindestens 20 Zeichen lang sein (`BACKUP_PASSWORD_MIN_LENGTH`). Ohne
dieses Passwort lässt sich ein Backup **nicht** wiederherstellen. Bewahre es deshalb
auch außerhalb des Servers auf.

Das Skript bricht ab, wenn die Datei für andere lesbar ist, einem anderen Benutzer gehört
oder noch Platzhalter enthält.

### 3. Adresse wählen

**Hinter Apache mit HTTPS** (Betriebsart b in [docker/README.md](../README.md)): Das
Skript nutzt die öffentliche `https://`-Adresse. `HV_BACKUP_RESOLVE=127.0.0.1` sorgt
dafür, dass die Anfrage den Rechner nicht verlässt, und das Zertifikat passt trotzdem.
Die Anwendung erkennt HTTPS am `X-Forwarded-Proto` von Apache, deshalb muss
`TRUSTED_PROXIES` gesetzt sein, wie in der Betriebsart beschrieben.

```bash
sudo HV_BACKUP_URL=https://hausverwaltung.example.org/api HV_BACKUP_RESOLVE=127.0.0.1 \
    /usr/local/bin/hv-backup.sh && sudo ls -l /var/backups/hausverwaltung
```

**Ohne HTTPS**, nur auf diesem Rechner (Betriebsart a): Der Aufruf geht direkt an den
Container-Port. Der Container sieht die Anfrage vom Docker-Gateway kommen, nicht von
`127.0.0.1`. Deshalb muss die Anwendung ein Passwort auch ohne HTTPS annehmen. In der
`.env` des Containers:

```dotenv
BACKUP_ENCRYPTION_REQUIRE_HTTPS=false
```

Danach `docker compose up -d` ausführen und das Skript mit
`HV_BACKUP_URL=http://127.0.0.1:8080/api HV_BACKUP_ALLOW_HTTP=true` aufrufen. Nutze
das nur, wenn der Port wirklich nur an `127.0.0.1` gebunden ist (`APP_BIND`). Sonst
ginge das Passwort im Heimnetz unverschlüsselt über die Leitung.

### 4. Zeitplan

**cron** (`sudo crontab -e`), täglich um 3:15 Uhr:

```cron
HV_BACKUP_URL=https://hausverwaltung.example.org/api
HV_BACKUP_RESOLVE=127.0.0.1
15 3 * * * /usr/local/bin/hv-backup.sh
```

Das Skript gibt nur bei einem Fehler etwas aus. cron schickt diese Ausgabe per Mail,
wenn auf dem Rechner ein Mailversand eingerichtet ist.

**systemd-Timer** (Alternative): Der Dienst läuft als eigener Benutzer ohne Login. Die
curl-Konfiguration bleibt `root` vorbehalten, und systemd reicht sie nur an diesen
Dienst weiter (`LoadCredential`).

```bash
sudo useradd --system --no-create-home --shell /usr/sbin/nologin hv-backup
sudo install -d -m 700 -o hv-backup /var/backups/hausverwaltung
```

`/etc/systemd/system/hv-backup.service`:

```ini
[Unit]
Description=Verschlüsseltes Backup der Hausverwaltung
Wants=network-online.target
After=network-online.target docker.service

[Service]
Type=oneshot
User=hv-backup
LoadCredential=backup.curl:/etc/hausverwaltung/backup.curl
Environment=HV_BACKUP_URL=https://hausverwaltung.example.org/api
Environment=HV_BACKUP_RESOLVE=127.0.0.1
ExecStart=/usr/local/bin/hv-backup.sh
NoNewPrivileges=yes
PrivateTmp=yes
ProtectSystem=strict
ProtectHome=yes
ReadWritePaths=/var/backups/hausverwaltung
```

`/etc/systemd/system/hv-backup.timer`:

```ini
[Unit]
Description=Tägliches Backup der Hausverwaltung

[Timer]
OnCalendar=*-*-* 03:15
Persistent=true

[Install]
WantedBy=timers.target
```

```bash
sudo systemctl daemon-reload && sudo systemctl enable --now hv-backup.timer
sudo systemctl start hv-backup.service && journalctl -u hv-backup.service
```

## Einstellungen

Alle Einstellungen sind Umgebungsvariablen ohne Geheimnisse.

| Variable | Standard | Bedeutung |
|---|---|---|
| `HV_BACKUP_URL` | – (Pflicht) | Adresse der API, z. B. `https://hausverwaltung.example.org/api` |
| `HV_BACKUP_CURL_CONFIG` | `$CREDENTIALS_DIRECTORY/backup.curl`, sonst `/etc/hausverwaltung/backup.curl` | curl-Konfiguration mit Token und Passwort |
| `HV_BACKUP_DIR` | `/var/backups/hausverwaltung` | Zielverzeichnis, wird mit Rechten `0700` angelegt |
| `HV_BACKUP_TYPE` | `full` | `full` = Gesamt-Backup (Administrator), `user` = eigenes Backup |
| `HV_BACKUP_RESOLVE` | – | IP-Adresse **ohne Port** für den Hostnamen der URL, z. B. `127.0.0.1`. Der Port kommt aus `HV_BACKUP_URL`, bei `https://` also 443 (Apache), nicht der Container-Port |
| `HV_BACKUP_KEEP_DAYS` | `30` | Backups löschen, die älter sind als so viele Tage; `0` = nie |
| `HV_BACKUP_MAX_TIME` | `21600` | Abbruch nach so vielen Sekunden, Warten und Download zusammen (wie `BACKUP_MAX_RUNTIME` der Anwendung) |
| `HV_BACKUP_POLL_SECONDS` | `5` | Abstand der Nachfragen, ob das Backup fertig ist |
| `HV_BACKUP_ALLOW_HTTP` | `false` | `true` erlaubt `http://`, siehe „Ohne HTTPS“ |

Die Dateien heißen `hausverwaltung-full-JJJJ-MM-TT_hhmmss.zip` und haben die Rechte
`0600`. Ein Backup erscheint erst unter diesem Namen, wenn es vollständig geladen und
verschlüsselt ist. Ein unverschlüsseltes Archiv speichert das Skript nicht. Ältere
Backups werden erst nach einem erfolgreichen Lauf gelöscht, und nur Dateien mit dem
Präfix `hausverwaltung-`.

Exit-Codes: `0` Erfolg, `2` Einstellung oder curl-Konfiguration fehlerhaft, `3` Backup
oder Download fehlgeschlagen oder nicht rechtzeitig fertig (die Meldung der API steht in
der Ausgabe), `4` Antwort ist kein verschlüsseltes ZIP.

Läuft schon ein Backup desselben Kontos, lehnt der Server ein zweites ab (HTTP 409).
Damit sich zwei Läufe des Cronjobs nicht in die Quere kommen, wenn einer länger dauert,
hilft `flock`:

```cron
15 3 * * * flock -n /run/lock/hv-backup.lock /usr/local/bin/hv-backup.sh
```

## Backup auf dem Server

Im Container gibt es zwei Befehle ohne Grenzen des Webservers, ohne Token und ohne
Netz. Beide warten, bis sie fertig sind, und melden das Ergebnis über den Exit-Code
(`0` = Erfolg); Meldungen gehen auf die Fehlerausgabe. Ohne `--user` gilt das
Gesamt-Backup.

**Export auf die Standardausgabe** – die Datei landet direkt auf dem Host. Erst nach
Erfolg umbenennen, damit nie ein halbes Backup unter dem richtigen Namen liegt:

```bash
docker compose exec -T app php artisan backup:export > backup.zip.part && mv backup.zip.part backup.zip
docker compose exec -T app php artisan backup:export --user=nutzer@example.org > eigenes.zip.part && mv eigenes.zip.part eigenes.zip
```

**Verschlüsselt** mit einer Passwortdatei, nie auf der Kommandozeile. Mit Docker Compose
z. B. als Secret (Beispiel auskommentiert in `docker-compose.yml`):

```bash
docker compose exec -T app php artisan backup:export \
    --password-file=/run/secrets/hv_backup_password > backup.zip.part && mv backup.zip.part backup.zip
```

**In ein eingebundenes Verzeichnis** (Volume `./backups:/backups`, beschreibbar für
UID 33): `--output=/backups/hausverwaltung.zip` schreibt zuerst `….part` und benennt die
Datei erst am Ende um; sie bekommt die Rechte `0600`.

**Einspielen** von der Standardeingabe oder aus einer Datei im Container:

```bash
docker compose exec -T app php artisan backup:import - < backup.zip                       # hinzufügen
docker compose exec -T app php artisan backup:import --replace --force - < backup.zip     # ersetzen
docker compose exec -T app php artisan backup:import --user=nutzer@example.org - < eigenes.zip
```

`--replace` ersetzt beim Gesamt-Backup den ganzen Bestand (Konten, die nicht im Backup
stehen, werden gelöscht, außer dem Administrator), beim Benutzer-Backup nur dessen
eigene Gruppen aus dem Backup. Ohne `--force` fragt der Befehl am Terminal nach; ohne
Terminal (`-T`) bricht er ohne `--force` ab, ohne etwas zu ändern. Ein schon einmal
hinzugefügtes Backup fügt er nur mit `--confirm-duplicate` noch einmal hinzu.
Verschlüsselte Backups brauchen `--password-file=…`.

**Als Cronjob** auf dem Host, z. B. nachts um 3:15 Uhr:

```cron
15 3 * * * cd /opt/hausverwaltung && flock -n /run/lock/hv-backup.lock sh -c 'docker compose exec -T app php artisan backup:export --password-file=/run/secrets/hv_backup_password > /var/backups/hv.zip.part && mv /var/backups/hv.zip.part /var/backups/hausverwaltung-$(date +\%F).zip'
```

`php artisan backup:cleanup` räumt abgelaufene Uploads und Downloads auf; das geschieht
auch beim Start des Workers und vor jedem neuen Backup von selbst.

## Wiederherstellen

**In der Weboberfläche:** Unter **Profil → Backup** die ZIP-Datei wählen, das Passwort
eingeben und „Hinzufügen“ oder „Ersetzen“ wählen. Die Seite lädt große Dateien in Teilen
hoch. Ein Gesamt-Backup kann nur der Administrator einspielen.

**Auf dem Server:** `php artisan backup:import`, siehe [„Backup auf dem Server“](#backup-auf-dem-server).

**Mit curl** (nur bis zur Upload-Grenze des Webservers, im Image 40 MB; größere Backups
mit Python oder Artisan): Dafür brauchst du einen Token mit der Berechtigung **Schreiben**. Er gehört
nicht in die Datei des Cronjobs. Lege eine eigene Datei an und lösche sie danach wieder:

```bash
sudo install -m 600 /dev/null /root/restore.curl
sudo editor /root/restore.curl
#   header = "Authorization: Bearer <Token mit Schreiben>"
#   header = "X-Backup-Password: <Passwort>"
sudo curl --silent --show-error --config /root/restore.curl \
    --header 'Accept: application/json' \
    --form backup=@/var/backups/hausverwaltung/hausverwaltung-full-JJJJ-MM-TT_hhmmss.zip \
    https://hausverwaltung.example.org/api/backup
sudo rm /root/restore.curl
```

**Mit Python:** `scripts/api-client/backup_einspielen.py` fragt nach dem Passwort, siehe
[scripts/api-client/README.md](../../scripts/api-client/README.md#backup).

**Ohne die Anwendung ansehen:** `7z x hausverwaltung-full-….zip` fragt nach dem Passwort.
Gib es dort ein und nicht mit `-p…` auf der Kommandozeile.

## Hinweise zur Sicherheit

- **Stärke:** Ein AES-ZIP leitet den Schlüssel mit PBKDF2-SHA1 ab, nur mit 1000
  Durchläufen. Den eigentlichen Schutz bringt ein langes, zufälliges Passwort wie das aus
  `openssl rand -base64 33`.
- **Lesbar bleiben** die Namen der Einträge im ZIP (`backup.json`, `files/…`). Das sind
  Speicherpfade der Anwendung. Die ursprünglichen Dateinamen stehen in der
  verschlüsselten `backup.json`.
- **Gesamt-Backup:** Es enthält die Passwort-Hashes aller Benutzer. Kopiere es nur
  verschlüsselt auf ein NAS oder in die Cloud.
- **Kein `-v` und kein `--trace`** beim Aufruf von curl. Beide schreiben die Header samt
  Passwort in die Ausgabe und damit in die Cron-Mail.
- **`APP_DEBUG=false`** im Betrieb, das ist im Docker-Betrieb fest eingestellt. Die
  Anwendung entfernt das Passwort nach dem Lesen aus der Anfrage, und eine Fehlerseite
  mit Debug-Informationen zeigt es deshalb nicht.
