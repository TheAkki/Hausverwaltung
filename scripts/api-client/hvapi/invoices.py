"""Rechnungen mit Beleg, Abbuchungen und Mieteingänge."""

from .base import Base, costable_ref, management_group_of, without_none
from .client import ApiError, with_query
from .report import CREATED, EXISTING, UPDATED
from .session import DataError, Record, date_only, describe, normalize, same
from .tags import tag_names

PERIODICITY_ONCE = "once"
INVOICES = "/invoices"
# Schalter "Wird über die Betriebskostenabrechnung verrechnet" (gilt nie als offen).
SETTLED_VIA_BILLING = "settled_via_billing"
# "Gehört zu Serie" einer einmaligen Rechnung.
SERIES_FIELD = "invoice_series_id"
# Darlehenskonto: Kredit, dem der Tilgungsanteil der Zahlungen gutgeschrieben wird.
LOAN_ACCOUNT_FIELD = "loan_account_id"
# Pflichtfelder von PUT /invoices/{id}, aus der vorhandenen Rechnung übernommen;
# disable_amount_cap, weil PUT es ohne Angabe ausschaltet.
INVOICE_UPDATE_FIELDS = ("invoice_issuer_id", "amount", "invoice_date", "disable_amount_cap")
# Ergebnis von PUT /invoices/{id}: Kostenzeile und automatische Zahlung mitgezogen oder nicht.
COST_SYNC_FIELD = "cost_sync"
COST_SYNC_MANUAL = "manual"
# Woran eine geänderte Rechnung wiedererkannt wurde (Bericht).
MATCHED_BY_NUMBER = "Rechnungsnummer"
MATCHED_BY_INVOICE_DATE = "Rechnungsdatum"
MATCHED_BY_BOOKING_DATE = "Buchungsdatum"
# Felder, die eine wiedererkannte Rechnung aus der Datendatei übernimmt.
CORRECTABLE_FIELDS = ("invoice_date", "booking_date", "invoice_number", "description")

# Mietzahlung mit Monat: (datum, monat).
RENT_PAYMENT_PARTS = 2

# Genaue Kostenzeilen und Zahlungen einer Rechnung (z. B. aus einem Export):
# Kostenzeile (termin, kategorie, betrag, abrechnungsintervall[, notiz[, zuordnung]]),
# Zahlung (termin, zahlungsdatum, betrag[, konto]).
COST_PARTS = (4, 6)
PAYMENT_PARTS = (3, 4)
COSTS = "/costs"
COSTS_KIND = "Kostenzeilen"
PAYMENTS_KIND = "Zahlungen"
# Ohne automatische Kostenzeilen bzw. Prognose: der Import legt alle Zeilen selbst an.
GENERATE_COSTS = "generate_costs"
REFRESH_FORECAST = "refresh_forecast"
# Der Stand gilt, wie er ist: auch über dem Rechnungsbetrag (echte Abbuchungen dürfen das).
CHECK_AMOUNT = "check_amount"
EXACT_FLAGS = {REFRESH_FORECAST: False, CHECK_AMOUNT: False}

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
                tags=None, series: Record | None = None, loan_account: Record | None = None,
                costs=None, payments=None, occurrences=(), **fields) -> Record:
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
        ``costs`` sind die genauen Kostenzeilen ``[(termin, kategorie, betrag, intervall),
        …]`` (optional mit Notiz und abweichender Zuordnung als 5. und 6. Wert), ``payments``
        die genauen Zahlungen ``[(termin, zahlungsdatum, betrag, konto), …]`` – so legt sie
        ein Export mit ``php artisan export:python`` ab. Mit ``costs`` rechnet die Anwendung
        keine Termine aus; die Rechnung hat danach genau diese Kostenzeilen bzw. Zahlungen
        (fehlende werden angelegt, andere entfernt), auch eine schon vorhandene.
        ``occurrences`` sind die Termine einer händischen Rechnung (``periodicity="manual"``)
        als ``[(datum, betrag), …]``.
        Wiedererkannt wird die Rechnung an Rechnungssteller, Zuordnung, Datum, Betrag und
        Beschreibung. Passt keine genau, gilt eine noch nicht zugeordnete Rechnung desselben
        Rechnungsstellers und derselben Zuordnung als dieselbe, wenn sie die gleiche
        Rechnungsnummer hat (der Betrag darf abweichen) oder bei gleichem Betrag das
        Rechnungs- oder das Buchungsdatum übereinstimmt; ihre abweichenden Angaben werden
        übernommen. Passen mehrere, wird eine neue angelegt und als mögliche Dublette gemeldet.
        """
        if series is not None:
            fields = {**fields, SERIES_FIELD: series.id}
        if loan_account is not None:
            fields = {**fields, LOAN_ACCOUNT_FIELD: loan_account.id}
        management_group = management_group_of(costable)
        exact = costs is not None
        label = f"{issuer.label} {invoice_date} {fields.get('description') or ''}".strip()
        wanted = {"invoice_date": invoice_date, "periodicity": periodicity,
                  "amount": segments[0]["amount"] if segments else amount, **fields}
        match = InvoiceMatch()
        record = self.session.ensure(
            "Rechnung", label, [issuer, costable, billing_interval, issuer_account, account, series, loan_account],
            find=lambda: match.found(self._match_invoice(issuer, costable, wanted, exclusive=exact)),
            create=lambda: self._appended(INVOICES, self._invoice_body(
                issuer, costable, invoice_date, periodicity, amount, allocations, segments,
                billing_interval, issuer_account, account,
                {**fields, **self._tags_field(tags), **self._exact_fields(exact, segments, occurrences)})),
            context={"management_group": management_group, "billing_interval": billing_interval, "account": account,
                     "costable": costable},
        )
        self.session.claim(INVOICES, record.id)
        self._after_match(record, match, wanted, label)
        # Nicht mitgezogen (Aufteilung, eigene Zahlungen): keine weiteren Termine am neuen
        # Datum ergänzen, sonst stünde dieselbe Leistung doppelt in den Kosten.
        manual = match.reason is not None and record.data.get(COST_SYNC_FIELD) == COST_SYNC_MANUAL
        if record.existed and (allocations or segments) and not manual and not exact:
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
        if exact:
            self.exact_costs(record, costs)
        if payments is not None:
            self.exact_payments(record, payments)
        return record

    @staticmethod
    def _exact_fields(exact: bool, segments, occurrences) -> dict:
        """Mit genauen Kostenzeilen legt die Anwendung keine eigenen an – außer bei
        Betragsintervallen, die nur dieser Weg speichert (sie werden danach ersetzt)."""
        fields = {}
        if exact and not segments:
            fields[GENERATE_COSTS] = False
        if occurrences:
            fields["occurrences"] = [{"occurrence_date": date, "amount": amount} for date, amount in occurrences]
        return fields

    @staticmethod
    def _tags_field(tags) -> dict:
        """Tags für das Anlegen; ohne Angabe keine."""
        return {} if tags is None else {"tags": tag_names(tags)}

    def _update_settled(self, invoice: Record, settled: bool) -> str:
        return self._update_fields(invoice, {SETTLED_VIA_BILLING: settled})

    def _update_fields(self, invoice: Record, changes: dict) -> str:
        """Einzelne Felder einer vorhandenen Rechnung ändern; die Pflichtfelder von PUT
        kommen aus der Rechnung selbst."""
        body = without_none({field: invoice.data.get(field) for field in INVOICE_UPDATE_FIELDS})
        body["invoice_date"] = date_only(body.get("invoice_date"))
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

    def _match_invoice(self, issuer: Record, costable: Record, wanted: dict, exclusive: bool = False) -> "InvoiceMatch":
        """Sucht die Rechnung unter den noch nicht zugeordneten Rechnungen des Stellers (alle
        einmal geladen, nicht je Rechnung eine Anfrage): zuerst genau, dann über die
        Rechnungsnummer, dann über Betrag und Rechnungs- oder Buchungsdatum. ``exclusive``
        (genaue Kostenzeilen): auch genau gleiche Rechnungen sind verschiedene, eine schon
        zugeordnete wird nicht noch einmal gefunden."""
        self.session.note_search(INVOICES, issuer)
        assigned = [candidate for candidate in self._issuer_invoices(issuer)
                    if f"{candidate.get('costable_type')}:{candidate.get('costable_id')}" == costable_ref(costable)]
        # Genau gleich: auch eine in diesem Lauf schon angegebene (erneute Angabe, z. B. um
        # Termine zu ergänzen) – eine noch nicht zugeordnete zuerst.
        exact = sorted((candidate for candidate in assigned
                        if date_only(candidate.get("invoice_date")) == wanted["invoice_date"]
                        and self.matches(candidate, {"amount": wanted["amount"], "description": wanted.get("description")})
                        and not (exclusive and self.session.is_claimed(INVOICES, candidate.get("id")))),
                       key=lambda candidate: self.session.is_claimed(INVOICES, candidate.get("id")))
        if exact:
            return InvoiceMatch(exact[0])
        # Ähnlich: nur noch nicht zugeordnete, sonst fände ein zweiter Eintrag mit gleichem
        # Datum und Betrag (zwei Gebühren am selben Tag) die Rechnung des ersten.
        similar = [candidate for candidate in assigned
                   if not self.session.is_claimed(INVOICES, candidate.get("id"))
                   and normalize(candidate.get("periodicity")) == normalize(wanted["periodicity"])]
        number = normalize(wanted.get("invoice_number"))
        if number is not None:
            by_number = [c for c in similar if normalize(c.get("invoice_number")) == number]
            if by_number:
                return self._pick(by_number, wanted, MATCHED_BY_NUMBER)
        by_date = [c for c in similar if same(c.get("amount"), wanted["amount"])
                   and date_only(c.get("invoice_date")) == wanted["invoice_date"]]
        if by_date:
            return self._pick(by_date, wanted, MATCHED_BY_INVOICE_DATE)
        booking_date = wanted.get("booking_date")
        by_booking = [c for c in similar if booking_date is not None and same(c.get("amount"), wanted["amount"])
                      and date_only(c.get("booking_date")) == booking_date]
        return self._pick(by_booking, wanted, MATCHED_BY_BOOKING_DATE) if by_booking else InvoiceMatch()

    def _issuer_invoices(self, issuer: Record) -> list:
        return self.session.cached(INVOICES, {"invoice_issuer_id": issuer.id, "show_completed": True})

    def _pick(self, candidates: list, wanted: dict, reason: str) -> "InvoiceMatch":
        """Eine passende Rechnung, bei mehreren die mit gleicher Beschreibung; bleibt es
        mehrdeutig, keine (dann wird angelegt und vor einer Dublette gewarnt)."""
        if len(candidates) > 1:
            described = [c for c in candidates if same(c.get("description"), wanted.get("description"))]
            candidates = described if described else candidates
        if len(candidates) == 1:
            return InvoiceMatch(candidates[0], reason)
        return InvoiceMatch(ambiguous=candidates)

    def _after_match(self, record: Record, match: "InvoiceMatch", wanted: dict, label: str) -> None:
        """Wiedererkannt über Nummer oder Datum: abweichende Angaben übernehmen. Mehrdeutig:
        neu angelegt, als mögliche Dublette melden."""
        if match.ambiguous and not record.existed:
            others = "; ".join(self._describe(candidate) for candidate in match.ambiguous)
            self.session.report.notice("Rechnung", label, f"mögliche Dublette von: {others}")
            return
        if not record.existed or match.reason is None:
            return
        changes = self._corrections(record.data, wanted)
        if changes:
            self.session.apply("Rechnung angepasst", f"{label} (erkannt an {match.reason}: {', '.join(changes)})",
                               [record], lambda: self._correct(record, changes, label))

    @staticmethod
    def _corrections(current: dict, wanted: dict) -> dict:
        changes = {}
        for field in CORRECTABLE_FIELDS:
            value = wanted.get(field)
            have = date_only(current.get(field)) if field.endswith("_date") else current.get(field)
            if value is not None and not same(have, value):
                changes[field] = value
        if not same(current.get("amount"), wanted["amount"]):
            changes["amount"] = wanted["amount"]
        return changes

    def _correct(self, invoice: Record, changes: dict, label: str) -> str:
        outcome = self._update_fields(invoice, changes)
        moves_term = {"amount", "booking_date", "invoice_date"} & set(changes)
        if moves_term and (invoice.data.get(COST_SYNC_FIELD) == COST_SYNC_MANUAL
                           or invoice.data.get("periodicity") != PERIODICITY_ONCE):
            self.session.report.problem("Rechnung angepasst", label,
                                        "Betrag oder Termin geändert – Kostenzeilen und Zahlungen bitte von Hand prüfen "
                                        "(Aufteilung, eigene Zahlungen oder wiederkehrende Rechnung)")
        return outcome

    @staticmethod
    def _describe(invoice: dict) -> str:
        number = invoice.get("invoice_number")
        parts = [date_only(invoice.get("invoice_date")), f"{normalize(invoice.get('amount'))} €",
                 invoice.get("description"), f"Nr. {number}" if number else None, f"ID {invoice.get('id')}"]
        return " ".join(str(part) for part in parts if part)

    def finish(self) -> None:
        """Nach dem Lauf: Rechnungen der verwendeten Rechnungssteller, die keinem Eintrag der
        Datendatei zugeordnet wurden – veraltet (in der Datendatei geändert) oder doppelt.
        Nur als Hinweis; gelöscht wird nichts."""
        for issuer in self.session.searched(INVOICES):
            for candidate in self._issuer_invoices(issuer):
                if not self.session.is_claimed(INVOICES, candidate.get("id")):
                    self.session.report.notice("Rechnung", f"{issuer.label} {self._describe(candidate)}",
                                               "steht auf dem Server, aber nicht in der Datendatei")

    def _invoice_body(self, issuer, costable, invoice_date, periodicity, amount, allocations, segments,
                      billing_interval, issuer_account, account, fields) -> dict:
        group_id = management_group_of(costable).data.get("user_group_id")
        body = without_none({
            **fields, "invoice_issuer_id": issuer.id, "costable": costable_ref(costable), "invoice_date": invoice_date,
            "periodicity": periodicity, "invoice_issuer_account_id": issuer_account.id if issuer_account else None,
            "billing_interval_id": billing_interval.id if billing_interval else None,
            "account_id": account.id if account else None,
            # Ohne automatische Kostenzeilen keine Aufteilung (sie wählte den Weg mit Prognose).
            "allocations": None if fields.get(GENERATE_COSTS) is False else self._allocations(allocations, group_id) or None,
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

    def exact_costs(self, invoice: Record, entries) -> bool:
        """Setzt die Kostenzeilen einer Rechnung auf genau ``entries``: ``[(termin,
        kategorie, betrag, intervall[, notiz[, zuordnung]]), …]``. Fehlende werden angelegt,
        andere entfernt; die Prognose rechnet dabei nichts nach."""
        entries = list(entries)
        return self.session.apply(COSTS_KIND, f"{invoice.label} ({len(entries)})",
                                  [invoice, *self._records_in(entries, (3, 5))],
                                  lambda: self._write_costs(invoice, entries))

    def _write_costs(self, invoice: Record, entries: list) -> str:
        entries = [self._parts(entry, COST_PARTS, "Kostenzeile") for entry in entries]
        group_id = management_group_of(invoice).data.get("user_group_id")
        wanted = [self._cost_row(invoice, entry, group_id) for entry in entries]
        current = (self.session.get(f"{INVOICES}/{invoice.id}") or {}).get("costs") or []
        missing, stale = pair_rows(wanted, current, cost_key)
        for row in stale:
            self.client.delete(with_query(f"{COSTS}/{row['id']}", {REFRESH_FORECAST: False}))
        for row in missing:
            self.client.post(COSTS, {**row, **EXACT_FLAGS})
        return UPDATED if missing or stale else EXISTING

    def _cost_row(self, invoice: Record, entry, group_id: int | None) -> dict:
        period_date, category, amount, interval = entry[:4]
        note = entry[4] if len(entry) > 4 else None
        costable = entry[5] if len(entry) > 5 and entry[5] is not None else invoice.context.get("costable")
        costable_type, _, costable_id = costable_ref(costable).partition(":")
        return {"invoice_id": invoice.id, "costable_type": costable_type, "costable_id": int(costable_id),
                "billing_interval_id": interval.id, "cost_category_id": self.category_id(category, group_id),
                "amount": amount, "period_date": period_date, "note": note}

    def exact_payments(self, invoice: Record, entries) -> bool:
        """Setzt die Zahlungen einer Rechnung auf genau ``entries``: ``[(termin,
        zahlungsdatum, betrag[, konto]), …]``. Fehlende werden angelegt, andere entfernt;
        ohne Konto zählt eine Zahlung auf jedem Konto (die Anwendung wählt das Defaultkonto)."""
        entries = list(entries)
        return self.session.apply(PAYMENTS_KIND, f"{invoice.label} ({len(entries)})",
                                  [invoice, *self._records_in(entries, (3,))],
                                  lambda: self._write_payments(invoice, entries))

    def _write_payments(self, invoice: Record, entries: list) -> str:
        entries = [self._parts(entry, PAYMENT_PARTS, "Zahlung") for entry in entries]
        path = f"{INVOICES}/{invoice.id}/payments"
        wanted = [without_none({"period_date": entry[0], "payment_date": entry[1], "amount": entry[2],
                                "account_id": entry[3].id if len(entry) > 3 and entry[3] is not None else None})
                  for entry in entries]
        current = self.session.get(path) or []
        missing, stale = pair_rows(wanted, current, payment_key)
        for row in stale:
            self.client.delete(with_query(f"/invoice-payments/{row['id']}", {REFRESH_FORECAST: False}))
        for row in missing:
            self.client.post(path, {**row, **EXACT_FLAGS})
        return UPDATED if missing or stale else EXISTING

    @staticmethod
    def _records_in(entries: list, positions: tuple) -> list:
        """Die Datensätze (Intervall, Konto, Zuordnung) an diesen Stellen der Einträge –
        fehlt einer noch, ist die Änderung nur geplant bzw. wird übersprungen."""
        return [entry[position] for entry in entries if isinstance(entry, (list, tuple))
                for position in positions if len(entry) > position and isinstance(entry[position], Record)]

    @staticmethod
    def _parts(entry, sizes: tuple, what: str) -> tuple:
        if not isinstance(entry, (list, tuple)) or not sizes[0] <= len(entry) <= sizes[1]:
            raise DataError(f"{what} {entry!r}: erwartet {sizes[0]} bis {sizes[1]} Werte")
        return tuple(entry)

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


def cost_key(row: dict, wanted: dict | None = None) -> tuple:
    """Merkmale einer Kostenzeile, an denen eine gewünschte wiedererkannt wird."""
    return (date_only(row.get("period_date")), row.get("cost_category_id"), row.get("billing_interval_id"),
            normalize(row.get("amount")), normalize(row.get("note")), row.get("costable_type"),
            row.get("costable_id"))


def payment_key(row: dict, wanted: dict | None = None) -> tuple:
    """Merkmale einer Zahlung; ohne gewünschtes Konto zählt jedes Konto."""
    reference = row if wanted is None else wanted
    account = row.get("account_id") if "account_id" in reference else None
    return (date_only(row.get("period_date")), date_only(row.get("payment_date")), normalize(row.get("amount")), account)


def pair_rows(wanted: list, current: list, key) -> tuple[list, list]:
    """Ordnet gewünschte Zeilen vorhandenen zu (jede höchstens einmal). Liefert die
    fehlenden gewünschten und die übrigen vorhandenen Zeilen."""
    left = list(current)
    missing = []
    for row in wanted:
        match = next((index for index, have in enumerate(left) if key(have, row) == key(row)), None)
        if match is None:
            missing.append(row)
        else:
            left.pop(match)
    return missing, left


class InvoiceMatch:
    """Ergebnis der Suche nach einer Rechnung: die gefundene (``reason`` None bei genauem
    Treffer, sonst das Merkmal) oder mehrere mögliche (``ambiguous``)."""

    def __init__(self, candidate: dict | None = None, reason: str | None = None, ambiguous=()):
        self.candidate = candidate
        self.reason = reason
        self.ambiguous = list(ambiguous)

    def found(self, other: "InvoiceMatch") -> dict | None:
        """Übernimmt das Ergebnis einer Suche und liefert die gefundene Rechnung."""
        self.candidate, self.reason, self.ambiguous = other.candidate, other.reason, other.ambiguous
        return self.candidate
