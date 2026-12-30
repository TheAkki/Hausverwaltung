"""Verwaltungsstruktur: Verwaltungsgruppen, Abrechnungsintervalle, Konten,
Abrechnungsschlüssel, Verwaltungs- und Mieteinheiten, Mietverträge, Forderungen,
Sondervorauszahlungen, Umbuchungen, Saldenbuchungen, externe Sondertilgungen und
Anlagegüter."""

import os

from .base import Base, management_group_of, without_none
from .report import EXISTING, UPDATED
from .session import Record, date_only, same
from .tags import tag_names

LANDLORD_SCOPE_OVERRIDE = "override"
KONTOSYSTEM_FIELD = "kontosystem_enabled"
KONTOSYSTEM_LABEL = "Kontensystem einschalten"
BALANCE_POSITIONS = ("start", "end")
# Kontoarten: Bankkonto (Standard), Kredit, Einlage.
ACCOUNT_BANK = "bank"
ACCOUNT_LOAN = "loan"
ACCOUNT_CONTRIBUTION = "contribution"
ACCOUNT_TYPES = (ACCOUNT_BANK, ACCOUNT_LOAN, ACCOUNT_CONTRIBUTION)
ACCOUNT_TYPE_FIELD = "type"
# Pflichtfelder von PUT /accounts/{id}, aus dem vorhandenen Konto übernommen.
ACCOUNT_UPDATE_FIELDS = ("name", "description", "is_default", "start_date", "initial_balance")
# Pflichtfelder von PUT /settlement-claims/{id}, aus der vorhandenen Forderung übernommen.
CLAIM_UPDATE_FIELDS = ("billing_interval_id", "date", "amount", "booking_date", "notes")
CLAIM_DATE_FIELDS = ("date", "booking_date")
# Angaben der Datendatei, die auch für eine schon vorhandene Forderung gelten (wenn angegeben).
CLAIM_SYNC_FIELDS = ("booking_date", "notes")
SPECIAL_ADVANCE_KIND = "Sondervorauszahlung"
SPECIAL_ADVANCES = "/special-advance-payments"
# Felder einer Sondervorauszahlung, die auch eine schon vorhandene übernimmt (wie der Seeder).
SPECIAL_ADVANCE_FIELDS = ("billing_interval_id", "date", "amount", "booking_date", "notes")
FIXED_ASSET_KIND = "Anlagegut"
FIXED_ASSETS = "/fixed-assets"
FIXED_ASSET_MOVABLE = "movable"
FIXED_ASSET_BUILDING = "building"
FIXED_ASSET_TYPES = (FIXED_ASSET_MOVABLE, FIXED_ASSET_BUILDING)
FIXED_ASSET_DISPOSAL_TYPES = ("sale", "scrapping")
# Felder eines Anlageguts; PUT /fixed-assets/{id} braucht alle (ein fehlendes wird geleert).
FIXED_ASSET_FIELDS = ("type", "description", "acquisition_date", "acquisition_cost", "useful_life_years",
                      "depreciation_rate", "management_unit_id", "invoice_id", "disposal_date", "disposal_type", "notes")
FIXED_ASSET_DATE_FIELDS = ("acquisition_date", "disposal_date")
LEASE_INTERVAL_FIELDS = ("start_date", "end_date", "rent_amount", "occupant_count", "utility_advance_payment", "notes")
# Einstellungen einer Verwaltungsgruppe, die auch eine schon vorhandene übernimmt.
MANAGEMENT_GROUP_SETTINGS = ("variable_cost_forecast_mode", "billing_start")
FORECAST_MODES = ("last_booking", "regression", "none")
# Eine Forderung gehört zu einem Mietvertrag oder zu einer (leerstehenden) Mieteinheit.
CLAIM_OWNER_FIELDS = {"lease": "lease_id", "rental_unit": "rental_unit_id"}
CLAIM_OWNER_PATHS = {"lease": "/leases", "rental_unit": "/rental-units"}
MAINTENANCE_KIND = "Wartungsvertrag"
MAINTENANCE_CONTRACTS = "/maintenance-contracts"
MAINTENANCE_KEY_FIELDS = ("name", "type", "provider", "start_date")


class Structure(Base):
    def management_group(self, group: Record, description: str, kontosystem_enabled: bool = False,
                         variable_cost_forecast_mode: str | None = None, billing_start: str | None = None) -> Record:
        """Verwaltungsgruppe; wiedererkannt an der Beschreibung in allen eigenen Gruppen.
        Mit ``kontosystem_enabled=True`` wird das Kontensystem auch in einer schon
        vorhandenen Gruppe eingeschaltet (nie ausgeschaltet – Konten und Buchungen bleiben).
        ``variable_cost_forecast_mode`` (Prognosemodus: last_booking, regression, none) und
        ``billing_start`` gelten auch für eine schon vorhandene; ohne Angabe bleiben sie."""
        if variable_cost_forecast_mode is not None and variable_cost_forecast_mode not in FORECAST_MODES:
            raise ValueError(f"Prognosemodus {variable_cost_forecast_mode!r}: erlaubt sind {', '.join(FORECAST_MODES)}.")
        settings = without_none({"variable_cost_forecast_mode": variable_cost_forecast_mode, "billing_start": billing_start})
        record = self.session.ensure(
            "Verwaltungsgruppe", description, [group],
            find=lambda: self.first_match(self.session.cached("/management-groups"), {"description": description}),
            create=lambda: self._created("/management-groups", {
                "description": description, "user_group_id": group.id, "kontosystem_enabled": kontosystem_enabled,
                **settings}),
            context={"costable_type": "management_group"},
        )
        if kontosystem_enabled and record.existed and not record.data.get(KONTOSYSTEM_FIELD):
            self.session.apply(KONTOSYSTEM_LABEL, record.label, [record], lambda: self._enable_kontosystem(record))
        if record.existed and not self._settings_match(record.data, settings):
            self.session.apply("Einstellungen", record.label, [record], lambda: self._update_settings(record, settings))
        return record

    @staticmethod
    def _settings_match(current: dict, settings: dict) -> bool:
        return all(same(date_only(current.get(field)), value) for field, value in settings.items())

    def _update_settings(self, management_group: Record, settings: dict) -> str:
        """Prognosemodus bzw. Abrechnungsbeginn ändern; Standardvorlage sendet der Client
        nicht und ändert sie daher nicht."""
        current = self.session.get(f"/management-groups/{management_group.id}")
        self.client.put(f"/management-groups/{management_group.id}", {
            "description": current["description"], "user_group_id": current["user_group_id"],
            KONTOSYSTEM_FIELD: bool(current.get(KONTOSYSTEM_FIELD)), **settings})
        management_group.data.update(settings)
        self.session.forget("/management-groups")
        return UPDATED

    def _enable_kontosystem(self, management_group: Record) -> str:
        """Schaltet nur das Kontensystem ein; Beschreibung und Benutzergruppe bleiben,
        Standardvorlage und Prognosemodus sendet der Client nicht und ändert sie daher nicht."""
        current = self.session.get(f"/management-groups/{management_group.id}")
        if current.get(KONTOSYSTEM_FIELD):
            return EXISTING
        self.client.put(f"/management-groups/{management_group.id}", {
            "description": current["description"], "user_group_id": current["user_group_id"], KONTOSYSTEM_FIELD: True})
        management_group.data[KONTOSYSTEM_FIELD] = True
        return UPDATED

    def management_group_landlord(self, management_group: Record, **fields) -> bool:
        """Abweichender Vermieter nur für diese Verwaltungsgruppe."""
        return self.session.apply(
            "Vermieter", management_group.label, [management_group],
            lambda: self.client.put(f"/management-groups/{management_group.id}/landlord",
                                    {**fields, "scope": LANDLORD_SCOPE_OVERRIDE}) and None)

    def move_management_group(self, management_group: Record, group: Record,
                              default_billing_template: Record | None = None) -> bool:
        """Verwaltungsgruppe in eine (gemeinsame) Gruppe verschieben und ihre
        Standardvorlage setzen."""
        return self.session.apply(
            "Verwaltungsgruppe verschieben", f"{management_group.label} → {group.label}",
            [management_group, group, default_billing_template],
            lambda: self._move(management_group, group, default_billing_template))

    def _move(self, management_group: Record, group: Record, template: Record | None) -> str:
        current = self.session.get(f"/management-groups/{management_group.id}")
        target = {"user_group_id": group.id, "default_billing_template_id": template.id if template else None}
        if self.matches(current, target):
            return EXISTING
        self.client.put(f"/management-groups/{management_group.id}", {
            "description": current["description"], "kontosystem_enabled": bool(current.get("kontosystem_enabled")), **target})
        management_group.data.update(target)
        return UPDATED

    def billing_interval(self, management_group: Record, start_date: str, end_date: str,
                         description: str | None = None) -> Record:
        """Abrechnungsintervall (meist ein Kalenderjahr)."""
        path = f"/management-groups/{management_group.id}/billing-intervals"
        return self.session.ensure(
            "Abrechnungsintervall", f"{management_group.label} {start_date}–{end_date}", [management_group],
            find=lambda: next((i for i in self.session.cached(path)
                               if date_only(i["start_date"]) == start_date and date_only(i["end_date"]) == end_date), None),
            create=lambda: self._created_in(path, "/billing-intervals", {
                "management_group_id": management_group.id, "start_date": start_date, "end_date": end_date,
                "description": description}),
        )

    def account(self, management_group: Record, name: str, start_date: str, initial_balance: float = 0.0,
                account_type: str | None = None, **fields) -> Record:
        """Konto der Verwaltungsgruppe (Kontensystem), z. B. Girokonto oder Rücklage.
        ``start_date`` und ``initial_balance`` (Startsaldo) bilden die Initialbuchung: Davor
        steht das Konto auf 0,00 €, und früher kann nichts gebucht werden. Beide gelten auch
        für ein schon vorhandenes Konto (wie beim Seeder). ``account_type`` ist die Kontoart
        (``ACCOUNT_BANK``, ``ACCOUNT_LOAN`` für einen Kredit, ``ACCOUNT_CONTRIBUTION`` für
        eine Einlage); ohne Angabe ein Bankkonto bzw. unverändert. Eine Angabe gilt auch für
        ein schon vorhandenes Konto."""
        if account_type is not None and account_type not in ACCOUNT_TYPES:
            raise ValueError(f"Kontoart {account_type!r}: erlaubt sind {', '.join(ACCOUNT_TYPES)}.")
        if account_type is not None:
            fields = {**fields, ACCOUNT_TYPE_FIELD: account_type}
        initial = {"start_date": start_date, "initial_balance": initial_balance}
        record = self.session.ensure(
            "Konto", f"{management_group.label}: {name}", [management_group],
            find=lambda: self.first_match(self._details(management_group).get("accounts") or [], {"name": name}),
            create=lambda: self._created_in(self._details_path(management_group), "/accounts", {
                **fields, **initial, "name": name, "management_group_id": management_group.id}),
            context={"management_group": management_group},
        )
        if record.existed and not self._initial_matches(record.data, initial):
            self.session.apply("Initialbuchung", record.label, [record],
                               lambda: self._update_initial(management_group, record, initial))
        if record.existed and account_type is not None and record.data.get(ACCOUNT_TYPE_FIELD) != account_type:
            self.session.apply("Kontoart", record.label, [record],
                               lambda: self._update_account(management_group, record, {ACCOUNT_TYPE_FIELD: account_type}))
        return record

    @staticmethod
    def _initial_matches(account: dict, initial: dict) -> bool:
        return date_only(account.get("start_date")) == initial["start_date"] \
            and same(account.get("initial_balance"), initial["initial_balance"])

    def _update_initial(self, management_group: Record, account: Record, initial: dict) -> str:
        body = {"name": account.data["name"], "description": account.data.get("description"),
                "is_default": bool(account.data.get("is_default")), **initial}
        account.data.update(self.client.put(f"/accounts/{account.id}", body))
        self.session.forget(self._details_path(management_group))
        return UPDATED

    def _update_account(self, management_group: Record, account: Record, changes: dict) -> str:
        """Einzelne Felder eines vorhandenen Kontos ändern; die Pflichtfelder von PUT kommen
        aus dem Konto selbst."""
        body = {field: account.data.get(field) for field in ACCOUNT_UPDATE_FIELDS}
        body["start_date"] = date_only(body["start_date"])
        body["is_default"] = bool(body["is_default"])
        account.data.update(self.client.put(f"/accounts/{account.id}", {**body, **changes}))
        self.session.forget(self._details_path(management_group))
        return UPDATED

    def balance(self, management_group: Record, account: Record, booking_date: str, position: str, balance: float,
                comment: str | None = None) -> Record:
        """Saldenbuchung: Kontostand ``balance`` zu Beginn (``position="start"``) oder am Ende
        (``"end"``) des Tages; die Buchungshöhe berechnet die Anwendung. Wiedererkannt an
        Konto, Datum und Zeitpunkt; Betrag und Notiz gelten auch für eine schon vorhandene
        (wie beim Seeder)."""
        if position not in BALANCE_POSITIONS:
            raise ValueError(f"Zeitpunkt {position!r}: erlaubt sind {' oder '.join(BALANCE_POSITIONS)}.")
        values = {"balance": balance, "comment": comment}
        record = self.session.ensure(
            "Saldenbuchung", f"{account.label} {booking_date} {position}", [management_group, account],
            find=lambda: self._find_balance(management_group, account, booking_date, position),
            create=lambda: self._created_in(self._details_path(management_group), f"/accounts/{account.id}/balance-bookings", {
                "booking_date": booking_date, "position": position, **values}),
        )
        if record.existed and not self.matches(record.data, values):
            self.session.apply("Saldenbuchung", record.label, [record],
                               lambda: self._update_balance(management_group, record, booking_date, position, values))
        return record

    def _find_balance(self, management_group: Record, account: Record, booking_date: str, position: str) -> dict | None:
        details = next((a for a in self._details(management_group).get("accounts") or [] if a["id"] == account.id), {})
        return next((b for b in details.get("balance_bookings") or []
                     if date_only(b.get("booking_date")) == booking_date and b.get("position") == position), None)

    def _update_balance(self, management_group: Record, booking: Record, booking_date: str, position: str,
                        values: dict) -> str:
        booking.data.update(self.client.put(f"/balance-bookings/{booking.id}", {
            "booking_date": booking_date, "position": position, **values}))
        self.session.forget(self._details_path(management_group))
        return UPDATED

    def allocation_key(self, management_group: Record, category: str, allocation_key: str) -> bool:
        """Abrechnungsschlüssel einer Kategorie in dieser Verwaltungsgruppe
        (person_count, area, individual oder rental_unit)."""
        return self.session.apply(
            "Abrechnungsschlüssel", f"{management_group.label}: {category} = {allocation_key}", [management_group],
            lambda: self.client.put(
                f"/management-groups/{management_group.id}/cost-categories/"
                f"{self.category_id(category, management_group.data.get('user_group_id'))}",
                {"allocation_key": allocation_key}) and None)

    def management_unit(self, management_group: Record, street: str, postal_code: str, city: str,
                        description: str | None = None) -> Record:
        """Verwaltungseinheit (Haus); wiedererkannt an der Anschrift."""
        key = {"management_group_id": management_group.id, "street": street, "postal_code": postal_code, "city": city}
        return self.session.ensure(
            "Verwaltungseinheit", f"{street}, {city}", [management_group],
            find=lambda: self.first_match(self.session.cached("/management-units"), key),
            create=lambda: self._appended("/management-units", {**key, "description": description}),
            context={"costable_type": "management_unit", "management_group": management_group},
        )

    def rental_unit(self, management_unit: Record, type: str, description: str | None = None, **fields) -> Record:
        """Mieteinheit (Wohnung, Garage, Stellplatz); wiedererkannt an Typ und Beschreibung."""
        key = {"management_unit_id": management_unit.id, "type": type, "description": description}
        return self.session.ensure(
            "Mieteinheit", f"{management_unit.label}: {type} {description or ''}".strip(), [management_unit],
            find=lambda: self.first_match(self.session.cached("/rental-units"), key),
            create=lambda: self._appended("/rental-units", {**fields, **key}),
            context={"costable_type": "rental_unit", "management_group": management_group_of(management_unit)},
        )

    def lease(self, rental_unit: Record, start_date: str, tenants=(), coupled_to: Record | None = None,
              intervals=(), documents=(), **fields) -> Record:
        """Mietvertrag mit Mietern oder – für eine nicht abrechnungsrelevante Mieteinheit –
        gekoppelt an einen anderen Mietvertrag. ``intervals`` sind die Mietintervalle
        (Kaltmiete, Vorauszahlung, Personen ab einem Datum); das erste legt die
        Anwendung selbst an, es wird auf die angegebenen Werte gesetzt. ``documents``
        sind Dateien (z. B. Vertrag, Übergabeprotokoll), relativ zur Datendatei."""
        lease = self.session.ensure(
            "Mietvertrag", f"{rental_unit.label} ab {start_date}", [rental_unit, coupled_to, *tenants],
            find=lambda: self._find_lease(rental_unit, start_date),
            create=lambda: self._appended("/leases", self._lease_body(rental_unit, start_date, tenants, coupled_to, fields)),
            context={"costable_type": "lease", "management_group": management_group_of(rental_unit)},
        )
        if intervals:
            self.session.apply("Mietintervalle", lease.label, [lease], lambda: self._sync_intervals(lease, list(intervals)))
        for path in self._as_paths(documents):
            self.lease_document(lease, path)
        return lease

    def lease_document(self, lease: Record, path: str, description: str | None = None) -> bool:
        """Weiteres Dokument eines Mietvertrags hochladen, relativ zur Datendatei, optional
        mit Beschreibung. Hat der Mietvertrag schon ein Dokument mit diesem Dateinamen,
        bleibt es (wie beim Seeder); weitere Dateien kommen hinzu. Dateien für einen
        Platzhalter (DSGVO, Mietvertrag, …) lädt slot_document() hoch."""
        fields = {"description": description} if description else None
        return self.session.apply("Mietvertragsdokument", f"{lease.label}: {os.path.basename(path)}", [lease],
                                  lambda: self._upload_document(self._lease_path(lease), path, fields))

    def _find_lease(self, rental_unit: Record, start_date: str) -> dict | None:
        return next((lease for lease in self.session.cached("/leases", {"show_expired": True})
                     if lease.get("rental_unit_id") == rental_unit.id and date_only(lease.get("start_date")) == start_date), None)

    @staticmethod
    def _lease_body(rental_unit: Record, start_date: str, tenants, coupled_to: Record | None, fields: dict) -> dict:
        body = {**fields, "rental_unit_id": rental_unit.id, "start_date": start_date}
        if coupled_to is not None:
            return {**body, "assignment_mode": "reference", "coupled_to_lease_id": coupled_to.id}
        return {**body, "assignment_mode": "tenants", "tenant_ids": [tenant.id for tenant in tenants]}

    def _sync_intervals(self, lease: Record, wanted: list) -> str:
        """Fehlende Intervalle anhängen und danach alle auf die gewünschten Werte setzen
        (beim Anhängen kürzt die Anwendung das vorige Intervall)."""
        existing = {date_only(i["start_date"]): i for i in self._lease_details(lease).get("lease_intervals") or []}
        outcome = EXISTING
        for interval in sorted(wanted, key=lambda item: item["start_date"]):
            if interval["start_date"] not in existing:
                existing[interval["start_date"]] = self.client.post("/lease-intervals", {**interval, "lease_id": lease.id})
                outcome = UPDATED
        for interval in wanted:
            current = existing[interval["start_date"]]
            if not all(same(date_only(current.get(field)), interval.get(field)) for field in LEASE_INTERVAL_FIELDS):
                values = {field: interval.get(field) for field in LEASE_INTERVAL_FIELDS}
                self.client.put(f"/lease-intervals/{current['id']}", values)
                outcome = UPDATED
        if outcome != EXISTING:
            self.session.forget(self._lease_path(lease))
        return outcome

    def settlement_claim(self, lease: Record, billing_interval: Record, date: str, amount: float,
                         file: str | None = None, tags=None, account: Record | None = None, **fields) -> Record:
        """Forderung aus der Betriebskostenabrechnung (positiv = Nachzahlung) an einem
        Mietvertrag oder – für Leerstand – an einer Mieteinheit; ``file`` ist
        ein Beleg, relativ zur Datendatei. ``tags`` sind ihre Tags (Liste oder "BKA, 2025");
        eine Angabe gilt auch für eine schon vorhandene Forderung. ``account`` ist das Konto,
        auf dem sie mit ``booking_date`` im Kontostand zählt (ohne Angabe das Defaultkonto).
        Wiedererkannt an Mietvertrag, Abrechnungsintervall und Datum; Betrag, Konto und – wenn
        angegeben – ``booking_date`` und ``notes`` gelten auch für eine vorhandene Forderung."""
        owner_type = self._claim_owner_type(lease)
        record = self.session.ensure(
            "Forderung", f"{lease.label}: {date}", [lease, billing_interval] + ([account] if account else []),
            find=lambda: self._find_claim(lease, billing_interval, date),
            create=lambda: self._created_in(self._claim_owner_path(lease), "/settlement-claims", {
                **fields, **({} if tags is None else {"tags": tag_names(tags)}),
                **({} if account is None else {"account_id": account.id}),
                CLAIM_OWNER_FIELDS[owner_type]: lease.id, "billing_interval_id": billing_interval.id,
                "date": date, "amount": amount}),
        )
        if record.existed and tags is not None:
            self.tag(record, tags)
        if record.existed:
            self._sync_claim(record, self._claim_changes(record, amount, fields), account)
        if file is not None:
            self.attach_file(record, file)
        return record

    @staticmethod
    def _claim_changes(record: Record, amount: float, fields: dict) -> dict:
        """Angaben der Datendatei, die von der vorhandenen Forderung abweichen."""
        wanted = {"amount": amount, **{field: fields[field] for field in CLAIM_SYNC_FIELDS if field in fields}}
        current = {field: record.data.get(field) for field in wanted}
        current.update({field: date_only(current[field]) for field in CLAIM_DATE_FIELDS if field in current})
        return {field: value for field, value in wanted.items() if not same(current[field], value)}

    def _sync_claim(self, record: Record, changes: dict, account: Record | None) -> bool:
        """Vorhandene Forderung angleichen: abweichende Werte und – wie bei Rechnungen – ein
        anderes Konto in einem Aufruf."""
        move = account is not None and record.data.get("account_id") != account.id
        if not changes and not move:
            return False
        label = f"{record.label}: Konto {account.label}" if move else record.label
        return self.session.apply("Forderung", label, [record] + ([account] if move else []),
                                  lambda: self._put_claim(record, changes, account if move else None))

    def _put_claim(self, record: Record, changes: dict, account: Record | None) -> str:
        values = {field: record.data.get(field) for field in CLAIM_UPDATE_FIELDS}
        values.update({field: date_only(values[field]) for field in CLAIM_DATE_FIELDS})
        values.update(changes)
        body = {**values, **({} if account is None else {"account_id": account.id})}
        record.data = self.client.put(f"/settlement-claims/{record.id}", body)
        for owner_type, field in CLAIM_OWNER_FIELDS.items():
            if record.data.get(field):
                self.session.forget(f"{CLAIM_OWNER_PATHS[owner_type]}/{record.data[field]}")
        return UPDATED

    @staticmethod
    def _claim_owner_type(owner: Record) -> str:
        owner_type = owner.context.get("costable_type", "lease")
        if owner_type not in CLAIM_OWNER_FIELDS:
            raise ValueError(f"Eine Forderung gehört zu einem Mietvertrag oder einer Mieteinheit, nicht zu {owner.kind}.")
        return owner_type

    def _claim_owner_path(self, owner: Record) -> str:
        return f"{CLAIM_OWNER_PATHS[self._claim_owner_type(owner)]}/{owner.id}"

    def _find_claim(self, lease: Record, billing_interval: Record, date: str) -> dict | None:
        cached = self.session.cached(self._claim_owner_path(lease))
        claims = (cached[0] if cached else {}).get("settlement_claims") or []
        return next((claim for claim in claims
                     if claim.get("billing_interval_id") == billing_interval.id and date_only(claim.get("date")) == date), None)

    def special_advance_payment(self, lease: Record, billing_interval: Record, date: str, amount: float,
                                booking_date: str | None = None, notes: str | None = None,
                                account: Record | None = None, file: str | None = None) -> Record:
        """Sondervorauszahlung des Mieters (zusätzliche Betriebskostenvorauszahlung für das
        Abrechnungsintervall, ``amount`` positiv) – auf derselben Ebene wie eine Forderung.
        Mit ``booking_date`` zählt sie im Kontostand von ``account`` (ohne Angabe das
        Defaultkonto) und mindert das Ergebnis der Abrechnung. Wiedererkannt an Mietvertrag,
        Abrechnungsintervall und Datum; Betrag, Buchungsdatum, Notiz und Konto gelten auch für
        eine schon vorhandene (wie beim Seeder). ``file`` ist ein Beleg relativ zur Datendatei."""
        values = {"billing_interval_id": billing_interval.id, "date": date, "amount": amount,
                  "booking_date": booking_date, "notes": notes}
        record = self.session.ensure(
            SPECIAL_ADVANCE_KIND, f"{lease.label}: {date}", [lease, billing_interval] + ([account] if account else []),
            find=lambda: self._find_special_advance(lease, billing_interval, date),
            create=lambda: self._created_in(self._lease_path(lease), SPECIAL_ADVANCES, {
                **values, **({} if account is None else {"account_id": account.id}), "lease_id": lease.id}),
        )
        if record.existed and self._special_advance_differs(record, values, account):
            self.session.apply(SPECIAL_ADVANCE_KIND, record.label, [record],
                               lambda: self._put_special_advance(record, values, account))
        if file is not None:
            self.attach_file(record, file)
        return record

    def _find_special_advance(self, lease: Record, billing_interval: Record, date: str) -> dict | None:
        payments = self._lease_details(lease).get("special_advance_payments") or []
        return next((payment for payment in payments
                     if payment.get("billing_interval_id") == billing_interval.id
                     and date_only(payment.get("date")) == date), None)

    @staticmethod
    def _special_advance_differs(record: Record, values: dict, account: Record | None) -> bool:
        if account is not None and record.data.get("account_id") != account.id:
            return True
        return not all(same(date_only(record.data.get(field)), values.get(field)) for field in SPECIAL_ADVANCE_FIELDS)

    def _put_special_advance(self, record: Record, values: dict, account: Record | None) -> str:
        body = {**values, **({} if account is None else {"account_id": account.id})}
        record.data = self.client.put(f"{SPECIAL_ADVANCES}/{record.id}", body)
        self.session.forget(f"/leases/{record.data.get('lease_id')}")
        return UPDATED

    def transfer(self, management_group: Record, source: Record, target: Record, transfer_date: str, amount: float,
                 comment: str | None = None, file: str | None = None) -> Record:
        """Umbuchung zwischen zwei Konten derselben Verwaltungsgruppe; ``file`` ist ein
        Beleg, relativ zur Datendatei."""
        record = self.session.ensure(
            "Umbuchung", f"{source.label} → {target.label} {transfer_date}", [management_group, source, target],
            find=lambda: self._find_transfer(management_group, source, target, transfer_date, amount),
            create=lambda: self._created_in(f"/management-groups/{management_group.id}", "/account-transfers", {
                "management_group_id": management_group.id, "from_account_id": source.id, "to_account_id": target.id,
                "transfer_date": transfer_date, "amount": amount, "comment": comment}),
        )
        if file is not None:
            self.attach_file(record, file)
        return record

    def external_repayment(self, management_group: Record, account: Record, repayment_date: str, amount: float,
                           comment: str | None = None, file: str | None = None) -> Record:
        """Externe Sondertilgung eines Kredits (``account`` mit ``ACCOUNT_LOAN``), z. B. ein
        Tilgungszuschuss: mindert die Restschuld, ohne dass ein anderes Konto belastet wird.
        ``amount`` ist positiv, ``file`` ein Beleg relativ zur Datendatei. Wiedererkannt an
        Konto, Datum und Betrag; die Notiz gilt auch für eine schon vorhandene (wie beim
        Seeder)."""
        record = self.session.ensure(
            "Sondertilgung", f"{account.label} {repayment_date}", [management_group, account],
            find=lambda: self._find_external_repayment(management_group, account, repayment_date, amount),
            create=lambda: self._created_in(self._details_path(management_group), f"/accounts/{account.id}/external-repayments", {
                "repayment_date": repayment_date, "amount": amount, "comment": comment}),
        )
        if record.existed and record.data.get("comment") != comment:
            self.session.apply("Sondertilgung", record.label, [record],
                               lambda: self._update_external_repayment(management_group, record, repayment_date, amount, comment))
        if file is not None:
            self.attach_file(record, file)
        return record

    def _find_external_repayment(self, management_group: Record, account: Record, repayment_date: str, amount: float):
        details = next((a for a in self._details(management_group).get("accounts") or [] if a["id"] == account.id), {})
        return next((r for r in details.get("external_repayments") or []
                     if date_only(r.get("repayment_date")) == repayment_date and same(r.get("amount"), amount)), None)

    def _update_external_repayment(self, management_group: Record, record: Record, repayment_date: str, amount: float,
                                   comment: str | None) -> str:
        body = {"repayment_date": repayment_date, "amount": amount, "comment": comment}
        record.data.update(self.client.put(f"/external-repayments/{record.id}", body))
        self.session.forget(self._details_path(management_group))
        return UPDATED

    def _find_transfer(self, management_group: Record, source: Record, target: Record, transfer_date: str, amount: float):
        account = next((a for a in self._details(management_group).get("accounts") or [] if a["id"] == source.id), {})
        return next((t for t in account.get("transfers_out") or []
                     if t.get("to_account_id") == target.id and date_only(t.get("transfer_date")) == transfer_date
                     and same(t.get("amount"), amount)), None)

    def maintenance_contract(self, management_group: Record, name: str, type: str, provider: str, start_date: str,
                             end_date: str | None = None) -> Record:
        """Wartungsvertrag der Verwaltungsgruppe (z. B. Heizungswartung); wiedererkannt an
        Name, Art, Anbieter und Beginn. Das Ende gilt auch für einen schon vorhandenen."""
        key = {"name": name, "type": type, "provider": provider, "start_date": start_date}
        record = self.session.ensure(
            MAINTENANCE_KIND, f"{management_group.label}: {name}", [management_group],
            find=lambda: self._find_maintenance_contract(management_group, key),
            create=lambda: self._created_in(self._details_path(management_group), MAINTENANCE_CONTRACTS, {
                **key, "end_date": end_date, "management_group_id": management_group.id}),
        )
        if record.existed and not same(date_only(record.data.get("end_date")), end_date):
            self.session.apply(MAINTENANCE_KIND, record.label, [record],
                               lambda: self._put_maintenance_contract(management_group, record, key, end_date))
        return record

    def _find_maintenance_contract(self, management_group: Record, key: dict) -> dict | None:
        contracts = self._details(management_group).get("maintenance_contracts") or []
        return next((contract for contract in contracts
                     if all(same(date_only(contract.get(field)) if field == "start_date" else contract.get(field), key[field])
                            for field in MAINTENANCE_KEY_FIELDS)), None)

    def _put_maintenance_contract(self, management_group: Record, record: Record, key: dict, end_date: str | None) -> str:
        record.data = self.client.put(f"{MAINTENANCE_CONTRACTS}/{record.id}", {
            **key, "end_date": end_date, "management_group_id": management_group.id})
        self.session.forget(self._details_path(management_group))
        return UPDATED

    def fixed_asset(self, management_group: Record, description: str, acquisition_date: str, acquisition_cost: float,
                    useful_life_years: int | None = None, depreciation_rate: float | None = None,
                    type: str = FIXED_ASSET_MOVABLE, management_unit: Record | None = None, invoice: Record | None = None,
                    disposal_date: str | None = None, disposal_type: str | None = None,
                    notes: str | None = None) -> Record:
        """Anlagegut für die Abschreibung (AfA): ein beweglicher Gegenstand (``type``
        ``FIXED_ASSET_MOVABLE``) mit ``useful_life_years`` oder ein Gebäude
        (``FIXED_ASSET_BUILDING``, nur der Gebäudeanteil) mit ``depreciation_rate`` in Prozent –
        genau eines von beiden. Optional mit Verwaltungseinheit, Rechnung (Beleg) und Abgang
        (``disposal_type`` "sale" oder "scrapping"). Wiedererkannt an Verwaltungsgruppe,
        Bezeichnung, Anschaffungsdatum und Rechnung; die übrigen Werte gelten auch für ein
        schon vorhandenes (wie beim Seeder)."""
        if type not in FIXED_ASSET_TYPES:
            raise ValueError(f"Art {type!r}: erlaubt sind {' oder '.join(FIXED_ASSET_TYPES)}.")
        if disposal_type is not None and disposal_type not in FIXED_ASSET_DISPOSAL_TYPES:
            raise ValueError(f"Abgangsart {disposal_type!r}: erlaubt sind {' oder '.join(FIXED_ASSET_DISPOSAL_TYPES)}.")
        values = {"type": type, "description": description, "acquisition_date": acquisition_date,
                  "acquisition_cost": acquisition_cost, "useful_life_years": useful_life_years,
                  "depreciation_rate": depreciation_rate,
                  "management_unit_id": management_unit.id if management_unit else None,
                  "invoice_id": invoice.id if invoice else None,
                  "disposal_date": disposal_date, "disposal_type": disposal_type, "notes": notes}
        parents = [management_group] + [parent for parent in (management_unit, invoice) if parent is not None]
        path = self._fixed_assets_path(management_group)
        record = self.session.ensure(
            FIXED_ASSET_KIND, f"{description} {acquisition_date}", parents,
            find=lambda: self._find_fixed_asset(management_group, values),
            create=lambda: self._created_in(path, FIXED_ASSETS, {**values, "management_group_id": management_group.id}),
        )
        if record.existed and self._fixed_asset_differs(record, values):
            self.session.apply(FIXED_ASSET_KIND, record.label, [record],
                               lambda: self._put_fixed_asset(management_group, record, values))
        return record

    @staticmethod
    def _fixed_assets_path(management_group: Record) -> str:
        return f"/management-groups/{management_group.id}/fixed-assets"

    def _find_fixed_asset(self, management_group: Record, values: dict) -> dict | None:
        assets = self.session.cached(self._fixed_assets_path(management_group))
        return next((asset for asset in assets
                     if same(asset.get("description"), values["description"])
                     and date_only(asset.get("acquisition_date")) == values["acquisition_date"]
                     and asset.get("invoice_id") == values["invoice_id"]), None)

    @staticmethod
    def _fixed_asset_differs(record: Record, values: dict) -> bool:
        def stored(field):
            value = record.data.get(field)
            return date_only(value) if field in FIXED_ASSET_DATE_FIELDS else value
        return not all(same(stored(field), values.get(field)) for field in FIXED_ASSET_FIELDS)

    def _put_fixed_asset(self, management_group: Record, record: Record, values: dict) -> str:
        record.data = self.client.put(f"{FIXED_ASSETS}/{record.id}", values)
        self.session.forget(self._fixed_assets_path(management_group))
        return UPDATED

    @staticmethod
    def _lease_path(lease: Record) -> str:
        return f"/leases/{lease.id}"

    def _lease_details(self, lease: Record) -> dict:
        """Mietvertrag mit Intervallen, Forderungen, Sondervorauszahlungen und Dokumenten, einmal
        geladen bis zur nächsten
        eigenen Änderung daran."""
        cached = self.session.cached(self._lease_path(lease))
        return cached[0] if cached else {}

    @staticmethod
    def _details_path(management_group: Record) -> str:
        return f"/management-groups/{management_group.id}"

    def _details(self, management_group: Record) -> dict:
        path = self._details_path(management_group)
        cached = self.session.cached(path)
        return cached[0] if cached else {}

    def _created_in(self, cached_path: str, path: str, body: dict) -> dict:
        self.session.forget(cached_path)
        return self.client.post(path, body)
