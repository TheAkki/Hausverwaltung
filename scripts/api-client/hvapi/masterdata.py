"""Stammdaten einer Gruppe: Vermieter, Mieter, Rechnungssteller, Kategorien, Vorlagen."""

import os

from .base import SEPARATOR, Base, without_none
from .report import CREATED, DELETED, EXISTING, UPDATED
from .session import FAILED, DataError, Record, same

TENANT_KEY_FIELDS = ("first_name", "last_name", "street", "postal_code", "city")
# Pflichtfelder von PUT /tenants/{id} außer den Schlüsselfeldern.
TENANT_GROUP_FIELD = "user_group_id"
ISSUER_KEY_FIELDS = ("name", "postal_code", "city")
TEMPLATE_TEXT_FIELDS = ("content", "css_content", "header", "footer")
# Kennzeichen einer Tilgungskategorie (Anteil für das Darlehenskonto einer Rechnung).
LOAN_REPAYMENT_FIELD = "is_loan_repayment"
# Feld von GET /user mit der persönlichen Gruppe (fehlt bei Servern vor dieser Funktion).
PERSONAL_GROUP_FIELD = "personal_group"
PERSONAL_GROUP_LABEL = "persönliche Gruppe"
UNUSED_ACCOUNTS_ENDPOINT = "unused-issuer-accounts"
UNUSED_ACCOUNT_KIND = "Kundenaccount"


def unused_accounts_path(group: Record) -> str:
    return f"/groups/{group.id}/{UNUSED_ACCOUNTS_ENDPOINT}"


def unused_account_label(account: dict) -> str:
    """Wie bei issuer_account(): "Rechnungssteller Kundennummer (Beschreibung)"."""
    if not isinstance(account, dict):
        return str(account)
    issuer = account.get("invoice_issuer") or {}
    name = issuer.get("full_name") or issuer.get("name") or ""
    label = account.get("label") or account.get("customer_number") or ""
    return f"{name} {label}".strip()


def issuer_account_label(issuer: Record, customer_number: str, description) -> str:
    """Wie die Oberfläche: "Rechnungssteller Kundennummer (Beschreibung)"; ohne
    Beschreibung entfallen die Klammern."""
    label = f"{issuer.label} {customer_number}"
    text = description.strip() if isinstance(description, str) else ""
    return f"{label} ({text})" if text else label


class MasterData(Base):
    def group(self, name: str, create: bool = False, description: str | None = None) -> Record:
        """Eine Gruppe, in der du Mitglied bist, z. B. "Gruppe von Anna" oder eine
        gemeinsame Gruppe.

        Mit ``create=True`` legst du die Gruppe selbst an, falls es sie noch nicht gibt;
        du bist dann Besitzer und Admin. Ohne den Schalter muss sie schon existieren
        (z. B. vom Administrator eingerichtet) – so erzeugt ein Tippfehler im Namen
        keine neue Gruppe."""
        if create:
            return self.session.ensure(
                "Gruppe", name, [],
                find=lambda: self._find_group(name),
                create=lambda: self.client.post("/groups", without_none({"name": name, "description": description})),
            )
        found = self._find_group(name)
        if found is None:
            self.session.report.problem("Gruppe", name, "nicht gefunden – selbst anlegen mit create=True "
                                                        "oder vom Administrator anlegen lassen.")
            return Record("Gruppe", name, state=FAILED)
        self.session.report.record(EXISTING, "Gruppe", name)
        return Record("Gruppe", name, found["id"], found)

    def personal_group(self) -> Record:
        """Deine persönliche Gruppe ("Gruppe von <Name>"). Sie entsteht automatisch mit
        deinem Konto; ihr Name wird von der API gelesen statt erraten – er ändert sich,
        wenn du oder die Gruppe umbenannt werdet."""
        me = self.session.get("/user") or {}
        if PERSONAL_GROUP_FIELD not in me:
            return self._personal_group_problem("der Server liefert sie nicht – er ist älter als dieses Skript. "
                                                "Bitte die Hausverwaltung auf dem Server aktualisieren.")
        group = me[PERSONAL_GROUP_FIELD]
        if not group:
            return self._personal_group_problem("nicht vorhanden – sie wurde gelöscht.")
        self.session.report.record(EXISTING, "Gruppe", group["name"])
        return Record("Gruppe", group["name"], group["id"], group)

    def _personal_group_problem(self, message: str) -> Record:
        self.session.report.problem("Gruppe", PERSONAL_GROUP_LABEL, message)
        return Record("Gruppe", PERSONAL_GROUP_LABEL, state=FAILED)

    def _find_group(self, name: str) -> dict | None:
        return next((g for g in self.session.get("/groups") or [] if g.get("name") == name), None)

    def group_landlord(self, group: Record, **fields) -> bool:
        """Vermieter der Gruppe (erscheint z. B. in der Betriebskostenabrechnung)."""
        return self.session.apply("Vermieter", group.label, [group],
                                  lambda: self.client.put(f"/groups/{group.id}/landlord", fields) and None)

    def tenant(self, group: Record, documents=(), **fields) -> Record:
        """Mieter; wiedererkannt an Name und Anschrift. ``documents`` sind Dateien des
        Mieters (z. B. Ausweiskopie, Selbstauskunft), relativ zur Datendatei. Weitere
        Angaben (z. B. ``iban``, ``email``) gelten auch für einen vorhandenen Mieter;
        was die Datendatei nicht nennt, bleibt unverändert."""
        key = {field: fields.get(field) for field in TENANT_KEY_FIELDS}
        tenant = self.session.ensure(
            "Mieter", " ".join(str(v) for v in (fields.get("first_name"), fields.get("last_name")) if v), [group],
            find=lambda: self.first_match(self.session.cached("/tenants"), {"user_group_id": group.id, **key}),
            create=lambda: self._appended("/tenants", {**fields, "user_group_id": group.id}),
        )
        if tenant.existed:
            self._sync_tenant(tenant, fields)
        for path in self._as_paths(documents):
            self.tenant_document(tenant, path)
        return tenant

    def _sync_tenant(self, tenant: Record, fields: dict) -> bool:
        """Vorhandenen Mieter an die übrigen Angaben der Datendatei angleichen."""
        changes = {field: value for field, value in fields.items()
                   if field not in TENANT_KEY_FIELDS and not same(tenant.data.get(field), value)}
        if not changes:
            return False
        return self.session.apply("Mieter", tenant.label, [tenant], lambda: self._put_tenant(tenant, changes))

    def _put_tenant(self, tenant: Record, changes: dict) -> str:
        body = {field: tenant.data.get(field) for field in (TENANT_GROUP_FIELD, *TENANT_KEY_FIELDS)}
        # Die zwischengespeicherte Mieterliste hält denselben Datensatz – dort mit angleichen.
        tenant.data.update(self.client.put(f"/tenants/{tenant.id}", {**body, **changes}))
        return UPDATED

    def tenant_document(self, tenant: Record, path: str) -> bool:
        """Dokument eines Mieters hochladen, relativ zur Datendatei. Hat der Mieter schon
        ein Dokument mit diesem Dateinamen, bleibt es (wie beim Seeder)."""
        return self.session.apply("Mieterdokument", f"{tenant.label}: {os.path.basename(path)}", [tenant],
                                  lambda: self._upload_document(f"/tenants/{tenant.id}", path))

    def copy_tenant(self, tenant: Record, group: Record, documents: bool = False) -> Record:
        """Mieter in eine andere Gruppe kopieren (das Original bleibt). Gibt es dort schon
        einen gleichen Mieter (Name und Anschrift), wird er verwendet. Mit
        ``documents=True`` kommen seine Dokumente mit, die dort noch fehlen."""
        key = {field: tenant.data.get(field) for field in TENANT_KEY_FIELDS}
        copy = self.session.ensure(
            "Mieter", f"{tenant.label} → {group.label}", [tenant, group],
            find=lambda: self.first_match(self.session.cached("/tenants"), {"user_group_id": group.id, **key}),
            create=lambda: self._copied_tenant(tenant, group, documents),
        )
        if documents and copy.existed:
            self.session.apply("Mieterdokumente", f"{tenant.label} → {group.label}", [copy],
                               lambda: self._copy_missing_documents(tenant, copy, group))
        return copy

    def _copied_tenant(self, tenant: Record, group: Record, documents: bool) -> dict:
        copied = self.client.post(f"/tenants/{tenant.id}/copy", {"user_group_id": group.id, "with_documents": documents})
        self.session.forget("/tenants")
        return copied

    def _copy_missing_documents(self, tenant: Record, copy: Record, group: Record) -> str:
        before = len((self.session.get(f"/tenants/{copy.id}") or {}).get("documents") or [])
        after = len(self._copied_tenant(tenant, group, True).get("documents") or [])
        return UPDATED if after > before else EXISTING

    def move_tenant(self, tenant: Record, group: Record) -> bool:
        """Mieter samt Dokumenten in eine andere Gruppe verschieben. Das geht nur, solange
        er keinem Mietvertrag zugeordnet ist; sonst meldet die API ein Problem – dann
        ``copy_tenant`` verwenden."""
        return self.session.apply("Mieter verschieben", f"{tenant.label} → {group.label}", [tenant, group],
                                  lambda: self._moved_tenant(tenant, group))

    def _moved_tenant(self, tenant: Record, group: Record) -> str:
        if tenant.data.get("user_group_id") == group.id:
            return EXISTING
        moved = self.client.post(f"/tenants/{tenant.id}/move", {"user_group_id": group.id})
        tenant.data.update({"user_group_id": moved.get("user_group_id", group.id)})
        self.session.forget("/tenants")
        return UPDATED

    def invoice_issuer(self, group: Record, **fields) -> Record:
        """Rechnungssteller (Firma oder Person); wiedererkannt an Name, PLZ und Ort."""
        key = {field: fields.get(field) for field in ISSUER_KEY_FIELDS}
        return self.session.ensure(
            "Rechnungssteller", fields.get("name", ""), [group],
            find=lambda: self.first_match(self.session.cached("/invoice-issuers"), {"user_group_id": group.id, **key}),
            create=lambda: self._created("/invoice-issuers", {**fields, "user_group_id": group.id}),
        )

    def issuer_account(self, issuer: Record, customer_number: str, **fields) -> Record:
        """Kundenaccount beim Rechnungssteller (z. B. Strom und Wasser getrennt);
        wiedererkannt an Kundennummer und Beschreibung (wie im Seeder). So bleiben zwei
        Accounts unter derselben Kundennummer getrennt, z. B. "Fernwärme" und
        "Betriebskostenabrechnung"."""
        key = {"customer_number": customer_number, "description": fields.get("description")}
        return self.session.ensure(
            "Kundenaccount", issuer_account_label(issuer, customer_number, fields.get("description")), [issuer],
            find=lambda: self.first_match(issuer.data.get("accounts") or [], key),
            create=lambda: self.client.post("/invoice-issuer-accounts", {
                **fields, "customer_number": customer_number, "invoice_issuer_id": issuer.id}),
        )

    def unused_issuer_accounts(self, group: Record) -> list[dict]:
        """Leere Kundenaccounts der Gruppe: Accounts ihrer Rechnungssteller, die keine
        Rechnung verwendet (Gruppen-Administration). Nur für Admins der Gruppe; liest
        auch im Trockenlauf. Jeder Eintrag hat u. a. ``id``, ``customer_number``,
        ``label`` und ``invoice_issuer`` (mit ``full_name``)."""
        if not group.ready:
            return []
        return self.session.get(unused_accounts_path(group)) or []

    def delete_unused_issuer_accounts(self, group: Record, accounts=None) -> int:
        """Löscht leere Kundenaccounts der Gruppe – alle oder nur die übergebenen
        Einträge aus ``unused_issuer_accounts()``. Der Server prüft jeden noch einmal:
        Verwendet ihn inzwischen eine Rechnung, bleibt er und erscheint als Problem.
        Im Trockenlauf wird nur angezeigt, was gelöscht würde. Liefert die Anzahl."""
        targets = self.unused_issuer_accounts(group) if accounts is None else list(accounts)
        return sum(1 for account in targets if self.session.apply(
            UNUSED_ACCOUNT_KIND, unused_account_label(account), [group],
            lambda account=account: self._delete_unused_account(group, account)))

    def _delete_unused_account(self, group: Record, account: dict) -> str:
        account_id = account.get("id") if isinstance(account, dict) else None
        if not isinstance(account_id, int) or isinstance(account_id, bool):
            raise DataError("kein Eintrag aus unused_issuer_accounts() – es fehlt die id.")
        self.client.delete(f"{unused_accounts_path(group)}/{account_id}")
        return DELETED

    def category(self, group: Record, name: str, is_relevant_for_billing: bool = True, is_tax_relevant: bool = True,
                 is_loan_repayment: bool = False) -> Record:
        """Eigene Kostenkategorie; Unterkategorien mit "Haupt::Unter" (die Hauptkategorie
        muss schon existieren; sie bestimmt Abrechnungs- und Steuerrelevanz).
        ``is_loan_repayment`` kennzeichnet eine Tilgungskategorie (Anteil für das
        Darlehenskonto)."""
        return self.session.ensure(
            "Kategorie", name, [group],
            find=lambda: self.first_match(self.session.cached("/cost-categories"), {"name": name, "user_group_id": group.id}),
            create=lambda: self._create_category(group, name, is_relevant_for_billing, is_tax_relevant, is_loan_repayment),
        )

    def _create_category(self, group: Record, name: str, billing: bool, tax: bool, loan: bool = False) -> dict:
        parent, _, own = name.rpartition(SEPARATOR)
        body = {"user_group_id": group.id, "name": own, "is_relevant_for_billing": billing, "is_tax_relevant": tax}
        if loan:
            body[LOAN_REPAYMENT_FIELD] = True
        if parent:
            body["parent_id"] = self.category_id(parent, group.id)
        return self._created("/cost-categories", body)

    def billing_template(self, group: Record, name: str, header_image: str | None = None,
                         footer_image: str | None = None, images: dict | None = None, **fields) -> Record:
        """Vorlage der Betriebskostenabrechnung, optional mit Kopf- und Fußbild (Pfade zu
        Bilddateien) und weiteren Bildern ``images={"unterschrift": "dateien/u.png"}``,
        im Template als ``$images['unterschrift']`` verfügbar.

        Gibt es die Vorlage schon, werden geänderte Texte (``content``, ``css_content``,
        ``header``, ``footer``) übernommen. Ein vorhandenes Kopf- oder Fußbild bleibt, ein
        fehlendes wird ergänzt. Weitere Bilder werden ergänzt; eins mit gleichem Namen,
        aber anderem Dateinamen wird ersetzt."""
        slot_images = {"header_image": header_image, "footer_image": footer_image}
        record = self.session.ensure(
            "Vorlage", name, [group],
            find=lambda: self.first_match(self.session.cached("/billing-templates"), {"name": name, "user_group_id": group.id}),
            create=lambda: self._create_template(group, name, slot_images, fields),
        )
        if record.existed and self._template_changed(record, fields):
            self.session.apply("Vorlage", name, [group], lambda: self._update_template(record, group, fields))
        if record.existed:
            self._complete_slot_images(record, slot_images)
        for image_name, path in (images or {}).items():
            self.session.apply("Vorlagenbild", f"{name}: {image_name}", [record],
                               lambda image_name=image_name, path=path: self._put_template_image(record, image_name, path))
        return record

    def _complete_slot_images(self, template: Record, slots: dict) -> None:
        """Ergänzt Kopf- bzw. Fußbild einer vorhandenen Vorlage, die noch keins hat."""
        for field, path in slots.items():
            if path is not None and not template.data.get(f"{field}_path"):
                self.session.apply("Vorlagenbild", f"{template.label}: {field}", [template],
                                   lambda field=field, path=path: self._upload_slot_image(template, field, path))

    def _upload_slot_image(self, template: Record, field: str, path: str) -> str:
        endpoint = f"/billing-templates/{template.id}/{field.replace('_', '-')}"
        template.data.update(self.client.upload(endpoint, {}, {field: self.file(path)}))
        self.session.forget("/billing-templates")
        return CREATED

    def _put_template_image(self, template: Record, image_name: str, path: str) -> str:
        file_name, content = self.file(path)
        current = next((i for i in template.data.get("images") or [] if i.get("name") == image_name), None)
        if current is not None and current.get("original_name") == file_name:
            return EXISTING
        endpoint = f"/billing-templates/{template.id}/images"
        image = self.client.upload(endpoint, {"name": image_name}, {"image": (file_name, content)})
        others = [i for i in template.data.get("images") or [] if i.get("name") != image_name]
        template.data["images"] = [*others, image]
        self.session.forget("/billing-templates")
        return UPDATED if current is not None else CREATED

    def _template_changed(self, template: Record, fields: dict) -> bool:
        return not self.matches(template.data, {field: fields[field] for field in TEMPLATE_TEXT_FIELDS if field in fields})

    def _update_template(self, template: Record, group: Record, fields: dict) -> str:
        current = {field: template.data.get(field) for field in TEMPLATE_TEXT_FIELDS}
        body = {**current, **fields, "name": template.label, "user_group_id": group.id}
        self.session.forget("/billing-templates")
        template.data.update(self.client.put(f"/billing-templates/{template.id}", body))
        return UPDATED

    def _create_template(self, group: Record, name: str, slot_images: dict, fields: dict) -> dict:
        body = {**fields, "name": name, "user_group_id": group.id}
        self.session.forget("/billing-templates")
        files = {field: self.file(path) for field, path in slot_images.items() if path is not None}
        if not files:
            return self.client.post("/billing-templates", body)
        return self.client.upload("/billing-templates", body, files)
