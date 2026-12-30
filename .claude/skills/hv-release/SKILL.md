---
name: hv-release
description: Prüfen, ob der aktuelle Stand der Hausverwaltung bau- und releasefähig ist, bevor ein Versions-Tag gesetzt wird – Abhängigkeiten aktuell (composer/npm outdated, Sicherheitsmeldungen, GitHub-Actions, Supportende von PHP/Node/Debian im Dockerfile), Lizenzen GPL-2.0-verträglich und THIRD-PARTY-NOTICES aktuell, keine privaten Dateien im Repository, CHANGELOG gefüllt, alle Tests auf einem frischen Checkout grün und das Docker-Image baut und startet. Verwende diesen Skill immer, wenn der Nutzer „ist die Version releasefähig/baufähig?“, „können wir taggen/veröffentlichen?“, „Release vorbereiten“, „sind die Abhängigkeiten aktuell?“, „Release-Check“, „passt alles für v1.x?“ oder Ähnliches sagt – auch wenn er den Skill nicht nennt.
---

# Release-Check der Hausverwaltung

Ein Release ist ein Tag `vX.Y.Z` auf `main` (README, „Version veröffentlichen“).
`docker-publish.yml` führt dann `tests.yml` aus und veröffentlicht das Image – ohne es
vorher zu starten und ohne Lizenzen, veraltete Pakete oder Supportenden zu prüfen.
Dieser Skill prüft alles davor. Er **ändert nichts**: kein Update, kein Commit, kein
Tag (AGENTS.md). Vorschläge macht er im Bericht, der Nutzer entscheidet.

Alle Befehle im Projektverzeichnis (`git rev-parse --show-toplevel`).

## Ablauf

Schritt 1–2 dauern Sekunden; 3 und 4 je mehrere Minuten und laufen nacheinander
(beide brauchen viel CPU) im Hintergrund mit `run_in_background` – auf die Meldung
warten, nicht mit `sleep` pollen. Schritt 1 und 2 währenddessen erledigen.

### 1. Schnellprüfung

```bash
python3 .claude/skills/hv-release/scripts/release_check.py
```

| Prüfung | was | Fehler (Blocker) | Warnung |
|---|---|---|---|
| `git` | Branch, Arbeitsstand, Abstand zu `origin/main`, letzter Tag | – | nicht auf `main`, nicht eingecheckt, hinter `origin` |
| `privat` | `private-assets/`, `meine_daten/`, `Entwicklungsprotokoll.md`, `.env`, `hv-datenpflege` … nicht getrackt | getrackt | – |
| `changelog` | Abschnitt „Unveröffentlicht“ | Datei fehlt | leer trotz Commits |
| `composer` | `composer outdated --locked --direct` | – | Update im Versionsbereich, aufgegeben |
| `npm` | `npm outdated`, Stand aus `package-lock.json` | – | Update im Versionsbereich |
| `actions` | Hauptversion jeder `uses:` gegen das neueste Release | – | ältere Hauptversion |
| `laufzeit` | `ARG`s im Dockerfile gegen `tests.yml`, `composer.json`, endoflife.date | Support beendet, PHP unter Mindestversion | Supportende in ≤ 180 Tagen, CI testet andere Version |
| `lizenzen` | `composer licenses --no-dev`, Frontend-Tabelle | nur AGPL/SSPL/proprietär | Apache-2.0, MPL, GPL-3.0-only, unbekannt; NOTICES veraltet |

Neue Hauptversionen sind nur ein **Hinweis**: Sie brauchen eine Entscheidung und
Anpassungen, keinen Automatismus.

Optionen: `--nur git,privat`, `--offline` (keine Abfragen ins Netz), `--kein-fetch`,
`--json`. Exit 0 = kein Fehler, 1 = Fehler.

Nur öffentliche Adressen werden abgefragt (endoflife.date, api.github.com ohne
Anmeldung, Paketquellen) – nie mit Projekt- oder Nutzerdaten.

### 2. Sicherheitsmeldungen

```bash
.claude/skills/hv-buildumgebung/scripts/audit-fix.sh      # nur prüfen, ohne --beheben
```

Eine Meldung ist ein Blocker: Die CI bricht daran ab. Beheben nur nach Rückfrage
(`--beheben`, Details im Skill `hv-buildumgebung`).

### 3. Alle Tests auf einem frischen Checkout

```bash
.claude/skills/hv-buildumgebung/scripts/ci-build.sh --rev HEAD --weiter
```

Genau die Schritte aus `tests.yml` in einer leeren Umgebung (ca. 5 Minuten, Bash-`timeout`
600000 oder Hintergrund). Hat der Nutzer noch nicht eingecheckte Änderungen, die ins
Release sollen, zusätzlich `--arbeitsstand` bauen und das im Bericht sagen – das
Release selbst ist immer der Commit. Fehler eingrenzen wie im Skill `hv-buildumgebung`.
Die Testzahlen für den Bericht stehen hinter „grün“ in der Zusammenfassung (z. B.
`php-tests grün (2870 passed (9100 assertions))`).

### 4. Docker-Image bauen und starten

```bash
.claude/skills/hv-release/scripts/docker-smoke.sh            # Commit HEAD
.claude/skills/hv-release/scripts/docker-smoke.sh --arbeitsstand
```

Baut wie `docker-publish.yml` (`FAIL_ON_AUDIT=true`, `APP_VERSION`) aus den
eingecheckten Dateien (`git archive`), startet den Container gehärtet wie
`docker-compose.yml` (read-only, `cap-drop ALL`, tmpfs) mit SQLite und
`admin@example.invalid` auf `127.0.0.1` mit zufälligem Port und prüft `/up`, `/login`
und die Datei `VERSION` (`0.0.0-releasecheck.g<commit>`, mit `--arbeitsstand`
zusätzlich `.arbeitsstand`, damit das Image nicht als der Commit durchgeht).
Container, Volume und Image werden danach gelöscht
(`--behalten` lässt das Image stehen). Gebaut wird nur für die eigene Plattform; die
CI baut zusätzlich arm64. Dauer beim ersten Mal ca. 5–10 Minuten (PHP-Erweiterungen),
danach aus dem Cache schneller.

Fehlt Docker oder läuft der Daemon nicht: Schritt im Bericht als „nicht geprüft“
nennen, nicht als grün.

## Bewertung

- **Releasefähig**: kein Fehler in 1, keine Meldung in 2, 3 und 4 grün.
- **Mit Warnungen**: der Nutzer kann taggen, sollte aber die Warnungen kennen. Offene
  Updates im Versionsbereich vor einem Release besser einspielen: dann 3 und 4 erneut.
- **Nicht releasefähig**: ein Fehler, eine offene Sicherheitsmeldung oder ein roter
  Schritt in 3/4.

## Was der Skill nicht selbst tut (Rückfrage)

- **Updates einspielen**: Vorschlag „`composer update <pakete> --with-dependencies`“
  bzw. „`npm update <pakete>`“ für die Updates im Versionsbereich nennen. Erst nach
  Zustimmung ausführen, danach Schritt 1–4 erneut und die geänderten Lock-Dateien
  nennen. Neue Hauptversionen (`composer.json`/`package.json` ändern), Wechsel der
  Node- oder PHP-Version im Dockerfile und in `tests.yml`, neue Action-Hauptversionen:
  nur einzeln nach Rückfrage, mit Hinweis auf die Release Notes.
- **THIRD-PARTY-NOTICES.md** veraltet: Vorschlag machen (`composer licenses --no-dev`,
  Frontend-Versionen aus `package-lock.json`), nach Zustimmung die Tabellen anpassen.
- **Lizenzwarnungen** sind eine rechtliche Abwägung des Nutzers, keine Entscheidung des
  Agenten. Apache-2.0 gilt nach Ansicht der FSF als unverträglich mit GPL-2.0-only
  (mPDF); ob das für ein Paket zutrifft (z. B. getrenntes Programm im Browser statt
  Teil desselben Werks), entscheidet der Nutzer. Entscheidet er sich, ein Paket
  zu akzeptieren, kommt es mit Begründung in
  `.claude/skills/hv-release/assets/lizenz-ausnahmen.json`:

  ```json
  [{"paket": "<name>", "lizenz": "<Lizenz wie in composer/npm>", "begruendung": "<warum verträglich>"}]
  ```

  Die Ausnahme gilt nur, solange die Lizenz gleich bleibt. Keine Ausnahme ohne
  ausdrückliche Zustimmung eintragen.
- **CHANGELOG umbenennen, VERSION, Tag, Push**: Das macht der Nutzer selbst (README,
  „Version veröffentlichen“). Auf Wunsch die nächste Versionsnummer vorschlagen
  (Semantic Versioning: neue Funktionen → Minor, nur Fehlerbehebungen → Patch, bei
  `0.x` darf ein Minor inkompatibel sein).

## Regeln

- `private-assets` nie lesen oder schreiben; die Prüfung `privat` liest nur
  `git ls-files`.
- Nichts committen, nichts taggen, nichts pushen.
- Ändert sich `tests.yml` oder `docker-publish.yml` (neue Build-Argumente, andere
  Härtung in `docker-compose.yml`), `docker-smoke.sh` nachziehen. Neue private Pfade
  in `.gitignore` auch in `PRIVATE_PATHS` von `release_check.py` aufnehmen.
- Tests des Prüfskripts: `cd .claude/skills/hv-release/scripts && python3 -m unittest
  test_release_check && python3 -m flake8 --max-line-length=130 .`; die Zahlen in
  `ci-build.sh` testet `test_step_summary` im Skill `hv-buildumgebung`.

## Bericht

Eine Tabelle je Bereich mit Ampel (grün / Warnung / Fehler / nicht geprüft), darunter
die konkreten Funde mit Zahlen (z. B. „PHP 2870 Tests grün“, „5 composer-Updates im
Versionsbereich: …“), dann das Gesamturteil und eine kurze, nach Wichtigkeit
geordnete Liste von Vorschlägen mit der Frage, welche davon umgesetzt werden sollen.
Gebauten Stand nennen (Commit-ID oder Arbeitsstand).
