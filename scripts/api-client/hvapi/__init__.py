"""Bibliothek für eigene Import-Scripte der Hausverwaltung.

Ein Anwender schreibt seine Daten als kleines Python-Script mit einer Funktion
``importieren(hv)``; ``hv`` ist ein :class:`Hausverwaltung`-Objekt. Der Administrator
schreibt ``einrichten(admin)`` mit einem :class:`Admin`-Objekt. Beispiele stehen im
Ordner ``beispiel/``.
"""

from .admin import Admin
from .documents import Documents
from .invoices import Invoices
from .masterdata import MasterData
from .series import Series
from .structure import ACCOUNT_BANK, ACCOUNT_CONTRIBUTION, ACCOUNT_LOAN, Structure
from .tags import Tags


class Hausverwaltung(MasterData, Structure, Invoices, Series, Tags, Documents):
    """Alle Funktionen für den Import der eigenen Daten (Stammdaten, Verwaltungsstruktur,
    Rechnungen, Serien, Buchungen, Tags, Dokumente)."""


__all__ = ["ACCOUNT_BANK", "ACCOUNT_CONTRIBUTION", "ACCOUNT_LOAN", "Admin", "Hausverwaltung"]
