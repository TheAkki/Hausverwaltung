# Hausverwaltung mit Docker betreiben

Das Image enthält Webserver (nginx), PHP-FPM und die fertig gebaute Oberfläche. Die
Datenbank ist wählbar: SQLite, MySQL/MariaDB oder PostgreSQL. Der Container läuft ohne
root und ist standardmäßig nur auf dem eigenen Rechner erreichbar (`127.0.0.1`).

## Schnellstart

Das fertige Image `ghcr.io/theakki/hausverwaltung` gibt es für amd64 und arm64. Dafür
genügen zwei Dateien, das Repository muss nicht geklont werden:

```bash
mkdir hausverwaltung && cd hausverwaltung
curl -fsSLO https://raw.githubusercontent.com/TheAkki/Hausverwaltung/main/docker-compose.yml
curl -fsSL -o .env https://raw.githubusercontent.com/TheAkki/Hausverwaltung/main/.env.docker.example
# .env öffnen: mindestens ADMIN_EMAIL eintragen, Version und Datenbank wählen
docker compose up -d
```

Danach das Konto des Administrators anlegen:

```bash
docker compose exec -u www-data app php artisan hv:admin
```

Der Befehl legt das Konto für die Adresse aus `ADMIN_EMAIL` an und zeigt **einmalig** ein
zufälliges Startpasswort. Melde dich damit unter http://localhost:8080 an (bzw. dem
Port aus `APP_PORT`). Beim ersten Login musst du ein eigenes Passwort vergeben.

Für den Zugriff von anderen Geräten im Heimnetz oder aus dem Internet siehe
[Betriebsarten](#betriebsarten).

## Betriebsarten

Wer die Anwendung erreichen kann, bestimmt `APP_BIND` in der `.env`. Beide Varianten
stehen fertig in [.env.docker.example](../.env.docker.example).

Die Anwendung erzeugt nur relative Links und Weiterleitungen (`/invoices` statt
`http://hostname:9090/invoices`). Sie funktioniert deshalb unter jeder Adresse, mit der
man sie aufruft: über `localhost`, über Name oder IP des Servers und hinter einem Reverse
Proxy, auch mehrere davon gleichzeitig. Die Adresse muss dafür nirgends eingetragen
werden. Nur Links in E-Mails brauchen sie (siehe [Passwort vergessen](#administrator)).

> **Wichtig:** Von Docker freigegebene Ports umgehen die Firewall des Hosts (z. B. ufw).
> Was auf `0.0.0.0` freigegeben ist, ist von überall erreichbar, wo der Rechner
> erreichbar ist.

### a) Ohne HTTPS: dieser Rechner oder Heimnetz

| Einstellung | Nur dieser Rechner | Auch andere Geräte im Heimnetz |
|---|---|---|
| `APP_BIND` | `127.0.0.1` (Standard) | `0.0.0.0` |
| `SESSION_SECURE_COOKIE` | `false` | `false` |
| `TRUSTED_PROXIES` | leer | leer |

Ohne HTTPS gehen Passwörter unverschlüsselt durchs Netz. `0.0.0.0` deshalb nur in einem
vertrauenswürdigen Heimnetz verwenden, nie auf einem Server im Internet.

### b) Öffentlich hinter Apache mit HTTPS

Apache läuft auf demselben Rechner, kümmert sich um das Zertifikat (z. B. Let's Encrypt
mit certbot) und reicht die Anfragen an `127.0.0.1:${APP_PORT}` weiter. Der Container
selbst ist aus dem Netz nicht erreichbar.

```dotenv
APP_BIND=127.0.0.1
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=docker-gateway
HV_REGISTRATION_ENABLED=false
# nur für Links in E-Mails ("Passwort vergessen"):
APP_URL=https://hausverwaltung.example.org
```

1. Module einschalten: `sudo a2enmod proxy proxy_http headers`
2. Die Zeilen aus [apache/hausverwaltung-proxy.conf](apache/hausverwaltung-proxy.conf)
   in den HTTPS-vHost einfügen, den certbot angelegt hat (meist
   `/etc/apache2/sites-available/<name>-le-ssl.conf`, innerhalb von
   `<VirtualHost *:443>`). Der Port dort muss `APP_PORT` entsprechen.
3. `sudo apache2ctl configtest && sudo systemctl reload apache2`
4. `docker compose up -d`. In `docker compose logs app` steht dann
   `Vertraue X-Forwarded-For/-Proto von: 172.…`.

Die Weiterleitung von `http://` auf `https://` richtet certbot im vHost für Port 80
normalerweise schon ein. Geräte im Heimnetz nutzen ebenfalls die `https://`-Adresse.

**Warum `TRUSTED_PROXIES`?** Hinter Apache kommen alle Anfragen scheinbar vom
Docker-Gateway (z. B. `172.18.0.1`). Ohne diese Einstellung hielte die Anwendung alle
Besucher für einen. Die Login-Sperre nach 5 Fehlversuchen träfe dann jeden, und die Logs
zeigten keine echten Adressen. Mit `TRUSTED_PROXIES` glaubt die Anwendung die Angaben
`X-Forwarded-For` (IP des Browsers) und `X-Forwarded-Proto` (https), aber nur von den
eingetragenen Adressen:

- `docker-gateway` ersetzt der Container beim Start durch die Adresse des Gateways, die
  Docker bei jedem Netz neu vergibt. Feste IP-Adressen und Netze in CIDR-Schreibweise
  gehen auch, mehrere durch Kommas getrennt.
- `*` und `0.0.0.0/0` werden abgelehnt: Dann könnte jeder Besucher seine IP fälschen und
  die Login-Sperre umgehen.
- Ist `TRUSTED_PROXIES` gesetzt, muss `APP_BIND=127.0.0.1` sein. Sonst bricht der Start
  ab, aus demselben Grund.
- `X-Forwarded-Host` wertet die Anwendung nie aus. Sie braucht ihn nicht, weil alle Links
  relativ sind.

## Administrator

| Aufruf | Wirkung |
|---|---|
| `hv:admin` | legt das Konto an, falls es fehlt; sonst ändert sich nichts |
| `hv:admin --reset-password` | neues Startpasswort für das vorhandene Konto; API-Tokens und Anmeldungen des Kontos werden beendet |
| `hv:password <E-Mail>` | dasselbe für ein beliebiges Konto, z. B. eines, das ein Gesamt-Backup gesperrt wiederhergestellt hat |
| `hv:reset-data` | löscht nach Rückfrage alle Fachdaten und gemeinsamen Gruppen; Benutzer, Passwörter, API-Tokens und persönliche Gruppen bleiben, geseedet wird nichts (`--pretend` zeigt nur an, `--force` ohne Rückfrage) |

Immer mit `docker compose exec -u www-data app php artisan …` aufrufen.

- **Reservierte Adresse:** Die Adresse aus `ADMIN_EMAIL` kann sich niemand über
  **Registrieren** holen. Auch per Profil, Benutzerverwaltung oder API kann sie kein
  Konto bekommen. Der Administrator entsteht nur über diesen Befehl.
- **Passwort vergessen:** Den Link dazu auf der Anmeldeseite gibt es nur, wenn `APP_URL`
  gesetzt ist, die Adresse der Anwendung ohne Pfad (z. B.
  `APP_URL=https://hausverwaltung.example.org`). Daraus entsteht der Link in der E-Mail.
  Aus der Anfrage wird er nie gebildet: Sonst könnte ein Angreifer mit gefälschtem
  `Host`-Header einen Reset auslösen und den Link samt Token auf seinen Server lenken.
  Ohne `APP_URL` antworten `/forgot-password` und `/reset-password` mit 404. Ohne
  eingerichteten Mailversand (`MAIL_MAILER=log`) oder ohne `APP_URL` hilft
  `hv:admin --reset-password` bzw. für andere Konten `hv:password <E-Mail>`.
- **Registrierung abschalten:** Mit `HV_REGISTRATION_ENABLED=false` in der `.env` kann
  sich niemand mehr selbst ein Konto anlegen. `/register` antwortet dann mit 404, und
  der Link auf der Startseite verschwindet. Neue Benutzer legt nur der Administrator an
  (**Benutzer** → **Neuer Benutzer** oder `POST /api/users`). Für einen öffentlich
  erreichbaren Server empfohlen; nach der Änderung `docker compose up -d` ausführen.
- **Andere Adresse:** Wird `ADMIN_EMAIL` später geändert, legt `hv:admin` ein Konto für
  die neue Adresse an. Das alte Konto bleibt als normaler Benutzer bestehen.

## Die Datei `.env`

Alle Einstellungen stehen in der Datei `.env` neben `docker-compose.yml`. Compose nutzt sie
auf zwei Wegen:

- **Compose selbst** liest daraus Port, Adresse, Image-Version und Profil (`APP_PORT`,
  `APP_BIND`, `HV_VERSION`, `COMPOSE_PROFILES`) und die Zugangsdaten für einen mitgelieferten
  Datenbank-Container.
- **Die Anwendung** bekommt alle Einträge als Umgebungsvariablen (`env_file`). Weitere
  Laravel-Einstellungen, etwa `MAIL_ENCRYPTION`, trägst du einfach dort ein. Die
  Compose-Datei muss dafür nicht geändert werden.

Nicht überschreiben lassen sich die Werte, die im Docker-Betrieb fest sind: `APP_ENV`
(production), `APP_DEBUG` (aus), Logs nach stderr sowie Sitzungen, Cache und Warteschlange
in der Datenbank.

**Port und Adresse:** Den Port auf dem Host änderst du bei `APP_PORT`, die Freigabe ins
Heimnetz mit `APP_BIND`:

```dotenv
APP_BIND=0.0.0.0
APP_PORT=9090
```

Danach ist die Anwendung zum Beispiel unter `http://hostname:9090` und unter
`http://<IP des Servers>:9090` erreichbar. `APP_URL` brauchst du dafür nicht, nur für Links
in E-Mails (siehe [Passwort vergessen](#administrator)).

Im Container lauscht nginx auf `0.0.0.0:8080`. Ein anderer Port im Container ist mit
`PORT` möglich (ab 1024), wird aber selten gebraucht. Der Port auf dem Host bleibt
`APP_PORT`.

Die Datei enthält Passwörter: nicht weitergeben und nicht einchecken. Werte ohne
Anführungszeichen schreiben, Kommentare immer in eigene Zeilen. Fehlt die Datei, bricht
`docker compose up` mit einer Meldung ab.

## Versionen und Updates

`HV_VERSION` in `.env` wählt das Image:

| Wert | Bedeutung |
|---|---|
| `v1.2.3` | genau diese Version (empfohlen) |
| `v1.2` bzw. `v1` | jeweils die neueste Version dieser Reihe |
| `latest` | die neueste veröffentlichte Version |
| `edge` | aktueller Entwicklungsstand von `main`, nur zum Testen |

Aktualisieren: Version in `.env` anpassen (oder bei `latest` unverändert lassen), dann:

```bash
docker compose pull
docker compose up -d
```

Die Migrationen laufen beim Start automatisch. Vorher eine Sicherung anlegen (siehe
unten).

**Seit dieser Version** ist der Port standardmäßig nur auf `127.0.0.1` freigegeben, und
nginx lauscht im Container auf 8080 statt 80. Beim Update deshalb die neue
`docker-compose.yml` herunterladen. Wer von anderen Geräten zugreift, ergänzt
`APP_BIND=0.0.0.0` in der `.env`. Eine eigene Compose-Datei mit `…:80` muss auf `…:8080`
geändert werden. Ein Volume aus früheren Versionen funktioniert weiter: Seine Dateien
gehören schon `www-data`.

`APP_URL` darf in der `.env` bleiben, wird aber nur noch für Links in E-Mails verwendet.
Sie muss mit `http://` oder `https://` beginnen und darf keinen Pfad enthalten, sonst
bricht der Start mit einer Meldung ab. Ohne `APP_URL` verschwindet „Passwort vergessen“.

## Image selbst bauen

Aus einem geklonten Repository, statt das Image herunterzuladen. Dort ist `.env` die
Datei der Entwicklungsumgebung, deshalb kommen die Docker-Einstellungen aus
`.env.docker`. Die Datei ist per `.gitignore` ausgeschlossen, und
[docker-compose.build.yml](../docker-compose.build.yml) lädt sie anstelle der `.env`:

```bash
cp .env.docker.example .env.docker      # bearbeiten
docker compose -f docker-compose.yml -f docker-compose.build.yml --env-file .env.docker up -d --build
```

## Datenbank wählen

Die Wahl trifft `DB_CONNECTION` in `.env`. Alle Varianten stehen auskommentiert
in [.env.docker.example](../.env.docker.example).

| Variante | `DB_CONNECTION` | Mitgelieferter Server | Weitere Angaben |
|---|---|---|---|
| SQLite (Standard) | `sqlite` | – | keine; Datei im `storage`-Volume |
| MariaDB | `mariadb` | `COMPOSE_PROFILES=mariadb`, `DB_HOST=mariadb` | `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| MySQL | `mysql` | – (eigener Server) | `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` |
| PostgreSQL | `pgsql` | `COMPOSE_PROFILES=postgres`, `DB_HOST=postgres` | `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, optional `DB_SSLMODE` |

- **Eigener Datenbankserver:** `COMPOSE_PROFILES` leer lassen und `DB_HOST` (sowie bei
  Bedarf `DB_PORT`) auf den Server setzen. Datenbank und Benutzer müssen dort schon
  existieren.
- **Standardports:** 3306 für MySQL/MariaDB, 5432 für PostgreSQL.
- **Root-Konto:** Der mitgelieferte MariaDB-Container bekommt ein zufälliges
  Root-Passwort. Die Anwendung braucht es nicht, deshalb steht es auch nirgends in der
  `.env`.
- **Start:** Der Container wartet bis zu `DB_WAIT_TIMEOUT` Sekunden (Standard 60) auf
  den Server und führt dann die Migrationen aus.
- **Wechsel:** Ein Wechsel der Datenbank überträgt keine Daten. Dafür im alten System
  ein Backup exportieren und im neuen importieren.
- **SQLite-Schreibmodus:** Standard ist `DB_JOURNAL_MODE=wal` mit
  `DB_SYNCHRONOUS=normal`. SQLite schreibt dann nicht nach jeder Änderung synchron auf
  den Datenträger – das macht vor allem auf Mini-PCs mit eMMC- oder SD-Speicher einen
  großen Unterschied. Bei einem Stromausfall können die letzten Sekunden an Änderungen
  fehlen, die Datenbank bleibt aber intakt. Wer das nicht möchte, setzt
  `DB_SYNCHRONOUS=full`. Liegt die Datei auf einem Netzlaufwerk (NFS, SMB), muss
  `DB_JOURNAL_MODE=delete` gesetzt werden. Neben `database.sqlite` liegen im WAL-Modus
  zeitweise `database.sqlite-wal` und `database.sqlite-shm`; sie gehören zur Datenbank.
- **Transaktionen:** Jede ändernde Anfrage wird als Ganzes gespeichert. Scheitert sie,
  bleibt nichts halb gespeichert.

## Was beim Start passiert

1. **Prüfen:** Die Einstellungen werden geprüft. Bei einem Fehler bricht der Start mit
   einer Meldung ab (`docker compose logs app`), etwa wenn `ADMIN_EMAIL` fehlt, die
   Datenbank unbekannt ist, Zugangsdaten fehlen, `PORT` ungültig ist oder
   `TRUSTED_PROXIES` ohne `APP_BIND=127.0.0.1` gesetzt ist. Der Container startet nie
   als root.
2. **Schlüssel:** Ohne `APP_KEY` wird einmalig ein Schlüssel erzeugt und unter
   `storage/app/.app_key` im Volume gespeichert. Er bleibt beim Neuerstellen des
   Containers erhalten.
3. **Migrationen:** Die Datenbankstruktur wird angelegt oder aktualisiert.
4. **Referenzdaten:** Standardkategorien, Standardvorlage und Themes werden ergänzt.
   Vorhandenes bleibt unverändert.
5. **Caches:** Konfiguration, Routen und Views werden zwischengespeichert. Nach
   Änderungen an `.env` genügt deshalb: `docker compose up -d`.

## Daten und Sicherung

| Volume | Inhalt |
|---|---|
| `storage` | hochgeladene Belege, Kopfbilder, Mietvertragsdokumente, Schlüssel, SQLite-Datenbank |
| `db-data` | Daten des MariaDB-Containers |
| `postgres-data` | Daten des PostgreSQL-Containers |

Sichere das `storage`-Volume und die Datenbank regelmäßig, oder nutze den
Backup-Export der Anwendung. Ein **verschlüsseltes Backup per Cronjob** auf dem Host,
ohne dass Token oder Passwort in `ps`, crontab oder Protokollen erscheinen, richtest du
mit [backup/hv-backup.sh](backup/README.md) ein. Ohne Netz geht es mit
`docker compose exec -T app php artisan backup:export > backup.zip` (ebenda, „Backup auf
dem Server“). Backups laufen im Hintergrund; den Worker startet der Container selbst.
Auf einem schwachen Gerät (z. B. Raspberry Pi) kann `BACKUP_QUEUE=false` ihn abschalten,
dann laufen Backups in der Anfrage selbst und eignen sich nur für kleine Datenmengen. Eine SQLite-Datei bei laufendem Container nur zusammen mit
`database.sqlite-wal` kopieren, oder den Container vorher anhalten. Ohne das `storage`-Volume (und damit ohne Schlüssel)
lassen sich verschlüsselte Daten nicht mehr lesen.

### Backups auf einer eigenen Platte

Hochgeladene und erzeugte Backups liegen standardmäßig im `storage`-Volume
(`storage/app/private/backups`). Während eines Imports oder Exports braucht die Anwendung
zeitweise ein Mehrfaches der Backup-Größe; bei großen Backups (bis `BACKUP_MAX_MB`,
Standard 8 GB) oder wenig Platz, z. B. auf der SD-Karte eines Raspberry Pi, gehört das
Arbeitsverzeichnis deshalb auf eine größere Platte:

1. Verzeichnis auf dem Host anlegen, das dem Benutzer `www-data` im Container (UID 33)
   gehört:

   ```bash
   sudo install -d -o 33 -g 33 -m 700 /mnt/platte/hv-backups
   ```

2. In `docker-compose.yml` beim Dienst `app` unter `volumes` die Vorlage
   `- /mnt/platte/hv-backups:/backup-work` einkommentieren (Host-Pfad anpassen).
3. In der `.env` `BACKUP_DIRECTORY=/backup-work` setzen und
   `docker compose up -d` ausführen.

Der Container ist schreibgeschützt (`read_only`): Ein `BACKUP_DIRECTORY` ohne
eingebundenes Verzeichnis oder ein Verzeichnis ohne Schreibrecht für UID 33 bricht den
Start mit einer Fehlermeldung ab. Die Anwendung verwaltet die Unterordner `exports`,
`uploads` und `work` selbst und räumt dort auf – eigene Dateien nicht hineinlegen. Für
Backups, die `php artisan backup:export --output=…` dauerhaft ablegen soll, ist die
getrennte Vorlage `./backups:/backups` gedacht.

## Sicherheit

- **Ohne root:** nginx, PHP-FPM und alle Befehle (auch `docker compose exec`) laufen als
  `www-data`. PHP-FPM ist nur für nginx im selben Container über `127.0.0.1` erreichbar.
- **Härtung in [docker-compose.yml](../docker-compose.yml):**
  - `no-new-privileges`: Kein Prozess kann sich nachträglich mehr Rechte holen, etwa
    über setuid-Programme.
  - `cap_drop: ALL`: Alle Linux-Capabilities (Teilrechte von root) sind entzogen.
  - `read_only`: Das Dateisystem des Containers ist schreibgeschützt. Beschreibbar sind
    nur das `storage`-Volume und `/tmp` sowie `bootstrap/cache` im Arbeitsspeicher.
    Niemand kann den Programmcode ändern.
- **Erreichbarkeit:** Standardmäßig ist der Port nur auf `127.0.0.1` freigegeben (siehe
  [Betriebsarten](#betriebsarten)).
- **Image:** Es enthält keine privaten Daten. `private-assets/`, `scripts/`, lokale
  Uploads, Datenbankdateien und `.env*` schließt [.dockerignore](../.dockerignore) aus.
- **PHP:** Nur `index.php` wird ausgeführt. Eine hochgeladene `.php`-Datei unter
  `/storage` liefert 404.
- **HTTPS:** Hinter einem Reverse Proxy mit HTTPS `SESSION_SECURE_COOKIE=true` und
  `TRUSTED_PROXIES` setzen (siehe [b)](#b-öffentlich-hinter-apache-mit-https)).
- **Sicherheitslücken:** Beim Bauen prüft `composer audit` die PHP-Pakete auf bekannte
  Lücken. Die veröffentlichten Images werden mit `FAIL_ON_AUDIT=true` gebaut: Bei einem
  Fund wird nichts veröffentlicht. Beim eigenen Bauen gibt es nur eine Warnung im
  Build-Log, es sei denn, du baust mit
  `docker compose -f docker-compose.yml -f docker-compose.build.yml build --build-arg FAIL_ON_AUDIT=true`.

## Einstellungen beim Bauen

| Build-Argument | Standard | Bedeutung |
|---|---|---|
| `PHP_VERSION` | `8.3` | PHP-Version des Basis-Images |
| `NODE_VERSION` | `22` | Node.js für den Frontend-Build |
| `DEBIAN_RELEASE` | `trixie` | Debian-Version des PHP-Images |
| `FAIL_ON_AUDIT` | `false` | Build bei bekannten Sicherheitslücken abbrechen |
| `APP_VERSION` | leer | Version in der Datei `VERSION` (Semantic Versioning); leer bleibt die Datei des Repositorys |

Die Version zeigt die App in der Fußzeile und im Profil („Über“); sie steht außerdem im
Backup (`app_version`), in den PDFs und in der ersten Zeile des Container-Logs. Mit
[docker-compose.build.yml](../docker-compose.build.yml) setzt du sie über die Umgebung
oder `APP_VERSION` in `.env.docker`, z. B. aus Git berechnet wie bei GitHub Actions:

```bash
APP_VERSION="$(sh .github/scripts/image-version.sh branch "" "$(git rev-parse HEAD)")" \
  docker compose -f docker-compose.yml -f docker-compose.build.yml --env-file .env.docker up -d --build
```

Die Adresse des Quellcodes im Profil ändert `HV_SOURCE_URL` (leer blendet den Link aus).

Upload-Grenzen (40 MB) stehen in [php/hausverwaltung.ini](php/hausverwaltung.ini) und
[nginx/default.conf](nginx/default.conf) und müssen zueinander passen.
