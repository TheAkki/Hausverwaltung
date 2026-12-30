"""Tags an Rechnungen und Forderungen (Konzept.md "#### Tags").

Tags sind je Benutzergruppe sichtbar: ein noch unbekannter Name legt das Tag in der
Gruppe der Verwaltungsgruppe an, Groß- und Kleinschreibung zählt nicht ("Heizung" ist
"heizung"). Ein Tag gruppenweit löschen dürfen nur Admins der Gruppe.
"""

from .base import Base
from .report import DELETED, EXISTING, SKIPPED, UPDATED
from .session import Record

TAGS = "/tags"
TAG_KIND = "Tags"
TAG_DELETE_KIND = "Tag löschen"
TAG_NAME_MAX_LENGTH = 50
TAG_SEPARATOR = ","
NO_TAGS = "keine"
# Datensätze, die Tags haben können, und ihr API-Pfad (…/{id}/tags).
TAG_ENDPOINTS = {"Rechnung": "/invoices", "Forderung": "/settlement-claims"}


def tag_names(names) -> list:
    """Bereinigte Namen: getrimmt, Leerraum zusammengefasst, ohne Dubletten (Groß- und
    Kleinschreibung zählt nicht, die erste Schreibweise bleibt). ``names`` ist eine Liste
    oder ein Text mit Kommas ("Heizung, Wartung")."""
    if isinstance(names, str):
        names = names.split(TAG_SEPARATOR)
    unique = {}
    for name in names or ():
        if isinstance(name, bool) or not isinstance(name, (str, int, float)):
            raise ValueError(f"Ein Tag muss ein Name sein, nicht {name!r}.")
        cleaned = " ".join(str(name).split())
        if not cleaned:
            continue
        if TAG_SEPARATOR in cleaned or len(cleaned) > TAG_NAME_MAX_LENGTH:
            raise ValueError(f"Ungültiges Tag {cleaned!r}: höchstens {TAG_NAME_MAX_LENGTH} Zeichen, kein Komma.")
        unique.setdefault(cleaned.lower(), cleaned)
    return list(unique.values())


def current_tag_keys(record: Record) -> set:
    """Die Tags, die der Datensatz laut API hat, kleingeschrieben."""
    return {tag["name"].lower() for tag in record.data.get("tags") or []
            if isinstance(tag, dict) and isinstance(tag.get("name"), str)}


class Tags(Base):
    def tag(self, record: Record, names) -> bool:
        """Setzt die Tags einer Rechnung oder Forderung auf genau ``names`` (eine leere
        Liste entfernt alle). Hat sie schon genau diese Tags, ändert sich nichts. Liefert,
        ob geändert wurde."""
        if record.kind not in TAG_ENDPOINTS:
            raise ValueError(f"{record.kind} kann keine Tags haben; möglich sind {', '.join(TAG_ENDPOINTS)}.")
        wanted = tag_names(names)
        label = f"{record.label}: {', '.join(wanted) or NO_TAGS}"
        if record.ready and current_tag_keys(record) == {name.lower() for name in wanted}:
            self.session.report.record(EXISTING, TAG_KIND, label)
            return False
        return self.session.apply(TAG_KIND, label, [record], lambda: self._put_tags(record, wanted))

    def _put_tags(self, record: Record, wanted: list) -> str:
        record.data["tags"] = self.client.put(f"{TAG_ENDPOINTS[record.kind]}/{record.id}/tags", {"tags": wanted})
        self.session.forget(TAG_ENDPOINTS[record.kind])
        if record.data.get("lease_id"):
            self.session.forget(f"/leases/{record.data['lease_id']}")
        if record.data.get("rental_unit_id"):
            self.session.forget(f"/rental-units/{record.data['rental_unit_id']}")
        return UPDATED

    def tags(self, group: Record | None = None, name: str | None = None) -> list[dict]:
        """Die Tags der eigenen Gruppen (oder nur von ``group``), optional nur mit diesem
        Namen; je Tag ``id``, ``name``, ``group_id``, ``invoices_count`` und
        ``settlement_claims_count``. Liest auch im Trockenlauf."""
        if group is not None and not group.ready:
            return []
        params = {key: value for key, value in (("group_id", group.id if group else None), ("name", name)) if value}
        return self.session.get(TAGS, params or None) or []

    def delete_tag(self, group: Record, name: str) -> bool:
        """Löscht das Tag ``name`` der Gruppe – es verschwindet von allen Rechnungen und
        Forderungen. Nur für Admins der Gruppe. Gibt es das Tag nicht (mehr), wird nur
        "übersprungen" gemeldet."""
        wanted = tag_names([name])
        if not wanted:
            raise ValueError("Das Tag braucht einen Namen.")
        return self.session.apply(TAG_DELETE_KIND, f"{group.label}: {wanted[0]}", [group],
                                  lambda: self._delete_tag(group, wanted[0]))

    def _delete_tag(self, group: Record, name: str) -> str:
        found = next((tag for tag in self.tags(group, name) if tag.get("name", "").lower() == name.lower()), None)
        if found is None:
            return SKIPPED
        self.client.delete(f"{TAGS}/{found['id']}")
        return DELETED
