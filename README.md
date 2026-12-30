<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="public/images/logo/Hausverwaltung-Logo-dunkel-blau.svg">
    <img src="public/images/logo/hausverwaltung-logo-hell.svg" alt="Hausverwaltung" height="80">
  </picture>
</p>

# Hausverwaltung

Webanwendung zur Verwaltung von Mietimmobilien für private Vermieter und kleine
Eigentümergemeinschaften. Sie erfasst Mieter, Mietverträge, Rechnungen und tatsächliche
Buchungen, behält offene Zahlungen im Blick und erstellt die Betriebskostenabrechnung
als PDF nach einer frei gestaltbaren Vorlage.

Die Oberfläche ist auf Deutsch und Englisch verfügbar.

## Funktionen

- **Struktur:** Verwaltungsgruppen (z. B. eine Eigentümergemeinschaft), Häuser,
  Mieteinheiten (Wohnung, Garage, Stellplatz) und Abrechnungszeiträume.
- **Mieter und Mietverträge:**
  - Mietintervalle mit Kaltmiete und Vorauszahlungen, gekoppelte Verträge,
    Vertragsdokumente;
  - Mieteingänge werden dem richtigen Monat zugeordnet.
  - Forderungen (Nach- und Rückzahlungen) und Sondervorauszahlungen je
    Abrechnungszeitraum; eine korrigierte Abrechnung verlangt nur die offene Differenz.
- **Rechnungen und Kosten:**
  - einmalige und wiederkehrende Rechnungen mit Aufteilung auf Kostenkategorien und
    Betragsintervallen, Belege als PDF oder Bild (auch mehrere je Rechnung) – auch für
    Forderungen, Sondervorauszahlungen und Umbuchungen;
  - tatsächliche Abbuchungen werden dem passenden Termin zugeordnet, künftige
    Beträge prognostiziert.
- **Konten:** optionales Kontensystem mit Umbuchungen, Wartungsverträge.
- **Übersichten:** offene Zahlungen, nicht vollständig zugeordnete Buchungen, Ausgaben je
  Abrechnungszeitraum, Kontenübersicht und eine Steuerübersicht (Zuflussprinzip) mit
  Abschreibungen (AfA) aus dem Anlageverzeichnis.
- **Statistik:**
  - je Abrechnungszeitraum Ausgaben, gebuchte und offene Forderungen sowie Betriebskosten
    je m² und Monat;
  - Jahresabschluss nach Geldfluss je Verwaltungsgruppe und Benutzergruppe, mit
    Kontoabgleich.
- **Betriebskostenabrechnung:**
  - Umlageschlüssel nach Fläche, Personen, Mieteinheit oder individuell;
  - Leerstände, Nachzahlungen und Erstattungen;
  - PDF je Mietvertrag oder gesammelt als ZIP, Vorlagen mit Blade/HTML/CSS und
    Kopfbild, passend für DIN-5008-Fensterumschläge.
- **Benutzer und Gruppen:** Daten gehören Benutzergruppen, Mitglieder mit den Rollen
  Administrator oder Benutzer. Hochgeladene Dateien sind nur für Mitglieder abrufbar.
- **Backup:** Export und Import der eigenen Daten samt Dateien als ZIP, optional
  verschlüsselt mit AES-256. Große Backups (mehrere GB) laufen im Hintergrund und
  werden in Teilen hochgeladen; ein Import fügt hinzu oder ersetzt den alten Stand.
  Auch automatisch per Cronjob oder mit `php artisan backup:export`/`backup:import`
  auf dem Server, siehe [docker/backup](docker/backup/README.md).
- **REST-API:**
  - nahezu alle Funktionen über Tokens (Laravel Sanctum);
  - interaktive Dokumentation unter `/api-docs`;
  - Python-Client für Datenimport und Backup in [scripts/api-client](scripts/api-client/README.md);
  - `php artisan export:python <E-Mail>` exportiert die Daten eines Kontos als
    Datendatei für diesen Client (ZIP mit Belegen und Dokumenten), etwa um sie auf einen
    anderen Server oder in ein anderes Konto zu übertragen, siehe
    [Daten eines Kontos übertragen](scripts/api-client/README.md#daten-eines-kontos-übertragen).
- **Themes:** eigene Farbschemata per CSS.

Die Bedienung beschreibt die [Bedienungsanleitung](resources/docs/anleitung.md). Sie ist
in der Anwendung unter **Hilfe** erreichbar. Das fachliche Konzept steht in
[Konzept.md](Konzept.md).

## Schnellstart mit Docker

Der einfachste Weg für den Betrieb. Ein fertiges Image für amd64 und arm64 (z. B.
Raspberry Pi) liegt in der
[GitHub Container Registry](https://github.com/TheAkki/Hausverwaltung/pkgs/container/hausverwaltung),
Klonen und Bauen sind nicht nötig. Die Datenbank ist wählbar: SQLite, MySQL/MariaDB oder
PostgreSQL.

```bash
mkdir hausverwaltung && cd hausverwaltung
curl -fsSLO https://raw.githubusercontent.com/TheAkki/Hausverwaltung/main/docker-compose.yml
curl -fsSL -o .env https://raw.githubusercontent.com/TheAkki/Hausverwaltung/main/.env.docker.example
# .env bearbeiten: mindestens ADMIN_EMAIL, empfohlen eine feste HV_VERSION
docker compose up -d
```

Das Konto des Administrators legst du mit
`docker compose exec -u www-data app php artisan hv:admin` an. Der Befehl zeigt einmalig
ein Startpasswort, mit dem du dich unter http://localhost:8080 anmeldest. Standardmäßig ist
die Anwendung nur auf diesem Rechner erreichbar. Für das Heimnetz (`APP_BIND=0.0.0.0`) oder
den öffentlichen Betrieb hinter Apache mit HTTPS stehen beide Varianten fertig in der
`.env`. Alle Einstellungen, Datenbankvarianten und Hinweise zu Sicherung und Sicherheit
stehen in [docker/README.md](docker/README.md).

## Installation ohne Docker

### Voraussetzungen

- PHP 8.3 oder neuer mit den Erweiterungen `gd`, `intl`, `mbstring`, `zip`, `bcmath` und
  `pdo_sqlite`. Für einen Datenbankserver zusätzlich `pdo_mysql` oder `pdo_pgsql`.
- [Composer](https://getcomposer.org) 2
- Node.js 22 (mindestens 20.19) mit npm
- Datenbank: SQLite (Standard), MySQL/MariaDB oder PostgreSQL
- Optional für die Quellcode-Dokumentation (`php artisan docs:api`): Doxygen und
  Graphviz. Ohne sie überspringen die Tests den betreffenden Fall.

### Einrichten

```bash
git clone https://github.com/TheAkki/Hausverwaltung.git
cd Hausverwaltung
composer run setup
```

`composer run setup` installiert die Abhängigkeiten, legt die `.env` an, erzeugt den
Anwendungsschlüssel, richtet die Datenbank ein und baut die Oberfläche.

Danach in der `.env` mindestens setzen:

```dotenv
ADMIN_EMAIL=deine.adresse@example.org   # dieses Konto ist der Administrator
```

`APP_URL` ist optional: Die Anwendung erzeugt nur relative Links und funktioniert unter
jeder Adresse. Gebraucht wird sie nur für Links in E-Mails; ohne sie gibt es kein
„Passwort vergessen“.

Administrator anlegen (zeigt einmalig ein Startpasswort, das beim ersten Login geändert
werden muss; mit `--reset-password` ein neues für ein vorhandenes Konto):

```bash
php artisan hv:admin
```

Ist die Anwendung öffentlich erreichbar, die Selbstregistrierung abschalten. Dann legt
nur der Administrator neue Benutzer an (Benutzerverwaltung oder `POST /api/users`), und
`/register` antwortet mit 404:

```dotenv
HV_REGISTRATION_ENABLED=false
```

Datenbankserver statt SQLite: `DB_CONNECTION` (`mysql`, `mariadb` oder `pgsql`) sowie
`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` und `DB_PASSWORD` eintragen, dann
`php artisan migrate`.

Referenzdaten anlegen (Standardkategorien, Standardvorlage, Themes):

```bash
php artisan db:seed --class=CostCategorySeeder
php artisan db:seed --class=BillingTemplateSeeder
php artisan db:seed --class=ThemeSeeder
```

> `php artisan db:seed` ohne `--class` ist für die Entwicklung gedacht. Es legt
> zusätzlich das Konto für `ADMIN_EMAIL` mit Startpasswort an (wie `hv:admin`; gibt es
> es schon, bricht `db:seed` ab) und liest Testdaten aus `private-assets/seeddata.yaml`.
> Auf einem erreichbaren Server nicht verwenden.

Daten zurücksetzen, ohne die Benutzer anzufassen: `php artisan hv:reset-data` löscht nach
einer Rückfrage alle Fachdaten (Verwaltungsgruppen, Mieter, Rechnungen, Konten,
Kategorien, Vorlagen …), alle gemeinsamen Gruppen und fremde Mitglieder persönlicher
Gruppen. Benutzer samt Passwort, Anmeldungen, API-Tokens, Themes und die persönliche
Gruppe jedes Benutzers bleiben. Danach ist die Datenbank leer wie nach
`migrate:fresh`; geseedet wird nichts, auch keine Referenzdaten (die Befehle oben legen
sie wieder an). Zum Schluss löscht der Befehl die nun unbenutzten Dateien
(`files:prune`, ohne Mindestalter).

```bash
php artisan hv:reset-data --pretend   # nur anzeigen, was gelöscht würde
php artisan hv:reset-data             # mit Rückfrage; --force ohne Rückfrage
php artisan hv:reset-data --seed      # danach Referenzdaten und Seed-Datei wie db:seed,
                                      # aber ohne Administrator; vorhandene Benutzer
                                      # (gleicher Name) behalten ihr Passwort
```

Das Löschen läuft in einer Transaktion: Schlägt es fehl, bleibt alles, wie es war.
Schlägt erst `--seed` fehl, sind die Daten trotzdem gelöscht. Vorher am besten die
Anwendung anhalten oder `php artisan down` ausführen und die Datenbank sichern.

### Starten

Für die Entwicklung (Webserver, Vite und Log-Anzeige zusammen):

```bash
composer run dev
```

Im Betrieb zeigt ein Webserver (nginx oder Apache mit PHP-FPM) auf den Ordner `public/`.
Ein Beispiel für nginx liegt in [docker/nginx/default.conf](docker/nginx/default.conf)
(statt der `include`-Zeile für den Port z. B. `listen 80;` eintragen). Steht ein Reverse
Proxy davor, trägst du seine Adresse in `TRUSTED_PROXIES` ein (z. B. `127.0.0.1`), damit
die Anwendung die echte IP des Browsers und HTTPS erkennt.
Für die PDF-Abrechnung muss `storage/` für den Webserver beschreibbar sein.

Hochgeladene Dateien (Belege, Mietvertragsdokumente, Kopfbilder) liegen unter
`storage/app/private` und werden nur nach einer Berechtigungsprüfung ausgeliefert. Eine
andere Disk lässt sich mit `HV_FILES_DISK` wählen, aber nie die öffentliche (`public`).
Dateien einer älteren Installation, die noch unter `storage/app/public` liegen, zieht
`php artisan migrate` automatisch um.
Dateien, auf die kein Datensatz mehr verweist (z. B. nach `migrate:fresh --seed`), löscht
`php artisan files:prune` nach einer Rückfrage; `--pretend` zeigt sie nur an, `--force`
löscht ohne Rückfrage. Dateien unter 60 Minuten Alter bleiben (`--min-age` ändert das).

## Entwicklung

### Tests und Prüfungen

```bash
composer test                       # PHP-Tests (PHPUnit)
npm test                            # JavaScript-Tests
vendor/bin/pint --test              # Code-Stil PHP
composer audit && npm audit         # bekannte Sicherheitslücken

cd scripts/api-client               # Python-Client
python3 -m unittest discover -s tests -t .
flake8 .
```

### Screenshots der Bedienungsanleitung

```bash
DOCS_CHROMIUM=/snap/bin/chromium php artisan docs:screenshots
```

Der Befehl rendert die wichtigsten Seiten mit frei erfundenen Beispieldaten auf einer
eigenen Datenbank im Speicher – deine Daten bleiben unberührt – und fotografiert sie mit
Chromium im Headless-Modus ab. Die Bilder landen in `resources/docs/screenshots` und
gehören ins Repository; `php artisan docs:generate` kopiert sie zur Anleitung.

### Logo und Favicon

Logo und App-Icon liegen als SVG unter `public/images/logo`; welche Dateien gelten, steht
in [config/branding.php](config/branding.php). Für Programme, die kein SVG lesen (ältere
Browser, Lesezeichen, „Zum Home-Bildschirm“ auf iPhone und iPad), liegen daraus erzeugte
Rastergrafiken unter `public/favicon.ico` und `public/apple-touch-icon.png`. Nach einem
Wechsel des App-Icons neu erzeugen und mit einchecken:

```bash
php artisan branding:icons
```

Der Befehl braucht [Inkscape](https://inkscape.org) und ImageMagick (`convert`); andere
Programmpfade über `BRANDING_INKSCAPE` und `BRANDING_IMAGEMAGICK`.

### Version veröffentlichen

1. In [CHANGELOG.md](CHANGELOG.md) den Abschnitt „Unveröffentlicht“ in die neue Version
   umbenennen.
2. Taggen und pushen:

   ```bash
   git tag v1.0.0
   git push origin v1.0.0
   ```

GitHub Actions führt alle Tests aus, baut das Image auf GitHub-Servern für amd64 und
arm64 und veröffentlicht es als `ghcr.io/theakki/hausverwaltung` mit den Tags `v1.0.0`,
`v1.0`, `v1` und `latest`. Jeder Push auf `main` erzeugt zusätzlich das Testimage
`edge`. Details: [.github/workflows/docker-publish.yml](.github/workflows/docker-publish.yml).

Die Version, die die App anzeigt (`/api/version`), setzt der Build selbst: aus dem Tag
und dem Bauzeitpunkt in UTC, z. B. `1.0.0+20261223T1030Z`, bei `edge` aus der Commit-ID,
z. B. `0.0.0-ga1b2c3d+20261223T1030Z`. Die Datei `VERSION` im Repository gilt nur für
die Entwicklung und für selbst gebaute Images ohne `APP_VERSION` (siehe
[docker-compose.build.yml](docker-compose.build.yml)). Die Version erscheint nach dem
Anmelden in der Fußzeile und im Profil unter „Über“, steht als `app_version` im Backup,
im Creator-Feld der PDFs und beim Containerstart im Log.

### Mitwirken

Beiträge sind willkommen. Hinweise zu Code-Konventionen, Tests und Lizenz stehen in
[CONTRIBUTING.md](CONTRIBUTING.md), Sicherheitslücken bitte gemäß
[SECURITY.md](SECURITY.md) melden. Änderungen je Version stehen im
[CHANGELOG.md](CHANGELOG.md).

## Lizenz

Copyright (C) 2026 The Akki

Dieses Programm ist freie Software. Du kannst es unter den Bedingungen der GNU General
Public License, wie von der Free Software Foundation veröffentlicht, weitergeben und/oder
verändern, entweder gemäß Version 2 der Lizenz oder (nach deiner Wahl) jeder späteren
Version.

Die Veröffentlichung dieses Programms erfolgt in der Hoffnung, dass es dir von Nutzen sein
wird, aber OHNE IRGENDEINE GARANTIE, sogar ohne die implizite Garantie der MARKTREIFE oder
der VERWENDBARKEIT FÜR EINEN BESTIMMTEN ZWECK. Details findest du in der GNU General
Public License.

Den vollständigen Lizenztext (englisch, rechtlich maßgeblich) enthält die Datei
[LICENSE](LICENSE). SPDX-Kennung: `GPL-2.0-or-later`.

Die Anwendung nutzt Komponenten anderer Autoren unter eigenen Lizenzen, darunter mPDF
(GPL-2.0-only). Die Übersicht steht in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md).

**Hinweis:** Die Software ersetzt keine steuerliche oder rechtliche Beratung. Prüfe
Betriebskostenabrechnungen und Steuerübersichten vor der Verwendung.
