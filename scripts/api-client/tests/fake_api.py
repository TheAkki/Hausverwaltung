# KI-generiert
"""Eine kleine REST-API im Speicher, die die von hvapi genutzten Endpunkte nachbildet."""

import re
from collections import defaultdict
from urllib.parse import parse_qs, urlsplit

from hvapi.client import ApiError

PAGE_SIZE = 2
# Angemeldeter Benutzer, solange sich kein Test anders anmeldet (Konto aus beispiel/).
DEFAULT_USER_EMAIL = "anna.beispiel@example.com"
GLOBAL_CATEGORIES = ("Wasserversorgung", "Entwässerung", "Zinsen", "Tilgung")
DOCUMENT_SLOTS = ("privacy", "contract", "handover_move_in", "handover_move_out", "deposit_receipt", "deposit_payout")


class FakeApi:
    def __init__(self):
        self.next_id = 1
        self.calls = []
        self.failures = {}
        self.data = defaultdict(list)
        self.queries = []
        for name in GLOBAL_CATEGORIES:
            self._add("cost-categories", {"name": name, "user_group_id": None})
        self.rent_unmatched = set()
        self.current_email = DEFAULT_USER_EMAIL
        # False bildet einen Server nach, der GET /user noch ohne persönliche Gruppe liefert.
        self.personal_group_supported = True
        # Checkbox je (Mietvertrag, Platzhalter) und Dokumenten-Warnung je (Gruppe, Platzhalter).
        self.document_checks = {}
        self.warning_settings = {}
        # KI-generiert: Antwort von PUT /invoices/{id} – Kostenzeile/Zahlung mitgezogen?
        self.cost_sync = "unchanged"
        # KI-generiert: Konto, das eine Zahlung ohne Angabe bekommt (Defaultkonto).
        self.default_account = None

    # --- Hilfen -----------------------------------------------------------

    def _add(self, kind, values):
        item = {"id": self.next_id, **values}
        self.next_id += 1
        self.data[kind].append(item)
        return item

    def _get(self, kind, item_id):
        return next(item for item in self.data[kind] if item["id"] == int(item_id))

    def fail(self, method, pattern, status=422, times=1):
        self.failures[(method, pattern)] = [status] * times

    def count(self, method, prefix):
        return sum(1 for call in self.calls if call[0] == method and call[1].startswith(prefix))

    @staticmethod
    def _page(items, query):
        page = int(query.get("page", ["1"])[0])
        last = max(1, -(-len(items) // PAGE_SIZE))
        return {"data": items[(page - 1) * PAGE_SIZE:page * PAGE_SIZE], "current_page": page, "last_page": last}

    # --- Verteiler ----------------------------------------------------------

    def handle(self, method, path, body=None, files=None):
        parts = urlsplit(path)
        route, query = parts.path, parse_qs(parts.query)
        self.calls.append((method, route, body))
        # KI-generiert: Suchparameter je Aufruf (z. B. DELETE …?refresh_forecast=0)
        self.queries.append((method, route, query))
        for (fail_method, pattern), statuses in self.failures.items():
            if fail_method == method and re.fullmatch(pattern, route) and statuses:
                raise ApiError(method, route, statuses.pop(0), {"message": "abgelehnt", "errors": {"feld": ["kaputt"]}})
        for pattern, handler in self._routes(method):
            match = re.fullmatch(pattern, route)
            if match:
                return handler(*match.groups(), body=body or {}, query=query, files=files)
        raise ApiError(method, route, 404, {"message": "unbekannt"})

    def _routes(self, method):
        return {
            "GET": [
                (r"/user", self.current_user),
                (r"/users", self.list_users), (r"/users/(\d+)", self.show_user), (r"/groups", self.list_groups),
                (r"/groups/(\d+)", self.show_group), (r"/tenants", self.paged("tenants")),
                (r"/groups/(\d+)/unused-issuer-accounts", self.unused_issuer_accounts),
                (r"/tenants/(\d+)", self.show_tenant),
                (r"/invoice-issuers", self.paged("invoice-issuers")), (r"/cost-categories", self.plain("cost-categories")),
                (r"/billing-templates", self.plain("billing-templates")),
                (r"/management-groups", self.plain("management-groups")),
                (r"/management-groups/(\d+)", self.show_management_group),
                (r"/management-groups/(\d+)/billing-intervals", self.list_intervals),
                (r"/management-groups/(\d+)/fixed-assets", self.list_fixed_assets),
                (r"/management-units", self.plain("management-units")), (r"/rental-units", self.plain("rental-units")),
                (r"/leases", self.plain("leases")), (r"/leases/(\d+)", self.show_lease), (r"/invoices", self.list_invoices),
                (r"/invoices/(\d+)", self.show_invoice), (r"/invoices/(\d+)/payments", self.list_payments),
                (r"/rental-units/(\d+)", self.show_rental_unit),
                (r"/invoice-series", self.list_series),
                (r"/tags", self.list_tags),
                (r"/leases/(\d+)/document-status", self.document_status),
                (r"/groups/(\d+)/document-warnings", self.document_warnings),
                (r"/missing-documents", lambda body, query, files: self.data["missing-documents"]),
            ],
            "POST": [
                (r"/login", self.login), (r"/logout", self.ok), (r"/users", self.create_user), (r"/groups", self.create_group),
                (r"/users/(\d+)/tokens", self.create_token),
                (r"/groups/(\d+)/members", self.add_member), (r"/tenants", self.creator("tenants")),
                (r"/invoice-issuers", lambda body, query, files: self._add("invoice-issuers", {**body, "accounts": []})),
                (r"/invoice-issuer-accounts", self.create_issuer_account),
                (r"/cost-categories", self.create_category), (r"/billing-templates", self.create_template),
                (r"/billing-templates/(\d+)/(header-image|footer-image)", self.template_slot_image),
                (r"/billing-templates/(\d+)/images", self.template_image),
                (r"/management-groups", self.creator("management-groups")), (r"/billing-intervals", self.creator("intervals")),
                (r"/accounts", self.create_account), (r"/account-transfers", self.creator("transfers")),
                (r"/accounts/(\d+)/balance-bookings", self.create_balance),
                (r"/accounts/(\d+)/external-repayments", self.create_external_repayment),
                (r"/external-repayments/(\d+)/file", self.file_attacher("external-repayments")),
                (r"/management-units", self.creator("management-units")), (r"/rental-units", self.creator("rental-units")),
                (r"/leases", self.create_lease), (r"/lease-intervals", self.creator("lease-intervals")),
                (r"/settlement-claims", self.create_claim), (r"/invoices", self.create_invoice),
                (r"/invoice-series", self.create_series),
                (r"/invoices/(\d+)/receipts", self.add_receipt), (r"/invoices/(\d+)/series", self.extend_series),
                (r"/settlement-claims/(\d+)/file", self.file_attacher("settlement-claims")),
                (r"/special-advance-payments", self.creator("special-advance-payments")),
                (r"/fixed-assets", self.creator("fixed-assets")),
                (r"/special-advance-payments/(\d+)/file", self.file_attacher("special-advance-payments")),
                (r"/leases/(\d+)/documents", self.add_lease_document),
                (r"/tenants/(\d+)/documents", self.add_tenant_document),
                (r"/tenants/(\d+)/copy", self.copy_tenant), (r"/tenants/(\d+)/move", self.move_tenant),
                (r"/account-transfers/(\d+)/file", self.file_attacher("transfers")),
                (r"/invoices/(\d+)/bookings", self.book), (r"/leases/(\d+)/rent-payments/book", self.book_rent),
                (r"/costs", self.creator("costs")), (r"/invoices/(\d+)/payments", self.create_payment),
                (r"/maintenance-contracts", self.creator("maintenance-contracts")),
            ],
            "PUT": [
                (r"/groups/(\d+)/landlord", self.ok), (r"/management-groups/(\d+)/landlord", self.ok),
                (r"/management-groups/(\d+)/cost-categories/(\d+)", self.ok),
                (r"/management-groups/(\d+)", self.update_management_group), (r"/lease-intervals/(\d+)", self.update_interval),
                (r"/billing-templates/(\d+)", self.update_template),
                (r"/invoices/(\d+)", self.update_invoice),
                (r"/invoices/(\d+)/tags", self.tag_setter("invoices")),
                (r"/settlement-claims/(\d+)/tags", self.tag_setter("settlement-claims")),
                (r"/settlement-claims/(\d+)", self.updater("settlement-claims")),
                (r"/special-advance-payments/(\d+)", self.updater("special-advance-payments")),
                (r"/fixed-assets/(\d+)", self.updater("fixed-assets")),
                (r"/accounts/(\d+)", self.updater("accounts")), (r"/balance-bookings/(\d+)", self.updater("balances")),
                (r"/external-repayments/(\d+)", self.updater("external-repayments")),
                (r"/users/(\d+)/tokens/(\d+)", self.set_token_abilities),
                (r"/leases/(\d+)/document-checks", self.set_document_checks),
                (r"/groups/(\d+)/document-warnings", self.set_document_warnings),
                (r"/maintenance-contracts/(\d+)", self.updater("maintenance-contracts")),
                (r"/tenants/(\d+)", self.updater("tenants")),
            ],
            "PATCH": [(r"/groups/(\d+)/members/(\d+)", self.set_role)],
            "DELETE": [(r"/groups/(\d+)/unused-issuer-accounts/(\d+)", self.delete_unused_issuer_account),
                       (r"/tags/(\d+)", self.delete_tag), (r"/costs/(\d+)", self.deleter("costs")),
                       (r"/invoice-payments/(\d+)", self.deleter("payments"))],
        }.get(method, [])

    # --- Allgemein ----------------------------------------------------------

    def ok(self, *args, **kwargs):
        return None

    def plain(self, kind):
        return lambda body, query, files: list(self.data[kind])

    def paged(self, kind):
        return lambda body, query, files: self._page(list(self.data[kind]), query)

    def creator(self, kind, **defaults):
        return lambda body, query, files: self._add(kind, {**defaults, **body})

    def login(self, body, query, files):
        self.current_email = body["email"]
        return {"token": f"token-{body['email']}"}

    def current_user(self, body, query, files):
        """GET /user: angemeldeter Benutzer samt persönlicher Gruppe (erste eigene Gruppe)."""
        user = next(u for u in self.data["users"] if u["email"] == self.current_email)
        if not self.personal_group_supported:
            return dict(user)
        own = [g for g in self.data["groups"] if g["owner_id"] == user["id"]]
        personal = min(own, key=lambda g: g["id"]) if own else None
        return {**user, "personal_group": {"id": personal["id"], "name": personal["name"]} if personal else None}

    # --- Benutzer und Gruppen -------------------------------------------------

    def list_users(self, body, query, files):
        email = query.get("email", [None])[0]
        return self._page([u for u in self.data["users"] if email is None or u["email"] == email], query)

    def create_user(self, body, query, files):
        user = self._add("users", {"name": body["name"], "email": body["email"]})
        self._add("groups", {"name": f"Gruppe von {body['name']}", "owner_id": user["id"],
                             "users": [{"id": user["id"], "pivot": {"role": "admin"}}]})
        return user

    def create_token(self, user_id, body, query, files):
        self._get("users", user_id)
        token = self._add("tokens", {"name": body["name"], "user_id": int(user_id), "abilities": []})
        return {**token, "token": f"{token['id']}|fake-token-{token['id']}"}

    def set_token_abilities(self, user_id, token_id, body, query, files):
        token = self._get("tokens", token_id)
        if token["user_id"] != int(user_id):
            raise ApiError("PUT", f"/users/{user_id}/tokens/{token_id}", 404, {"message": "unbekannt"})
        token["abilities"] = list(body["abilities"])
        return {"id": token["id"], "abilities": token["abilities"]}

    def show_user(self, user_id, body, query, files):
        groups = [g for g in self.data["groups"] if any(u["id"] == int(user_id) for u in g["users"])]
        return {**self._get("users", user_id), "groups": groups}

    def list_groups(self, body, query, files):
        return list(self.data["groups"])

    def show_group(self, group_id, body, query, files):
        return self._get("groups", group_id)

    def create_group(self, body, query, files):
        # Ohne owner_id legt der angemeldete Benutzer die Gruppe für sich selbst an.
        owner = body.get("owner_id")
        return self._add("groups", {"name": body["name"], "owner_id": owner, "description": body.get("description"),
                                    "users": [{"id": owner, "pivot": {"role": "admin"}}]})

    def add_member(self, group_id, body, query, files):
        user = next(u for u in self.data["users"] if u["email"] == body["email"])
        role = body.get("role") or "user"
        if role not in ("admin", "user", "viewer"):
            raise AssertionError(f"unbekannte Rolle {role!r}")
        self._get("groups", group_id)["users"].append({"id": user["id"], "pivot": {"role": role}})

    def set_role(self, group_id, user_id, body, query, files):
        member = next(u for u in self._get("groups", group_id)["users"] if u["id"] == int(user_id))
        member["pivot"]["role"] = body["role"]

    # --- Stammdaten -----------------------------------------------------------

    def create_issuer_account(self, body, query, files):
        account = self._add("invoice-issuer-accounts", body)
        self._get("invoice-issuers", body["invoice_issuer_id"])["accounts"].append(account)
        return account

    def _unused_accounts(self, group_id):
        """Wie die echte API: Accounts der Rechnungssteller der Gruppe ohne Rechnung."""
        used = {invoice.get("invoice_issuer_account_id") for invoice in self.data["invoices"]}
        return [{**account, "label": account["customer_number"], "invoice_issuer": {
                    "id": issuer["id"], "name": issuer["name"], "full_name": issuer["name"]}}
                for issuer in self.data["invoice-issuers"] if issuer.get("user_group_id") == int(group_id)
                for account in issuer["accounts"] if account["id"] not in used]

    def unused_issuer_accounts(self, group_id, body, query, files):
        return self._unused_accounts(group_id)

    def delete_unused_issuer_account(self, group_id, account_id, body, query, files):
        if int(account_id) not in {account["id"] for account in self._unused_accounts(group_id)}:
            raise ApiError("DELETE", f"/groups/{group_id}/unused-issuer-accounts/{account_id}", 422,
                           {"message": "verwendet", "errors": {"invoice_issuer_account": ["wird verwendet"]}})
        for issuer in self.data["invoice-issuers"]:
            issuer["accounts"] = [account for account in issuer["accounts"] if account["id"] != int(account_id)]
        self.data["invoice-issuer-accounts"] = [a for a in self.data["invoice-issuer-accounts"] if a["id"] != int(account_id)]

    def create_category(self, body, query, files):
        name = body["name"]
        if body.get("parent_id"):
            name = f"{self._get('cost-categories', body['parent_id'])['name']}::{name}"
        return self._add("cost-categories", {"name": name, "user_group_id": body["user_group_id"]})

    def create_template(self, body, query, files):
        files = files or {}
        return self._add("billing-templates", {
            **body, "has_image": "header_image" in files,
            "header_image_path": "kopf.png" if "header_image" in files else None,
            "footer_image_path": "fuss.png" if "footer_image" in files else None, "images": [],
        })

    # KI-generiert
    def template_slot_image(self, template_id, slot, body, query, files):
        template = self._get("billing-templates", template_id)
        template[f"{slot.replace('-', '_')}_path"] = files[slot.replace("-", "_")][0]
        return dict(template)

    # KI-generiert
    def template_image(self, template_id, body, query, files):
        template = self._get("billing-templates", template_id)
        image = {"id": self.next_id, "name": body["name"], "original_name": files["image"][0]}
        self.next_id += 1
        template["images"] = [i for i in template.get("images", []) if i["name"] != body["name"]] + [image]
        return image

    def update_template(self, template_id, body, query, files):
        template = self._get("billing-templates", template_id)
        template.update(body)
        return dict(template)

    # --- Struktur -------------------------------------------------------------

    def show_management_group(self, group_id, body, query, files):
        accounts = [{**a, "transfers_out": [t for t in self.data["transfers"] if t["from_account_id"] == a["id"]],
                     "balance_bookings": [b for b in self.data["balances"] if b["account_id"] == a["id"]],
                     "external_repayments": [r for r in self.data["external-repayments"] if r["account_id"] == a["id"]]}
                    for a in self.data["accounts"] if a["management_group_id"] == int(group_id)]
        contracts = [c for c in self.data["maintenance-contracts"] if c["management_group_id"] == int(group_id)]
        return {**self._get("management-groups", group_id), "accounts": accounts, "maintenance_contracts": contracts}

    def create_account(self, body, query, files):
        """POST /accounts: Startdatum (Initialbuchung) ist Pflicht."""
        if not body.get("start_date"):
            raise ApiError("POST", "/accounts", 422, {"message": "Startdatum fehlt", "errors": {"start_date": ["Pflicht"]}})
        return self._add("accounts", body)

    def create_balance(self, account_id, body, query, files):
        return self._add("balances", {**body, "account_id": int(account_id)})

    def create_external_repayment(self, account_id, body, query, files):
        """POST /accounts/{id}/external-repayments: nur auf einem Kredit."""
        if self._get("accounts", account_id).get("type") != "loan":
            raise ApiError("POST", "/external-repayments", 422,
                           {"message": "kein Kredit", "errors": {"account_id": ["kein Kredit"]}})
        return self._add("external-repayments", {**body, "account_id": int(account_id)})

    def updater(self, kind):
        def update(item_id, body, query, files):
            item = self._get(kind, item_id)
            item.update(body)
            return dict(item)
        return update

    def update_management_group(self, group_id, body, query, files):
        self._get("management-groups", group_id).update(body)

    # KI-generiert
    def list_fixed_assets(self, group_id, body, query, files):
        return [a for a in self.data["fixed-assets"] if a["management_group_id"] == int(group_id)]

    def list_intervals(self, group_id, body, query, files):
        return [i for i in self.data["intervals"] if i["management_group_id"] == int(group_id)]

    def create_lease(self, body, query, files):
        lease = self._add("leases", body)
        self._add("lease-intervals", {"lease_id": lease["id"], "start_date": f"{body['start_date']}T00:00:00.000000Z",
                                      "end_date": None, "rent_amount": "0.00", "occupant_count": 1,
                                      "utility_advance_payment": "0.00", "notes": None})
        return lease

    def show_lease(self, lease_id, body, query, files):
        return {**self._get("leases", lease_id),
                "lease_intervals": [i for i in self.data["lease-intervals"] if i["lease_id"] == int(lease_id)],
                "settlement_claims": [c for c in self.data["settlement-claims"] if c.get("lease_id") == int(lease_id)],
                "special_advance_payments": [p for p in self.data["special-advance-payments"]
                                             if p["lease_id"] == int(lease_id)],
                "documents": [d for d in self.data["lease-documents"] if d["lease_id"] == int(lease_id)]}

    # KI-generiert
    def add_lease_document(self, lease_id, body, query, files):
        self._get("leases", lease_id)
        name = files["file"][0]
        slot = body.get("slot")
        if slot:
            self.data["lease-documents"] = [d for d in self.data["lease-documents"]
                                            if not (d["lease_id"] == int(lease_id) and d.get("slot") == slot)]
        return self._add("lease-documents", {"lease_id": int(lease_id), "file_path": f"lease-documents/{name}",
                                             "original_name": name, "slot": slot,
                                             "description": None if slot else body.get("description")})

    # --- Dokumentenplatzhalter (KI-generiert) ----------------------------------

    def document_status(self, lease_id, body, query, files):
        self._get("leases", lease_id)
        documents = {d.get("slot"): d for d in self.data["lease-documents"] if d["lease_id"] == int(lease_id)}
        return [{"slot": slot, "document": documents.get(slot),
                 "checked_by_lease": self.document_checks.get((int(lease_id), slot), True),
                 "state": "present" if slot in documents else "missing"} for slot in DOCUMENT_SLOTS]

    def set_document_checks(self, lease_id, body, query, files):
        for slot, active in body["checks"].items():
            self.document_checks[(int(lease_id), slot)] = active
        return self.document_status(lease_id, body, query, files)

    def document_warnings(self, group_id, body, query, files):
        return [{"slot": slot, "active": True, "warning_start": "lease_start",
                 **self.warning_settings.get((int(group_id), slot), {})}
                for slot in DOCUMENT_SLOTS]

    def set_document_warnings(self, group_id, body, query, files):
        for slot, values in body["warnings"].items():
            self.warning_settings.setdefault((int(group_id), slot), {}).update(values)
        return self.document_warnings(group_id, body, query, files)

    def show_tenant(self, tenant_id, body, query, files):
        return {**self._get("tenants", tenant_id),
                "documents": [d for d in self.data["tenant-documents"] if d["tenant_id"] == int(tenant_id)]}

    def add_tenant_document(self, tenant_id, body, query, files):
        self._get("tenants", tenant_id)
        name = files["file"][0]
        return self._add("tenant-documents", {"tenant_id": int(tenant_id), "file_path": f"tenant-documents/{name}",
                                              "original_name": name})

    def _tenant_documents(self, tenant_id):
        return [d for d in self.data["tenant-documents"] if d["tenant_id"] == int(tenant_id)]

    def copy_tenant(self, tenant_id, body, query, files):
        """Wie die API: ein gleicher Mieter (Name und Anschrift) in der Gruppe wird
        verwendet, fehlende Dokumente nur mit "with_documents" ergänzt."""
        tenant = self._get("tenants", tenant_id)
        key = ("first_name", "last_name", "street", "postal_code", "city")
        target = next((t for t in self.data["tenants"] if t.get("user_group_id") == body["user_group_id"]
                       and all(t.get(f) == tenant.get(f) for f in key)), None)
        if target is None:
            target = self._add("tenants", {**{f: v for f, v in tenant.items() if f != "id"},
                                           "user_group_id": body["user_group_id"]})
        if body.get("with_documents"):
            names = {d["original_name"] for d in self._tenant_documents(target["id"])}
            for document in self._tenant_documents(tenant_id):
                if document["original_name"] not in names:
                    self._add("tenant-documents", {**document, "tenant_id": target["id"]})
        return {**target, "documents": self._tenant_documents(target["id"])}

    def move_tenant(self, tenant_id, body, query, files):
        tenant = self._get("tenants", tenant_id)
        if any(int(tenant_id) in lease.get("tenant_ids", []) for lease in self.data["leases"]):
            raise ApiError("POST", f"/tenants/{tenant_id}/move", 422,
                           {"message": "Mietvertrag", "errors": {"user_group_id": ["Mietvertrag zugeordnet"]}})
        tenant["user_group_id"] = body["user_group_id"]
        return {**tenant, "documents": self._tenant_documents(tenant_id)}

    def update_interval(self, interval_id, body, query, files):
        self._get("lease-intervals", interval_id).update(body)

    # --- Rechnungen -----------------------------------------------------------

    def list_invoices(self, body, query, files):
        wanted = {key: values[0] for key, values in query.items() if key in ("invoice_issuer_id", "costable", "invoice_date")}
        items = [i for i in self.data["invoices"] if all(str(i.get(key)) == value for key, value in wanted.items())]
        return self._page(items, query)

    def create_invoice(self, body, query, files):
        # Wie die echte API: Zuordnung als costable_type/costable_id; der Schalter
        # "verrechnet" ist ohne Angabe an einem Mietvertrag gesetzt.
        costable_type, _, costable_id = body["costable"].partition(":")
        if body.get("settled_via_billing") and costable_type != "lease":
            raise ApiError("POST", "/invoices", 422, {"message": "nur am Mietvertrag",
                                                      "errors": {"settled_via_billing": ["nur am Mietvertrag"]}})
        body = {**body, "tags": self._tag_objects(body.get("tags") or [])}
        return self._add("invoices", {**body, "amount": self._invoice_amount(body),
                                      "costable_type": costable_type, "costable_id": int(costable_id),
                                      "settled_via_billing": body.get("settled_via_billing", costable_type == "lease"),
                                      "receipts": [], "costs": [{"id": 0}]})

    # KI-generiert
    @staticmethod
    def _invoice_amount(body):
        """Wie die echte API: Betrag, sonst der des ersten Intervalls, sonst die Summe der Termine."""
        if body.get("amount") is not None:
            return body["amount"]
        if body.get("segments"):
            return body["segments"][0]["amount"]
        return sum(occurrence["amount"] for occurrence in body.get("occurrences") or [])

    # KI-generiert
    def _tag_objects(self, names, group_id=None):
        """Wie die echte API: Tags als Objekte, gleichnamige (Groß/klein egal) nur einmal."""
        tags = []
        for name in names:
            tag = next((t for t in self.data["tags"] if t["name"].lower() == name.lower()), None)
            tags.append(tag or self._add("tags", {"name": name, "group_id": group_id}))
        return [{"id": tag["id"], "name": tag["name"]} for tag in tags]

    # KI-generiert
    def create_claim(self, body, query, files):
        return self._add("settlement-claims", {**body, "tags": self._tag_objects(body.get("tags") or [])})

    # KI-generiert
    def tag_setter(self, kind):
        def set_tags(record_id, body, query, files):
            record = self._get(kind, record_id)
            record["tags"] = self._tag_objects(body["tags"])
            return record["tags"]
        return set_tags

    # KI-generiert
    def list_tags(self, body, query, files):
        name = query.get("name", [None])[0]
        group_id = query.get("group_id", [None])[0]
        return [t for t in self.data["tags"]
                if (name is None or t["name"].lower() == name.lower())
                and (group_id is None or str(t["group_id"]) == group_id)]

    # KI-generiert
    def delete_tag(self, tag_id, body, query, files):
        self.data["tags"] = [t for t in self.data["tags"] if t["id"] != int(tag_id)]
        for kind in ("invoices", "settlement-claims"):
            for record in self.data[kind]:
                record["tags"] = [t for t in record.get("tags") or [] if t["id"] != int(tag_id)]
        return None

    # KI-generiert
    # KI-generiert
    def list_series(self, body, query, files):
        wanted = {key: values[0] for key, values in query.items() if key in ("invoice_issuer_id",)}
        items = [i for i in self.data["invoice-series"] if all(str(i.get(key)) == value for key, value in wanted.items())]
        return self._page(items, query)

    # KI-generiert
    def create_series(self, body, query, files):
        # Wie die echte API: Zuordnung als costable_type/costable_id, nur drei Periodizitäten.
        if body.get("periodicity") not in ("monthly", "quarterly", "yearly"):
            raise ApiError("POST", "/invoice-series", 422, {"message": "Periodizität",
                                                            "errors": {"periodicity": ["ungültig"]}})
        costable_type, _, costable_id = body["costable"].partition(":")
        values = {key: value for key, value in body.items() if key != "costable"}
        return self._add("invoice-series", {**values, "costable_type": costable_type, "costable_id": int(costable_id)})

    # KI-generiert
    def show_invoice(self, invoice_id, body, query, files):
        """GET /invoices/{id}: mit den Kostenzeilen, die über /costs angelegt wurden."""
        return {**self._get("invoices", invoice_id),
                "costs": [c for c in self.data["costs"] if c["invoice_id"] == int(invoice_id)]}

    # KI-generiert
    def list_payments(self, invoice_id, body, query, files):
        return [p for p in self.data["payments"] if p["invoice_id"] == int(invoice_id)]

    # KI-generiert
    def create_payment(self, invoice_id, body, query, files):
        """Wie die echte API: ohne Konto das Defaultkonto der Rechnung (hier: Konto 0)."""
        return self._add("payments", {"account_id": self.default_account, **body, "invoice_id": int(invoice_id)})

    # KI-generiert
    def show_rental_unit(self, unit_id, body, query, files):
        return {**self._get("rental-units", unit_id),
                "settlement_claims": [c for c in self.data["settlement-claims"] if c.get("rental_unit_id") == int(unit_id)]}

    # KI-generiert
    def deleter(self, kind):
        def delete(item_id, body, query, files):
            self.data[kind] = [item for item in self.data[kind] if item["id"] != int(item_id)]
        return delete

    def update_invoice(self, invoice_id, body, query, files):
        invoice = self._get("invoices", invoice_id)
        invoice.update(body)
        return {**invoice, "cost_sync": self.cost_sync}

    # KI-generiert
    def add_receipt(self, invoice_id, body, query, files):
        invoice = self._get("invoices", invoice_id)
        receipt = {"id": self.next_id, "original_name": files["file"][0]}
        self.next_id += 1
        invoice["receipts"] = [*invoice.get("receipts", []), receipt]
        return receipt

    # KI-generiert
    def file_attacher(self, kind):
        def attach(record_id, body, query, files):
            record = self._get(kind, record_id)
            record["file_path"] = f"{kind}/{self.next_id}.bin"
            record["file_original_name"] = files["file"][0]
            self.next_id += 1
            return record
        return attach

    def extend_series(self, invoice_id, body, query, files):
        invoice = self._get("invoices", invoice_id)
        invoice["costs"] = invoice["costs"] + [{"id": len(invoice["costs"])}]
        invoice["series"] = body
        return invoice

    def book(self, invoice_id, body, query, files):
        self.data["bookings"].append({"invoice_id": int(invoice_id), **body})
        return {"costs": []}

    def book_rent(self, lease_id, body, query, files):
        entries = [{"booking_date": date} for date in body.get("booking_dates", [])] + body.get("payments", [])
        return [{"booking_date": e["booking_date"], "month": e.get("month"),
                 "rent_payment": None if e["booking_date"] in self.rent_unmatched else {"id": 1}}
                for e in entries]


class FakeClient:
    """Verhält sich wie hvapi.client.ApiClient, spricht aber mit FakeApi."""

    def __init__(self, api: FakeApi | None = None, token: str = ""):
        self.api = api or FakeApi()
        self.token = token

    def login(self, email, password):
        return FakeClient(self.api, self.api.handle("POST", "/login", {"email": email, "password": password})["token"])

    def logout(self):
        self.api.handle("POST", "/logout")

    def get(self, path, params=None):
        from hvapi.client import with_query
        return self.api.handle("GET", with_query(path, params))

    def post(self, path, body=None):
        return self.api.handle("POST", path, body)

    def put(self, path, body=None):
        return self.api.handle("PUT", path, body)

    def patch(self, path, body=None):
        return self.api.handle("PATCH", path, body)

    def delete(self, path):
        return self.api.handle("DELETE", path)

    def upload(self, path, fields, files):
        return self.api.handle("POST", path, fields, files)
