"""Serien: wiederkehrende Ausgaben, deren Termine von eigenen Rechnungen erfüllt werden.

Eine Serie ist keine Rechnung (kein Beleg, keine Buchung). Sie projiziert die Ausgabe in
die Zukunft; jede echte Rechnung dazu wird mit ``invoice(..., series=serie)`` angelegt.
"""

from .base import Base, costable_ref, management_group_of, without_none
from .session import Record, date_only

SERIES = "/invoice-series"
# Periodizitäten einer Serie (wie die Anwendung sie erlaubt).
SERIES_PERIODICITIES = ("monthly", "quarterly", "yearly")


class Series(Base):
    def series(self, issuer: Record, costable: Record, periodicity: str, recurrence_start: str, allocations,
               recurrence_end: str | None = None, issuer_account: Record | None = None,
               description: str | None = None) -> Record:
        """Serie anlegen, z. B. eine jährliche Kartengebühr:
        ``series(bank, gruppe, "yearly", "2021-02-01", [("Kontoführungsgebühr", 6.00)])``.

        ``allocations`` ist die Aufteilung auf Kategorien; die Summe der Beträge ist der
        Startwert der Prognose, solange noch keine Rechnung zur Serie gehört. Ohne
        ``recurrence_end`` bis zum Prognosehorizont der Anwendung. Wiedererkannt wird die
        Serie an Rechnungssteller, Zuordnung, Periodizität, Beginn und Beschreibung.
        """
        if periodicity not in SERIES_PERIODICITIES:
            raise ValueError(f"Eine Serie wiederholt sich {', '.join(SERIES_PERIODICITIES)} – nicht {periodicity!r}.")
        label = f"{issuer.label} {description or periodicity} ab {recurrence_start}"
        return self.session.ensure(
            "Serie", label, [issuer, costable, issuer_account],
            find=lambda: self._find_series(issuer, costable, periodicity, recurrence_start, description),
            create=lambda: self._appended(SERIES, self._series_create_body(
                issuer, costable, periodicity, recurrence_start, recurrence_end, allocations, issuer_account, description)),
            context={"management_group": management_group_of(costable)},
        )

    def _find_series(self, issuer: Record, costable: Record, periodicity: str, recurrence_start: str, description):
        candidates = self.session.cached(SERIES, {"invoice_issuer_id": issuer.id})
        return next((candidate for candidate in candidates
                     if candidate.get("invoice_issuer_id") == issuer.id
                     and f"{candidate.get('costable_type')}:{candidate.get('costable_id')}" == costable_ref(costable)
                     and candidate.get("periodicity") == periodicity
                     and date_only(candidate.get("recurrence_start")) == recurrence_start
                     and (candidate.get("description") or None) == (description or None)), None)

    def _series_create_body(self, issuer, costable, periodicity, recurrence_start, recurrence_end, allocations,
                            issuer_account, description) -> dict:
        group_id = management_group_of(costable).data.get("user_group_id")
        return without_none({
            "invoice_issuer_id": issuer.id, "costable": costable_ref(costable), "periodicity": periodicity,
            "recurrence_start": recurrence_start, "recurrence_end": recurrence_end, "description": description,
            "invoice_issuer_account_id": issuer_account.id if issuer_account else None,
            "allocations": [{"cost_category_id": self.category_id(name, group_id), "amount": amount}
                            for name, amount in allocations],
        })
