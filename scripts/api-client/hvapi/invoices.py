"""Rechnungen mit Beleg, Abbuchungen und Mieteingänge."""

from .base import Base, costable_ref, management_group_of, without_none
from .client import ApiError
from .report import CREATED, EXISTING, UPDATED
from .session import DataError, Record, date_only, describe
from .tags import tag_names

PERIODICITY_ONCE = "once"
INVOICES = "/invoices"
# Schalter "Wird über die Betriebskostenabrechnung verrechnet" (gilt nie als offen).
SETTLED_VIA_BILLING = "settled_via_billing"
# "Gehört zu Serie" einer einmaligen Rechnung.
SERIES_FIELD = "invoice_series_id"
# Darlehenskonto: Kredit, dem der Tilgungsanteil der Zahlungen gutgeschrieben wird.
LOAN_ACCOUNT_FIELD = "loan_account_id"
# Pflichtfelder von PUT /invoices/{id}, aus der vorhandenen Rechnung übernommen.
INVOICE_UPDATE_FIELDS = ("invoice_issuer_id", "amount", "invoice_date")

# Mietzahlung mit Monat: (datum, monat).
RENT_PAYMENT_PARTS = 2

# Datensätze, die einen Beleg haben können, und ihr API-Pfad (…/{id}/file).
FILE_ENDPOINTS = {"Forderung": "/settlement-claims", "Sondervorauszahlung": "/special-advance-payments",
                  "Umbuchung": "/account-transfers", "Sondertilgung": "/external-repayments"}
# Rechnungen haben beliebig viele Belege: POST /invoices/{id}/receipts fügt einen hinzu.
INVOICE_KIND = "Rechnung"
RECEIPTS = "receipts"
RECEIPT_NAME = "original_name"


class Invoices(Base):
    def invoice(self, issuer: Record, costable: Record, invoice_date: str, periodicity: str = PERIODICITY_ONCE,
                amount: float | None = None, allocations=(), segments=(), billing_interval: Record | None = None,
                issuer_account: Record | None = None, file: str | list[str] | None = None, account: Record | None = None,
                tags=None, series: Record | None = None, loan_account: Record | None = None, **fields) -> Record:
        """Rechnung mit Aufteilung auf Kategorien, z. B. ``allocations=[("Zinsen", 300),
        ("Tilgung", 200)]`` (Betrag None: bei einem Anteil der ganze Betrag, sonst 0).

        Wiederkehrend mit ``periodicity`` ("monthly", "quarterly", "yearly", …) sowie
        ``recurrence_start``/``recurrence_end``; ohne Ende bis Ende des Folgejahres.
        ``segments`` sind Betragsintervalle: [{"start_date", "end_date", "amount", "note",
        "allocations"}]. ``billing_interval`` heftet alle Termine an ein Abrechnungs-
        intervall. ``file`` ist der Beleg (PDF, Bild), relativ zur Datendatei, oder eine
        Liste von Belegen (z. B. Rechnung und Korrektur bzw. Gutschrift).
        ``settled_via_billing`` ("Wird über die Betriebskostenabrechnung verrechnet"):
        nur an einem Mietvertrag erlaubt und dort ohne Angabe an; eine Angabe gilt auch
        für eine schon vorhandene Rechnung (wie beim Seeder).
        ``account`` ist das Konto (Kontensystem) der gebuchten Kostenzeilen, auch für
        spätere ``bookings()``; ohne Angabe bucht die Anwendung auf das Defaultkonto.
        ``tags`` sind ihre Tags (Liste oder "Heizung, Wartung"); eine Angabe gilt auch für
        eine schon vorhandene Rechnung, ohne Angabe bleiben ihre Tags unverändert.
        ``series`` ist die Serie (``series()``), zu der eine einmalige Rechnung gehört –
        z. B. die Jahresrechnung eines Abos; eine Angabe gilt auch für eine schon
        vorhandene Rechnung.
        ``loan_account`` ist das Darlehenskonto (ein Kredit, ``account(...,
        account_type=ACCOUNT_LOAN)``): Der Anteil der Tilgungskategorien jeder Zahlung wird
        ihm gutgeschrieben. Eine Angabe gilt auch für eine schon vorhandene Rechnung.
        Wiedererkannt wird die Rechnung an Rechnungssteller, Zuordnung, Datum, Betrag und
        Beschreibung.
        """
        if series is not None:
            fields = {**fields, SERIES_FIELD: series.id}
        if loan_account is not None:
            fields = {**fields, LOAN_ACCOUNT_FIELD: loan_account.id}
        management_group = management_group_of(costable)
        label = f"{issuer.label} {invoice_date} {fields.get('description') or ''}".strip()
        record = self.session.ensure(
            "Rechnung", label, [issuer, costable, billing_interval, issuer_account, account, series, loan_account],
            find=lambda: self._find_invoice(issuer, costable, invoice_date, amount, segments, fields.get("description")),
            create=lambda: self._appended(INVOICES, self._invoice_body(
                issuer, costable, invoice_date, periodicity, amount, allocations, segments,
                billing_interval, issuer_account, account, {**fields, **self._tags_field(tags)})),
            context={"management_group": management_group, "billing_interval": billing_interval, "account": account},
        )
        if record.existed and (allocations or segments):
            self.extend_series(record, allocations, segments, billing_interval, fields)
        settled = fields.get(SETTLED_VIA_BILLING)
        if record.existed and settled is not None and record.data.get(SETTLED_VIA_BILLING) != settled:
            self.session.apply("Rechnung verrechnet", label, [record], lambda: self._update_settled(record, settled))
        if record.existed and series is not None and record.data.get(SERIES_FIELD) != series.id:
            self.session.apply("Rechnung Serie", label, [record, series],
                               lambda: self._update_fields(record, {SERIES_FIELD: series.id}))
        if record.existed and loan_account is not None and record.data.get(LOAN_ACCOUNT_FIELD) != loan_account.id:
            self.session.apply("Rechnung Darlehenskonto", label, [record, loan_account],
                               lambda: self._update_fields(record, {LOAN_ACCOUNT_FIELD: loan_account.id}))
        if record.existed and tags is not None:
            self.tag(record, tags)
        for path in ([file] if isinstance(file, str) else file or []):
            self.attach_file(record, path)
        return record

    @staticmethod
    def _tags_field(tags) -> dict:
        """Tags für das Anlegen; ohne Angabe keine."""
        return {} if tags is None else {"tags": tag_names(tags)}

    def _update_settled(self, invoice: Record, settled: bool) -> str:
        return self._update_fields(invoice, {SETTLED_VIA_BILLING: settled})

    def _update_fields(self, invoice: Record, changes: dict) -> str:
        """Einzelne Felder einer vorhandenen Rechnung ändern; die Pflichtfelder von PUT
        kommen aus der Rechnung selbst."""
        body = {field: invoice.data.get(field) for field in INVOICE_UPDATE_FIELDS}
        body["invoice_date"] = date_only(body["invoice_date"])
        invoice.data.update(self.client.put(f"{INVOICES}/{invoice.id}", {**body, **changes}))
        self.session.forget(INVOICES)
        return UPDATED

    def extend_series(self, invoice: Record, allocations, segments, billing_interval: Record | None, fields: dict) -> None:
        """Termine einer schon vorhandenen Rechnung nach der (erneuten) Angabe ergänzen,
        z. B. wenn ein Vertrag verlängert wurde. Vorhandene Termine bleiben unverändert."""
        if self.session.dry_run:
            return
        before = len(invoice.data.get("costs") or [])
        try:
            body = self._series_body(invoice, allocations, segments, billing_interval, fields)
            response = self.client.post(f"/invoices/{invoice.id}/series", body)
        except (ApiError, DataError) as failure:
            self.session.report.problem("Termine ergänzen", invoice.label, describe(failure))
            return
        if len(response.get("costs") or []) > before:
            self.session.report.record(UPDATED, "Termine ergänzt", invoice.label)
        invoice.data.update(response)

    def _find_invoice(self, issuer: Record, costable: Record, invoice_date: str, amount, segments, description):
        """Alle Rechnungen eines Rechnungsstellers werden einmal geladen und hier
        durchsucht – nicht je Rechnung eine eigene Anfrage."""
        nominal = segments[0]["amount"] if segments else amount
        candidates = self.session.cached(INVOICES, {"invoice_issuer_id": issuer.id, "show_completed": True})
        return next((candidate for candidate in candidates
                     if candidate.get("invoice_issuer_id") == issuer.id
                     and f"{candidate.get('costable_type')}:{candidate.get('costable_id')}" == costable_ref(costable)
                     and date_only(candidate.get("invoice_date")) == invoice_date
                     and self.matches(candidate, {"amount": nominal, "description": description})), None)

    def _invoice_body(self, issuer, costable, invoice_date, periodicity, amount, allocations, segments,
                      billing_interval, issuer_account, account, fields) -> dict:
        group_id = management_group_of(costable).data.get("user_group_id")
        body = without_none({
            **fields, "invoice_issuer_id": issuer.id, "costable": costable_ref(costable), "invoice_date": invoice_date,
            "periodicity": periodicity, "invoice_issuer_account_id": issuer_account.id if issuer_account else None,
            "billing_interval_id": billing_interval.id if billing_interval else None,
            "account_id": account.id if account else None,
            "allocations": self._allocations(allocations, group_id) or None,
        })
        if segments:
            return {**body, "segments": [self._segment(segment, group_id) for segment in segments]}
        return {**body, "amount": amount}

    def _segment(self, segment: dict, group_id: int | None) -> dict:
        allocations = segment.get("allocations") or ()
        return without_none({**segment, "allocations": self._allocations(allocations, group_id) or None})

    def _allocations(self, allocations, group_id: int | None) -> list:
        return [{"cost_category_id": self.category_id(name, group_id), "amount": amount} for name, amount in allocations]

    def _series_body(self, invoice: Record, allocations, segments, billing_interval: Record | None, fields: dict) -> dict:
        group_id = management_group_of(invoice).data.get("user_group_id")
        body = {"billing_interval_id": billing_interval.id if billing_interval else None}
        if segments:
            return without_none({**body, "allocations": self._allocations(allocations, group_id) or None,
                                 "segments": [self._segment(segment, group_id) for segment in segments]})
        return {**body, "allocations": self._allocations(allocations, group_id),
                "recurrence_start": fields.get("recurrence_start"), "recurrence_end": fields.get("recurrence_end")}

    def attach_file(self, record: Record, path: str) -> bool:
        """Beleg an eine Rechnung, Forderung, Sondervorauszahlung, Umbuchung oder Sondertilgung hängen (wie beim
        Seeder). Eine Rechnung kann mehrere Belege haben: ein Beleg mit diesem Dateinamen
        bleibt, eine Datei mit anderem Namen kommt hinzu. Die übrigen haben einen Beleg:
        gleicher Dateiname bleibt, ein anderer ersetzt ihn."""
        if record.kind == INVOICE_KIND:
            return self.session.apply("Beleg", f"{record.label}: {path}", [record],
                                      lambda: self._upload_receipt(record, path))
        if record.kind not in FILE_ENDPOINTS:
            kinds = ", ".join([INVOICE_KIND, *FILE_ENDPOINTS])
            raise ValueError(f"{record.kind} kann keinen Beleg haben; möglich sind {kinds}.")
        return self.session.apply("Beleg", f"{record.label}: {path}", [record], lambda: self._upload(record, path))

    def _upload_receipt(self, invoice: Record, path: str) -> str:
        name, content = self.file(path)
        receipts = list(invoice.data.get(RECEIPTS) or [])
        if any(receipt.get(RECEIPT_NAME) == name for receipt in receipts):
            return EXISTING
        created = self.client.upload(f"{INVOICES}/{invoice.id}/{RECEIPTS}", {}, {"file": (name, content)})
        invoice.data[RECEIPTS] = [*receipts, created]
        return CREATED

    def _upload(self, record: Record, path: str) -> str:
        name, content = self.file(path)
        if record.data.get("file_path") and record.data.get("file_original_name") == name:
            return EXISTING
        outcome = UPDATED if record.data.get("file_path") else CREATED
        endpoint = f"{FILE_ENDPOINTS[record.kind]}/{record.id}/file"
        record.data.update(self.client.upload(endpoint, {}, {"file": (name, content)}))
        return outcome

    def bookings(self, invoice: Record, entries, refresh_forecast: bool = True, account: Record | None = None) -> bool:
        """Tatsächliche Abbuchungen, z. B. vom Kontoauszug: ``[("2026-02-03", 31.20), …]``
        oder mit Beträgen je Kategorie ``[("2026-02-03", [("Zinsen", 299), ("Tilgung",
        201)]), …]``. Ein dritter Wert eines Anteils heftet ihn an ein
        Abrechnungsintervall. Erneut gesendete Abbuchungen ändern nichts. ``account`` ist
        das Konto dieser Abbuchungen (sonst das der Rechnung bzw. das Defaultkonto)."""
        entries = list(entries)
        account = account or invoice.context.get("account")
        return self.session.apply(
            "Abbuchungen", f"{invoice.label} ({len(entries)})", [invoice, account],
            lambda: self._book(invoice, entries, refresh_forecast, account))

    def _book(self, invoice: Record, entries: list, refresh_forecast: bool, account: Record | None) -> None:
        group_id = management_group_of(invoice).data.get("user_group_id")
        pin = invoice.context.get("billing_interval")
        self.client.post(f"/invoices/{invoice.id}/bookings", without_none({
            "bookings": [self._booking(date, amounts, group_id) for date, amounts in entries],
            "billing_interval_id": pin.id if pin else None,
            "account_id": account.id if account else None,
            "refresh_forecast": refresh_forecast,
        }))

    def _booking(self, date: str, amounts, group_id: int | None) -> dict:
        if not isinstance(amounts, (list, tuple)):
            return {"booking_date": date, "amount": amounts}
        return {"booking_date": date, "allocations": [
            without_none({"cost_category_id": self.category_id(share[0], group_id), "amount": share[1],
                          "billing_interval_id": share[2].id if len(share) > 2 and share[2] else None})
            for share in amounts]}

    def rent_payments(self, lease: Record, dates) -> bool:
        """Eingegangene Mietzahlungen. Ein Eintrag ist ein Datum oder (datum, monat) mit
        monat als "JJJJ-MM" – nur nötig, wenn die Anwendung den bezahlten Monat nicht
        eindeutig bestimmen kann. Zahlungen ohne offene Miete werden im Bericht genannt."""
        dates = list(dates)
        return self.session.apply("Mietzahlungen", f"{lease.label} ({len(dates)})", [lease],
                                  lambda: self._book_rent(lease, dates))

    def _book_rent(self, lease: Record, dates: list) -> None:
        if any(isinstance(entry, (list, tuple)) for entry in dates):
            body = {"payments": [self._rent_payment(entry) for entry in dates]}
        else:
            body = {"booking_dates": dates}
        results = self.client.post(f"/leases/{lease.id}/rent-payments/book", body)
        unmatched = [result["booking_date"] for result in results if result.get("rent_payment") is None]
        if unmatched:
            self.session.report.out(
                f"{'Hinweis':>12}  Mietzahlungen {lease.label}: keine offene Miete für {', '.join(unmatched)}")

    @staticmethod
    def _rent_payment(entry) -> dict:
        if not isinstance(entry, (list, tuple)):
            return {"booking_date": entry}
        if len(entry) != RENT_PAYMENT_PARTS:
            raise DataError(f"Mietzahlung {entry!r}: erwartet (datum, monat)")
        return without_none({"booking_date": entry[0], "month": entry[1]})
