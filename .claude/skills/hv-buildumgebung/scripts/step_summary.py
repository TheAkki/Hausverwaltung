#!/usr/bin/env python3
"""Eine Zeile mit Zahlen aus dem Protokoll eines ci-build.sh-Schritts.

Aufruf: step_summary.py <schritt> <protokolldatei>

Gibt z. B. "2870 passed (9120 assertions)" für php-tests aus, "82 Tests,
82 bestanden" für js-tests. Für Schritte ohne Zahlen, unlesbare Protokolle oder
fehlende Zusammenfassungen gibt es keine Ausgabe – die Zeile ist nur eine
Ergänzung zu „grün“/„FEHLER“ und darf den Build nie scheitern lassen.

Exit-Code: 0, auch ohne Ausgabe; 2 bei falschem Aufruf.
"""
import re
import sys

USAGE = "Aufruf: step_summary.py <schritt> <protokolldatei>"
EXIT_USAGE = 2
# Protokolle können groß werden (PHP-Suite); die Zusammenfassung steht am Ende.
MAX_LOG_BYTES = 2_000_000
ANSI_ESCAPE = re.compile(r"\x1b\[[0-9;]*[A-Za-z]")

# php artisan test (Collision): "  Tests:    2 skipped, 6 passed (7 assertions)"
PHP_TESTS = re.compile(r"^\s*Tests:\s+(.+?)\s*$", re.MULTILINE)
# node --test: "ℹ tests 82", "ℹ pass 82", ...
NODE_COUNTER = re.compile(r"^ℹ (tests|pass|fail|cancelled|skipped|todo) (\d+)\s*$", re.MULTILINE)
NODE_LABELS = (("pass", "bestanden"), ("fail", "fehlgeschlagen"), ("cancelled", "abgebrochen"),
               ("skipped", "übersprungen"), ("todo", "offen"))
# unittest: "Ran 364 tests in 0.116s", danach "OK", "OK (skipped=2)" oder "FAILED (failures=1)"
PY_RAN = re.compile(r"^Ran (\d+) tests? in ", re.MULTILINE)
PY_STATUS = re.compile(r"^(OK|FAILED)(?: \((.+)\))?\s*$", re.MULTILINE)
PY_LABELS = {"skipped": "übersprungen", "failures": "fehlgeschlagen", "errors": "Fehler",
             "expected failures": "erwartet fehlgeschlagen", "unexpected successes": "unerwartet bestanden"}
# pint --test: "  PASS  ........... 823 files" bzw. "FAIL ... 823 files, 1 style issue"
PINT_FILES = re.compile(r"^\s*(?:PASS|FAIL)\s+\.*\s*(\d+) files?(.*)$", re.MULTILINE)


def last(pattern, text):
    """Letzter Treffer eines Musters (die Zusammenfassung steht am Ende)."""
    matches = list(pattern.finditer(text))
    return matches[-1] if matches else None


def php_tests(text):
    match = last(PHP_TESTS, text)
    return match.group(1) if match else ""


def js_tests(text):
    counters = {name: int(value) for name, value in NODE_COUNTER.findall(text)}
    if "tests" not in counters:
        return ""
    parts = [f"{counters['tests']} Tests"]
    for key, label in NODE_LABELS:
        value = counters.get(key, 0)
        if value or key == "pass":
            parts.append(f"{value} {label}")
    return ", ".join(parts)


def python_tests(text):
    ran = last(PY_RAN, text)
    if not ran:
        return ""
    parts = [f"{ran.group(1)} Tests"]
    status = last(PY_STATUS, text)
    if status and status.group(2):
        for item in status.group(2).split(","):
            key, _, value = item.strip().partition("=")
            parts.append(f"{value} {PY_LABELS.get(key, key)}")
    return ", ".join(parts)


def pint(text):
    match = last(PINT_FILES, text)
    if not match:
        return ""
    rest = match.group(2).strip().lstrip(",").strip()
    return f"{match.group(1)} Dateien" + (f", {rest}" if rest else "")


EXTRACTORS = {
    "php-tests": php_tests,
    "js-tests": js_tests,
    "python-tests": python_tests,
    "pint": pint,
}


def summarize(step, text):
    """Zusammenfassung für einen Schritt, "" wenn es keine gibt."""
    extractor = EXTRACTORS.get(step)
    return extractor(ANSI_ESCAPE.sub("", text)) if extractor else ""


def read_tail(path, max_bytes=MAX_LOG_BYTES):
    """Ende der Datei als Text; "" wenn sie fehlt oder nicht lesbar ist."""
    try:
        with open(path, "rb") as handle:
            handle.seek(0, 2)
            size = handle.tell()
            handle.seek(max(0, size - max_bytes))
            return handle.read().decode("utf-8", errors="replace")
    except OSError:
        return ""


def main(argv):
    if len(argv) != 2:
        print(USAGE, file=sys.stderr)
        return EXIT_USAGE
    step, path = argv
    summary = summarize(step, read_tail(path))
    if summary:
        print(summary)
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
