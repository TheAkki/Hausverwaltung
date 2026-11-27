"""Dokumentenplatzhalter eines Mietvertrags und die Dokumenten-Warnung (Konzept.md
"#### Dokumente").

Je Platzhalter (DSGVO, Mietvertrag, Übergabeprotokolle, Kaution) gibt es eine Datei; ein
neuer Upload ersetzt die alte. Fehlt eine Datei ab ihrem Zeitpunkt ("Warnung ab"),
erscheint der Mietvertrag unter "Fehlende Dokumente". Welche Platzhalter geprüft werden,
stellen Admins je Gruppe ein; jeder Mietvertrag kann die Prüfung zusätzlich abschalten.
"""

from .base import Base
from .report import CREATED, EXISTING, UPDATED
from .session import Record

LEASES = "/leases"
GROUPS = "/groups"
MISSING_DOCUMENTS = "/missing-documents"
SLOT_KIND = "Dokument (Platzhalter)"
CHECKS_KIND = "Dokumentprüfung"
WARNINGS_KIND = "Dokumenten-Warnung"
# API-Wert je Platzhalter und sein Schlüssel in den Seed-Daten (beide sind erlaubt).
SLOTS = {"privacy": "DSGVO", "contract": "Mietvertrag", "handover_move_in": "Protokoll-Einzug",
         "handover_move_out": "Protokoll-Auszug", "deposit_receipt": "Kaution-Einzug", "deposit_payout": "Kaution-Auszug"}
# API-Wert je Zeitpunkt "Warnung ab" und sein deutscher Name (beide sind erlaubt).
WARNING_STARTS = {"created": "Erstellen", "contract_stored": "Mietvertrag hinterlegt",
                  "lease_start": "Beginn Mietvertrag", "lease_end": "Ende Mietvertrag"}
ACTIVE = "active"
WARNING_START = "warning_start"
# Anzeige einer Checkbox im Bericht.
SWITCH = {True: "an", False: "aus"}


def _lookup(value, names: dict, what: str) -> str:
    key = " ".join(str(value).split())
    for api_value, name in names.items():
        if key.lower() in (api_value, name.lower()):
            return api_value
    raise ValueError(f"Unbekannte(r) {what} {value!r}; möglich sind {', '.join(names.values())}.")


def slot_value(slot) -> str:
    """Der API-Wert eines Platzhalters ("privacy" oder "DSGVO" ergibt "privacy")."""
    return _lookup(slot, SLOTS, "Platzhalter")


def warning_start_value(start) -> str:
    """Der API-Wert eines Zeitpunkts ("Beginn Mietvertrag" ergibt "lease_start")."""
    return _lookup(start, WARNING_STARTS, "Zeitpunkt")


def _flag(value, label: str) -> bool:
    if not isinstance(value, bool):
        raise ValueError(f"{label} muss True oder False sein, nicht {value!r}.")
    return value


class Documents(Base):
    def slot_document(self, lease: Record, slot, path: str) -> bool:
        """Legt eine Datei (relativ zur Datendatei) in einen Platzhalter des Mietvertrags.
        Liegt dort schon eine Datei dieses Namens, bleibt sie; sonst ersetzt die neue die alte."""
        value = slot_value(slot)
        return self.session.apply(SLOT_KIND, f"{lease.label}: {SLOTS[value]}", [lease],
                                  lambda: self._upload_slot(lease, value, path))

    def _upload_slot(self, lease: Record, value: str, path: str) -> str:
        name, content = self.file(path)
        current = self._status(lease).get(value, {}).get("document") or {}
        if current.get("original_name") == name:
            return EXISTING
        self.client.upload(f"{LEASES}/{lease.id}/documents", {"slot": value}, {"file": (name, content)})
        self.session.forget(f"{LEASES}/{lease.id}")
        return UPDATED if current else CREATED

    def document_status(self, lease: Record) -> list[dict]:
        """Zustand aller Platzhalter (``state``: present, missing, pending, unchecked).
        Liest auch im Trockenlauf."""
        return list(self._status(lease).values()) if lease.ready else []

    def document_checks(self, lease: Record, checks: dict) -> bool:
        """Setzt je Platzhalter, ob er bei diesem Mietvertrag geprüft wird, z. B.
        ``{"DSGVO": False}``. Nicht genannte Platzhalter bleiben, wie sie sind."""
        wanted = {slot_value(slot): _flag(active, f"Prüfung {slot!r}") for slot, active in checks.items()}
        label = f"{lease.label}: {', '.join(f'{SLOTS[slot]} {SWITCH[active]}' for slot, active in wanted.items())}"
        if lease.ready and not self._changed_checks(lease, wanted):
            self.session.report.record(EXISTING, CHECKS_KIND, label)
            return False
        return self.session.apply(CHECKS_KIND, label, [lease], lambda: self._put_checks(lease, wanted))

    def _changed_checks(self, lease: Record, wanted: dict) -> dict:
        current = self._status(lease)
        return {slot: active for slot, active in wanted.items() if current.get(slot, {}).get("checked_by_lease") != active}

    def _put_checks(self, lease: Record, wanted: dict) -> str:
        self.client.put(f"{LEASES}/{lease.id}/document-checks", {"checks": self._changed_checks(lease, wanted)})
        return UPDATED

    def document_warnings(self, group: Record, warnings: dict) -> bool:
        """Dokumenten-Warnung einer Gruppe (nur für ihre Admins): je Platzhalter
        ``active`` und/oder ``warning_start``, z. B.
        ``{"DSGVO": {"active": True, "warning_start": "Beginn Mietvertrag"}}``."""
        wanted = {slot_value(slot): self._warning(values, slot) for slot, values in warnings.items()}
        label = f"{group.label}: {', '.join(SLOTS[slot] for slot in wanted)}"
        if group.ready and not self._changed_warnings(group, wanted):
            self.session.report.record(EXISTING, WARNINGS_KIND, label)
            return False
        return self.session.apply(WARNINGS_KIND, label, [group], lambda: self._put_warnings(group, wanted))

    @staticmethod
    def _warning(values: dict, slot) -> dict:
        unknown = set(values) - {ACTIVE, WARNING_START}
        if unknown:
            raise ValueError(f"Unbekannte Angaben {sorted(unknown)} für {slot!r}; möglich sind {ACTIVE}, {WARNING_START}.")
        warning = {}
        if ACTIVE in values:
            warning[ACTIVE] = _flag(values[ACTIVE], f"{ACTIVE} für {slot!r}")
        if WARNING_START in values:
            warning[WARNING_START] = warning_start_value(values[WARNING_START])
        return warning

    def _changed_warnings(self, group: Record, wanted: dict) -> dict:
        current = {rule["slot"]: rule for rule in self.session.get(f"{GROUPS}/{group.id}/document-warnings") or []}
        return {slot: values for slot, values in wanted.items()
                if any(current.get(slot, {}).get(field) != value for field, value in values.items())}

    def _put_warnings(self, group: Record, wanted: dict) -> str:
        self.client.put(f"{GROUPS}/{group.id}/document-warnings", {"warnings": self._changed_warnings(group, wanted)})
        return UPDATED

    def missing_documents(self) -> list[dict]:
        """Alle fehlenden Dokumente der sichtbaren Mietverträge, die ältesten zuerst.
        Liest auch im Trockenlauf."""
        return self.session.get(MISSING_DOCUMENTS) or []

    def _status(self, lease: Record) -> dict:
        return {entry["slot"]: entry for entry in self.session.get(f"{LEASES}/{lease.id}/document-status") or []}
