---
name: hv-buildumgebung
description: Eine frische Build-Umgebung der Hausverwaltung genau wie in der CI (.github/workflows/tests.yml) bauen und alle Prüfungen darin laufen lassen – Klon eines Commits oder des Arbeitsstands, composer install, composer/npm audit, Pint, Frontend-Build, .env aus .env.example, PHP-, JavaScript- und Python-Tests, flake8 – in einer leeren Shell-Umgebung, damit nichts aus der eigenen .env oder Shell hineinwirkt. Verwende diesen Skill immer, wenn die CI (GitHub Actions) rot ist, lokal aber alles grün, wenn der Nutzer einen Link auf einen fehlgeschlagenen Actions-Lauf schickt, „ich bekomme diesen Fehler“ zu einem CI-Job sagt, „bau eine Buildumgebung“, „prüfe den Stand wie die CI“, „läuft das auf einem frischen Checkout?“, „sind die Pakete aktuell / sicher?“ oder Ähnliches – auch wenn er den Skill nicht nennt. Prüft vor jedem „grün“ auch die Abhängigkeiten auf neue Sicherheitsmeldungen (composer/npm audit) und hebt betroffene Pakete gezielt an, damit die CI nicht an veralteten Paketen scheitert.
---

# Build-Umgebung wie in der CI

Lokal grüne Tests sagen wenig darüber, ob die CI grün wird. Die CI startet bei null:
frischer Checkout, `.env` aus `.env.example` (z. B. `ADMIN_EMAIL` leer), keine
nicht eingecheckten Dateien, kein `storage`-Inhalt, keine Umgebungsvariablen der
eigenen Shell, PHP ohne Abdeckung. Das Skript baut genau so eine Umgebung in einem
`mktemp`-Verzeichnis und arbeitet die Schritte aus `tests.yml` der Reihe nach ab.

## 0. Immer zuerst: veraltete Pakete mit Sicherheitsmeldung

Die CI bricht schon im Schritt „Bekannte Sicherheitslücken“ ab, wenn
`composer audit --locked` oder `npm audit --omit=dev` etwas melden – noch vor allen
Tests. Neue Meldungen erscheinen **täglich**: Ein Stand, der gestern grün war, kann
heute rot sein, ohne dass sich Code geändert hat. Deshalb vor jedem „alles grün“,
vor jedem Bericht „CI sollte durchlaufen“ und immer, wenn eine Arbeit
`composer.json`/`package.json` berührt hat, im **Projektordner** prüfen:

```bash
.claude/skills/hv-buildumgebung/scripts/audit-fix.sh            # nur prüfen (Exit 0 = sauber)
.claude/skills/hv-buildumgebung/scripts/audit-fix.sh --beheben  # betroffene Pakete anheben
```

- `--beheben` hebt **nur** die gemeldeten Pakete an (`composer update <pakete>
  --with-dependencies`, `npm audit fix --omit=dev` ohne `--force`) und zeigt die
  geänderten Versionen aus `composer.lock`. Kein pauschales `composer update`:
  das zieht ungeprüft viele Pakete nach.
- Danach die betroffenen Prüfungen wiederholen (mindestens die volle PHP-Suite bzw.
  `npm test`, siehe `hv-tests`) und die Änderung an `composer.lock` /
  `package-lock.json` im Bericht nennen – der Nutzer checkt sie selbst ein.
- Bleibt eine Meldung offen (kein Update im erlaubten Versionsbereich von
  `composer.json`, Major-Update nötig, `npm audit fix --force`) oder meldet das
  Skript ein **aufgegebenes Paket** (abandoned): nicht selbst die Version in
  `composer.json`/`package.json` hochsetzen oder ersetzen, sondern dem Nutzer die
  Meldung, den Schweregrad und den Vorschlag nennen und fragen (AGENTS.md: keine
  neuen Abhängigkeiten ohne Begründung).
- Lokal ist Composer oft älter als in der CI (dort die jeweils aktuelle Version);
  das Skript zeigt die Version an. Neuere Versionen können strenger prüfen. Wenn
  lokal grün, CI aber rot im Audit: Meldung im CI-Schritt suchen (Schritt-Liste
  unten) und das genannte Paket gezielt mit `--beheben` bzw. `composer update
  <paket> --with-dependencies` anheben.

## 1. CI-Fehler eingrenzen

1. **Welcher Schritt?** Ohne `gh` und ohne Anmeldung sind die Job-Logs nicht lesbar,
   die Schritte aber schon (öffentliches Repository):

   ```bash
   curl -s https://api.github.com/repos/<besitzer>/<repo>/actions/jobs/<job-id> \
     | python3 -c "import sys,json;d=json.load(sys.stdin);print(d['name'],d['conclusion'],d['head_sha']);[print(s['number'],s['name'],s['conclusion']) for s in d['steps']]"
   ```

   Die Job-ID steht im Link hinter `/job/`. `head_sha` ist der gebaute Commit.
   Annotationen (oft nur „exit code 2“): `…/check-runs/<job-id>/annotations`.
2. **Stand bauen:** den Commit aus `head_sha` bauen, nicht den Arbeitsstand – nur so
   lässt sich der CI-Fehler sicher nachstellen:

   ```bash
   .claude/skills/hv-buildumgebung/scripts/ci-build.sh --rev <head_sha>
   ```

3. **Ursache suchen**, wenn der Schritt auch hier scheitert. Häufige Ursachen:
   - **Audit** (`composer audit --locked`, `npm audit --omit=dev`): neue
     Sicherheitsmeldung zu einem Paket – siehe Abschnitt 0, `audit-fix.sh --beheben`.
   - **Test hängt an der lokalen `.env`**, z. B. `config('app.admin_email')` ohne
     eigenen Wert im Test. Abhilfe wie in den übrigen Tests: im `setUp`
     `config(['app.admin_email' => self::ADMIN_EMAIL])` mit einer Konstante
     auf einer reservierten Test-Domain.
   - **Datei nicht eingecheckt** oder über `.gitignore` ausgeschlossen: lokal da,
     im Klon nicht. `git status --short --ignored` zeigt Kandidaten.
4. **Korrektur prüfen:** mit `--arbeitsstand` den geänderten, noch nicht
   eingecheckten Stand bauen; erst wenn er komplett grün ist, „CI sollte grün
   werden“ melden. Nichts committen (AGENTS.md) – der Nutzer checkt selbst ein.

## 2. Das Skript

```bash
.claude/skills/hv-buildumgebung/scripts/ci-build.sh [--rev <commit>] [--arbeitsstand] [--weiter] [--behalten] [--nur <schritte>]
```

| Option | Wirkung |
|---|---|
| `--rev <commit>` | diesen Commit bauen (Standard `HEAD`) |
| `--arbeitsstand` | eingecheckte und neue, nicht ignorierte Dateien des Arbeitsordners bauen |
| `--weiter` | nach einem Fehler weitermachen (die CI bricht beim ersten ab) |
| `--behalten` | Umgebung nicht löschen, Pfad wird ausgegeben – zum Nachforschen |
| `--nur a,b` | nur diese Schritte (nötige Vorstufen laufen automatisch mit) |

Schritte in CI-Reihenfolge: `composer`, `audit-php`, `pint`, `build`, `audit-npm`,
`prepare`, `php-tests`, `js-tests`, `python-tests`, `python-lint`.

- Ein Komplettlauf dauert etwa 5 Minuten (die PHP-Suite allein 3). Im Vordergrund
  mit Bash-`timeout` 600000 starten; reicht das nicht, mit `run_in_background` und
  auf die Meldung warten – nicht mit `sleep` pollen.
- Je Schritt steht „grün“ oder „FEHLER“, bei Pint und den Tests mit Zahlen aus dem
  Protokoll, z. B. `php-tests grün (2 skipped, 2870 passed (9100 assertions))`,
  `js-tests grün (82 Tests, 82 bestanden)`, `python-tests grün (364 Tests)`,
  `pint grün (823 Dateien)` – diese Zahlen in Berichte übernehmen. Sie liest
  `scripts/step_summary.py`; ändert sich das Ausgabeformat eines Werkzeugs, fehlen
  nur die Zahlen, das Ergebnis bleibt richtig. Tests: `cd
  .claude/skills/hv-buildumgebung/scripts && python3 -m unittest test_step_summary &&
  python3 -m flake8 --max-line-length=130 .` Bei einem Fehler zeigt das Skript das Ende
  des Protokolls (ohne Farbcodes). In der leeren Umgebung gibt `php artisan test`
  die normale Konsolenausgabe aus, nicht die JSON-Zeile wie in der Agenten-Sitzung:
  fehlgeschlagene Tests und die Zeile „Tests: … failed …“ stehen am Ende. Das volle
  Protokoll liegt in der Umgebung unter `.ci-<schritt>.log` (nur mit `--behalten`
  danach noch da).
- Exit-Code 0 = alles grün, 1 = ein Schritt rot, 2 = falscher Aufruf.
- Vorab vergleicht das Skript PHP-Version und -Erweiterungen mit `tests.yml` und
  gibt Abweichungen als Hinweis aus (z. B. fehlt `bcmath` lokal oft – für die Tests
  bisher folgenlos). Doxygen/Graphviz fehlen → Hinweis, `docs:api`-Tests können
  dann scheitern.

## 3. Regeln

- **Nie selbst in die Umgebung wechseln** (`cd` in einen eigenen Klon) und keine
  Kopie von Hand anlegen: Das Skript legt sie an und löscht sie per `trap` selbst.
  Ein `rm -rf` auf ein Verzeichnis, in dem die Sitzung steht, wird blockiert.
- Mit `--behalten` den ausgegebenen Pfad dem Nutzer nennen; löschen darf er ihn.
- `private-assets`, `meine_daten`, `.env` und `storage`-Inhalte kommen nie in die
  Umgebung (sie sind ignoriert bzw. werden nicht kopiert). Nichts davon verändern.
- Ändert sich `tests.yml` (neuer Schritt, andere Befehle), `STEPS`/`COMMANDS` im
  Skript nachziehen; PHP-Version und -Erweiterungen liest das Skript selbst daraus.
- Für die normalen Prüfungen im Arbeitsordner gilt weiter der Skill `hv-tests`.
  Dieser Skill ergänzt ihn um den „frischen Checkout“.

## 4. Bericht

Je Schritt das Ergebnis nennen, dazu welcher Stand gebaut wurde (Commit oder
Arbeitsstand), die gefundene Ursache und das Ergebnis von `audit-fix.sh`
(einschließlich geänderter Paketversionen). Hinweise des Skripts (PHP-Version,
fehlende Erweiterungen) erwähnen, wenn sie das Ergebnis erklären könnten.
