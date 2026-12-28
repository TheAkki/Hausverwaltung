"""Was ein Lauf getan hat: angelegt, schon vorhanden, geändert, gelöscht, geplant (Trockenlauf), Probleme, Hinweise."""

from collections import Counter
from dataclasses import dataclass

CREATED = "angelegt"
EXISTING = "vorhanden"
UPDATED = "aktualisiert"
PLANNED = "geplant"
DELETED = "gelöscht"
SKIPPED = "übersprungen"
OUTCOMES = (CREATED, EXISTING, UPDATED, DELETED, PLANNED, SKIPPED)
# Ergebnisse, die auch ohne --verbose eine Zeile bekommen.
SHOWN = (CREATED, UPDATED, DELETED, PLANNED)


@dataclass
class Problem:
    kind: str
    label: str
    message: str

    def __str__(self) -> str:
        return f"{self.kind} [{self.label}]: {self.message}"


class Report:
    def __init__(self, out=print, verbose: bool = False):
        self.out = out
        self.verbose = verbose
        self.counts = Counter()
        self.problems: list[Problem] = []
        # Hinweise brauchen keine Korrektur der Daten und ändern den Exit-Code nicht
        # (z. B. eine mögliche Dublette oder eine Rechnung, die nur noch auf dem Server steht).
        self.notices: list[Problem] = []

    def record(self, outcome: str, kind: str, label: str) -> None:
        self.counts[outcome] += 1
        if self.verbose or outcome in SHOWN:
            self.out(f"{outcome:>12}  {kind}: {label}")

    def problem(self, kind: str, label: str, message: str) -> None:
        self.problems.append(Problem(kind, label, message))
        self.out(f"{'Problem':>12}  {kind}: {label} – {message}")

    def notice(self, kind: str, label: str, message: str) -> None:
        self.notices.append(Problem(kind, label, message))
        self.out(f"{'Hinweis':>12}  {kind}: {label} – {message}")

    def summary(self) -> list[str]:
        totals = ", ".join(f"{self.counts[outcome]} {outcome}" for outcome in OUTCOMES if self.counts[outcome])
        lines = [f"Ergebnis: {totals or 'nichts zu tun'}."]
        if self.problems:
            lines.append(f"{len(self.problems)} Problem(e):")
            lines += [f"  - {problem}" for problem in self.problems]
        if self.notices:
            lines.append(f"{len(self.notices)} Hinweis(e):")
            lines += [f"  - {notice}" for notice in self.notices]
        return lines
