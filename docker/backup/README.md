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
| `HV_BACKUP_MAX_TIME` | `900` | Abbruch nach so vielen Sekunden |
| `HV_BACKUP_ALLOW_HTTP` | `false` | `true` erlaubt `http://`, siehe „Ohne HTTPS“ |

Die Dateien heißen `hausverwaltung-full-JJJJ-MM-TT_hhmmss.zip` und haben die Rechte
`0600`. Ein Backup erscheint erst unter diesem Namen, wenn es vollständig geladen und
verschlüsselt ist. Ein unverschlüsseltes Archiv speichert das Skript nicht. Ältere
Backups werden erst nach einem erfolgreichen Lauf gelöscht, und nur Dateien mit dem
Präfix `hausverwaltung-`.

Exit-Codes: `0` Erfolg, `2` Einstellung oder curl-Konfiguration fehlerhaft, `3` Download
fehlgeschlagen (die Meldung der API steht in der Ausgabe), `4` Antwort ist kein
verschlüsseltes ZIP.

## Wiederherstellen

**In der Weboberfläche:** Unter **Profil → Backup** die ZIP-Datei wählen und das Passwort
eingeben. Ein Gesamt-Backup kann nur der Administrator einspielen.

**Mit curl:** Dafür brauchst du einen Token mit der Berechtigung **Schreiben**. Er gehört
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
