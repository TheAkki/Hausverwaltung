---
name: hv-tests
description: Tests und Prüfungen der Hausverwaltung richtig aufrufen – genau wie die CI (.github/workflows/tests.yml) – Pint, PHP-Tests (gezielt und vollständig), Abdeckung mit pcov, npm test, Python-Unittests des API-Clients (mit „-t .“!) und flake8, dazu der Umgang mit Fehlern, die nur ein laufender Dev-Server (public/hot) verursacht. Verwende diesen Skill immer, bevor du Tests oder Linter startest oder „alles grün“ meldest, und wenn der Nutzer „lass die Tests laufen“, „sind die Tests grün?“, „prüfe alles wie die CI“, „wie hoch ist die Abdeckung?“, „läuft pint/flake8 durch?“ oder Ähnliches sagt – auch wenn er den Skill nicht nennt.
---

# Tests und Prüfungen richtig aufrufen

Maßgeblich ist `.github/workflows/tests.yml`. Erst wenn **alle** Prüfungen unten grün
sind (bzw. ein Fehler nachweislich nur von der Umgebung kommt, siehe Abschnitt 3),
darf „grün“ gemeldet werden. Alle Befehle im Projektverzeichnis
(`git rev-parse --show-toplevel`), sofern nicht anders angegeben.

| Prüfung | Befehl | Dauer |
|---|---|---|
| Code-Stil PHP | `vendor/bin/pint --test` | Sekunden |
| PHP-Tests | `php artisan test --compact` | ca. 2–3 min |
| JavaScript-Tests | `npm test` | Sekunden |
| Python-Tests | `cd scripts/api-client && python3 -m unittest discover -s tests -t .` | Sekunden |
| Python-Linter | `cd scripts/api-client && python3 -m flake8 .` | Sekunden |

**Pflicht wie in der CI** (braucht Netz): die Audits `composer audit --locked` und
`npm audit --omit=dev` – die CI bricht daran vor allen Tests ab, und neue
Sicherheitsmeldungen erscheinen täglich. Am einfachsten mit
`.claude/skills/hv-buildumgebung/scripts/audit-fix.sh` (mit `--beheben` werden nur
die betroffenen Pakete angehoben; Details im Skill `hv-buildumgebung`). Ob ein Stand
auf einem frischen Checkout wie in der CI grün ist (ohne eigene `.env`), prüft
`.claude/skills/hv-buildumgebung/scripts/ci-build.sh`.

## 1. Code-Stil (Pint)

- Prüfen: `vendor/bin/pint --test`. Die Ausgabe ist eine JSON-Zeile; bei `"fail"`
  stehen die Dateien und Fixer darin.
- Beheben: nur die eigenen Dateien formatieren, `vendor/bin/pint <datei> …`, danach
  erneut `--test`. Häufig: `ordered_imports`, `fully_qualified_strict_types`
  (vollqualifizierte Klassen im Code durch `use` ersetzen).
- Nach jeder letzten Änderung an PHP-Dateien noch einmal laufen lassen.

## 2. PHP-Tests

- **Gezielt** während der Arbeit: Pfade oder `--filter`, z. B.
  `php artisan test --compact tests/Feature/FixedAssetTest.php` oder
  `php artisan test --compact --filter='Localization|FixedAsset'`.
- **Vollständig** vor dem Abschluss: `php artisan test --compact`, im Vordergrund mit
  Bash-`timeout` 600000 (die Suite hat rund 2800 Tests und braucht 2–3 Minuten).
  Nicht im Hintergrund mit `sleep` abwarten.
- Die Ausgabe ist **eine JSON-Zeile** (`tool`, `result`, `tests`, `passed`, `failed`,
  `failures[]` mit dem vollen HTML der Antwort). Bei Fehlern wird sie riesig. Daher
  zusammenfassen:

  ```bash
  php artisan test --compact 2>&1 | python3 -c "import sys,json; d=json.loads(sys.stdin.read().strip().splitlines()[-1]); print({k:d[k] for k in d if k!='failures'}); [print(f['test'], f['file']+':'+str(f['line'])) for f in d.get('failures',[])]"
  ```

  Für die Fehlermeldung eines einzelnen Tests gezielt diesen Test laufen lassen und
  `failures[0].message` lesen bzw. darin nach dem gesuchten Ausschnitt greppen.
- **LocalizationTest:** Jeder wörtliche `__('…')`-Text braucht einen Eintrag in
  `lang/en.json`, und dort darf kein Eintrag ohne Verwendung stehen. Texte, die nur
  über eine Variable an `__()` gehen, zählen nicht als verwendet: Labels deshalb als
  wörtliche `__('…')` schreiben.
- Neue Tests mit dem Kommentar `// KI-generiert` markieren (AGENTS.md).

## 3. Fehler durch den laufenden Dev-Server (public/hot)

Läuft `composer run dev` (Vite), liegt `public/hot` im Projekt. Dann scheitern
**nur** diese Tests, weil die Seiten auf den Vite-Server statt auf die gebauten Dateien
verweisen:

- `Tests\Feature\RelativeLinksTest::test_stylesheets_and_scripts_are_linked_relatively`
- `Tests\Feature\DocumentationScreenshotsTest::test_the_command_renders_every_page_with_demo_data_and_leaves_the_real_data_alone`

Vorgehen:

1. `ls public/hot` prüfen. Den Dev-Server **nicht** stoppen und `public/hot` **nicht**
   löschen: Der Server gehört dem Nutzer.
2. Die Tests in einer isolierten Kopie ohne `public/hot` laufen lassen:

   ```bash
   .claude/skills/hv-tests/scripts/run-isolated.sh
   ```

   Das Skript kopiert das Projekt ohne `.env`, Datenbanken, `storage`-Inhalte
   (hochgeladene Belege, mehrere GB), `private-assets` und `meine_daten` in ein
   `mktemp`-Verzeichnis, verlinkt `vendor`/`node_modules`, setzt `APP_BASE_PATH`
   (sonst nimmt Laravel über den verlinkten `vendor`-Ordner das Original als Basis)
   und löscht die Kopie am Ende selbst. Weitere Testpfade kann man als Argumente
   übergeben.
3. Im Bericht beide Ergebnisse nennen: „im Projekt 2 Fehler wegen public/hot, in der
   isolierten Kopie grün“.

Keine Kopie von Hand anlegen und nie `cd` in eine Kopie: Ein `rm -rf` des aktuellen
Arbeitsverzeichnisses wird blockiert, und eine Kopie mit `storage` füllt `/tmp`.

## 4. Abdeckung (Ziel ≥ 95 % für neuen Code)

Mit pcov, Bericht in eine Datei im Scratchpad, dann die betroffenen Klassen greppen:

```bash
php -d pcov.enabled=1 -d pcov.directory=app vendor/bin/phpunit <testdateien> --coverage-text=<scratchpad>/cov.txt >/dev/null 2>&1
grep -A1 'Services\\Depreciation\\FixedAssets$\|Http\\Controllers\\FixedAssetController$' <scratchpad>/cov.txt
```

`--coverage-text` ohne Datei gibt nichts Brauchbares aus (die Ausgabe geht in der
JSON-Zeile unter). Eine Klasse, die bestehende ungetestete Methoden enthält, kann
unter 100 % liegen; dann prüfen, ob die **neuen** Zeilen abgedeckt sind.

## 5. JavaScript-Tests

`npm test` (node --test mit Abdeckung für die eingebundenen Module). Am Ende steht
die Abdeckungstabelle; bei Fehlern stehen die `not ok`-Zeilen darüber.

## 6. Python-API-Client

Im Ordner `scripts/api-client`:

- Tests: `python3 -m unittest discover -s tests -t .`
  **Das `-t .` ist Pflicht.** Die Testmodule importieren relativ
  (`from .fake_api import FakeApi`); ohne `-t .` meldet unittest rund 20 Ladefehler
  („ImportError: attempted relative import with no known parent package“,
  `unittest.loader._FailedTest`). Das sind keine echten Testfehler.
- Einzelnes Modul: `python3 -m unittest tests.test_fixed_assets`.
- Linter: `python3 -m flake8 .` (CI: `pipx run flake8 .`); Konfiguration in
  `.flake8` (max. 130 Zeichen, `meine_daten` ausgenommen). Kein Ausgabetext und
  Exit-Code 0 bedeuten grün.

## 7. Bericht

Je Prüfung das Ergebnis mit Zahlen nennen (z. B. „PHP 2789 Tests, 2787 grün, 2 wegen
public/hot, isoliert grün“). Nicht gelaufene Prüfungen ausdrücklich nennen. Nichts
committen (AGENTS.md).
