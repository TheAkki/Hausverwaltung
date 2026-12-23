---
name: hv-testserver
description: Lokalen Testserver der Hausverwaltung starten, prüfen und wieder stoppen – Webserver (php artisan serve), Queue, Log-Anzeige (pail) und Vite gemeinsam über „composer run dev“, mit Vorprüfung (.env, vendor, node_modules, offene Migrationen, belegte Ports), Warten auf die Bereitschaft und einem Abruf der Startseite. Verwende diesen Skill immer, wenn der Nutzer „starte (bitte) den Testserver“, „starte den Server/die App“, „fahr den Dev-Server hoch“, „läuft der Server?“, „stoppe/beende den Testserver“, „starte den Server neu“ oder Ähnliches sagt – auch wenn er den Skill nicht nennt.
---

# Testserver starten, prüfen, stoppen

Der Testserver ist die Entwicklungsumgebung aus `composer.json` (Skript `dev`):
`php artisan serve`, `queue:listen`, `pail` und `npm run dev` laufen zusammen unter
`concurrently` mit `--kill-others`. Stirbt ein Teil, stirbt alles.

Die Adressen kommen aus der Umgebung, nicht aus diesem Skill: der Webserver aus
`APP_URL` in `.env` (üblich `http://localhost:8000`), Vite meldet seine Adresse in der
Ausgabe (üblich `http://localhost:5173`). Gib dem Nutzer immer die Adressen weiter,
die die Ausgabe tatsächlich nennt: `php artisan serve` weicht bei belegtem Port
stillschweigend auf den nächsten freien aus (8001, 8002 …).

## 1. Vorprüfung

Im Projektverzeichnis (`git rev-parse --show-toplevel`):

```bash
test -f .env || echo "FEHLT: .env (cp .env.example .env && php artisan key:generate)"
test -d vendor || echo "FEHLT: vendor (composer install)"
test -d node_modules || echo "FEHLT: node_modules (npm install)"
php artisan migrate:status --pending 2>&1 | tail -n +1
ss -ltnp 2>/dev/null | grep -E ':(8000|5173)\b' || echo "Ports 8000/5173 frei"
```

- Fehlt `.env`, `vendor` oder `node_modules`: nicht selbst installieren, sondern dem
  Nutzer den Befehl nennen und fragen – das lädt Abhängigkeiten aus dem Netz.
- Offene Migrationen: melden und fragen, ob `php artisan migrate` laufen soll. Nie
  `migrate:fresh`, `db:seed` oder Ähnliches ungefragt – die Entwicklungsdatenbank kann
  Daten des Nutzers enthalten (Seeden ist Sache des Skills `hv-datenpflege`).
- Port belegt: nachsehen, ob es schon ein laufender Testserver ist (Startseite abrufen,
  siehe 3.). Läuft er, nicht doppelt starten, sondern die Adresse melden. Ist es ein
  fremder Prozess, nicht beenden, sondern dem Nutzer sagen, welcher Prozess den Port hält.

## 2. Starten

Im Hintergrund starten, damit die Sitzung weiterarbeiten kann – Bash mit
`run_in_background: true`, kein `&`, kein `nohup`:

```bash
composer run dev
```

Die Task-ID merken: nur über sie wird der Server später wieder gestoppt.

## 3. Bereitschaft prüfen

Bis zu 30 Sekunden auf die Startseite warten und dann die Ausgabe nach den Adressen
durchsuchen (Zeilen `Server running on [...]` und Vites `Local:`):

```bash
URL=$(grep -E '^APP_URL=' .env | cut -d= -f2-)
for i in $(seq 1 30); do
  [ "$(curl -s -o /dev/null -w '%{http_code}' "$URL/")" = 200 ] && break
  sleep 1
done
curl -s -o /dev/null -w 'Startseite: %{http_code}\n' "$URL/"
grep -E 'Server running|Local:|ERROR|Exception' <Ausgabedatei der Task> | head
```

Antwortet die Startseite nicht mit 200, die Ausgabedatei lesen und den Fehler melden,
statt blind neu zu starten. Häufige Ursachen: fehlender `APP_KEY`, nicht beschreibbares
`storage/`, eine Datenbank, die noch nicht migriert ist, ein belegter Vite-Port.

Wurde gerade etwas Sichtbares geändert (Logo, CSS, Favicon), die betroffene Datei
zusätzlich abrufen (`curl -s -o /dev/null -w '%{http_code} %{content_type}'`) und den
Nutzer auf Strg+Shift+R hinweisen – Browser halten Favicons hartnäckig im Cache.

## 4. Melden

Kurz und auf Deutsch: Adresse des Webservers, Adresse von Vite, Ergebnis der
Startseiten-Prüfung, dass er im Hintergrund weiterläuft, bis der Nutzer ihn stoppen
lässt. Keine Zugangsdaten nennen oder erfinden.

## Stoppen und Neustarten

- Stoppen nur den selbst gestarteten Server, über seine Task-ID (TaskStop). Keine
  Prozesse per `pkill php`, `killall node` o. Ä. beenden – das trifft auch Fremdes.
- Ist die Task-ID nicht mehr bekannt (neue Sitzung), dem Nutzer die PIDs aus
  `ss -ltnp` nennen und fragen, statt selbst zu beenden.
- Neustart = stoppen, kurz prüfen, dass die Ports frei sind, dann ab Schritt 2.
- Seeden (`migrate:fresh`, `db:seed`) bei laufendem Server kollidiert mit SQLite:
  Anfragen und Seeder scheitern mit „database is locked“, der Seed bricht womöglich
  mittendrin ab. Vor dem Seeden den Server stoppen, danach neu starten.
- Endet die Hintergrund-Task unerwartet, die letzten Zeilen der Ausgabe lesen: Wer
  zuerst `exited with code SIGTERM` meldet, wurde von außen beendet (z. B. vom Nutzer
  oder einer anderen Sitzung). Dann nicht von selbst neu starten, sondern melden und
  fragen.
- Nach Änderungen an `.env` oder `config/` reicht ein Neustart; `php artisan
  config:clear` nur, wenn eine Konfiguration zwischengespeichert ist
  (`bootstrap/cache/config.php` vorhanden).
