# KI-generiert
"""Vorhandenen Mieter angleichen: IBAN, E-Mail und weitere Angaben der Datendatei gelten
auch dann, wenn der Mieter (gleicher Name, gleiche Anschrift) schon auf dem Server steht."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import UPDATED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

KIND = "tenants"
ADDRESS = {"first_name": "Erika", "last_name": "Muster", "street": "Weg 1", "postal_code": "01234", "city": "Ort"}
IBAN = "DE02 1203 0000 0000 2020 51"
EMAIL = "erika@example.com"


class TenantSyncTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.hv = self.user()
        self.group = self.hv.personal_group()

    def user(self, dry_run=False):
        self.current = session(self.api, dry_run=dry_run, lines=[])
        return Hausverwaltung(self.current, EXAMPLE_DIR)

    def tenant(self, hv=None, group=None, **fields):
        hv = hv or self.hv
        return hv.tenant(group or hv.personal_group(), **{**ADDRESS, **fields})

    def puts(self):
        return [call for call in self.api.calls if call[0] == "PUT" and f"/{KIND}/" in call[1]]

    def stored(self, tenant):
        return self.api._get(KIND, tenant.id)

    # KI-generiert
    def test_an_iban_added_later_reaches_the_existing_tenant(self):
        tenant = self.tenant()

        again = self.tenant(self.user(), iban=IBAN)

        self.assertEqual(tenant.id, again.id)
        self.assertEqual(IBAN, self.stored(tenant)["iban"])
        self.assertEqual(1, self.current.report.counts[UPDATED])

    # KI-generiert
    def test_the_put_carries_group_name_and_address(self):
        tenant = self.tenant()

        self.tenant(self.user(), iban=IBAN, email=EMAIL)

        self.assertEqual(1, len(self.puts()))
        call = self.puts()[0]
        self.assertEqual(f"/tenants/{tenant.id}", call[1])
        self.assertEqual({**ADDRESS, "user_group_id": self.group.id, "iban": IBAN, "email": EMAIL}, call[2])

    # KI-generiert
    def test_only_changed_fields_are_sent(self):
        self.tenant(email=EMAIL)

        self.tenant(self.user(), email=EMAIL, iban=IBAN)

        body = self.puts()[0][2]
        self.assertIn("iban", body)
        self.assertNotIn("email", body)

    # KI-generiert
    def test_a_changed_email_is_updated(self):
        tenant = self.tenant(email=EMAIL)

        self.tenant(self.user(), email="neu@example.com")

        self.assertEqual("neu@example.com", self.stored(tenant)["email"])

    # KI-generiert
    def test_fields_missing_in_the_data_file_stay_unchanged(self):
        tenant = self.tenant(iban=IBAN, mobile_phone="+49 000 000")

        self.tenant(self.user())

        self.assertEqual([], self.puts())
        self.assertEqual((IBAN, "+49 000 000"), (self.stored(tenant)["iban"], self.stored(tenant)["mobile_phone"]))

    # KI-generiert
    def test_an_explicit_none_removes_a_value(self):
        tenant = self.tenant(iban=IBAN)

        self.tenant(self.user(), iban=None)

        self.assertIsNone(self.stored(tenant)["iban"])

    # KI-generiert
    def test_unchanged_values_send_nothing(self):
        self.tenant(iban=IBAN, email=EMAIL)

        self.tenant(self.user(), iban=IBAN, email=EMAIL)

        self.assertEqual([], self.puts())
        self.assertEqual(0, self.current.report.counts[UPDATED])

    # KI-generiert
    def test_values_as_the_server_returns_them_count_as_equal(self):
        tenant = self.tenant(email=EMAIL)
        self.stored(tenant).update({"email": f" {EMAIL} ", "notes": ""})

        self.tenant(self.user(), email=EMAIL, notes=None)

        self.assertEqual([], self.puts())

    # KI-generiert
    def test_a_second_call_in_the_same_run_sees_the_update(self):
        hv = self.user()
        self.tenant()

        self.tenant(hv, iban=IBAN)
        self.tenant(hv, iban=IBAN)

        self.assertEqual(1, len(self.puts()))

    # KI-generiert
    def test_a_dry_run_reports_but_sends_nothing(self):
        tenant = self.tenant()

        self.tenant(self.user(dry_run=True), iban=IBAN)

        self.assertEqual([], self.puts())
        self.assertNotIn("iban", self.stored(tenant))

    # KI-generiert
    def test_a_new_tenant_is_created_with_its_iban_without_a_put(self):
        tenant = self.tenant(iban=IBAN)

        self.assertEqual(IBAN, self.stored(tenant)["iban"])
        self.assertEqual([], self.puts())

    # KI-generiert
    def test_a_different_address_is_another_tenant_not_an_update(self):
        first = self.tenant()

        other = self.tenant(self.user(), street="Weg 2", iban=IBAN)

        self.assertNotEqual(first.id, other.id)
        self.assertEqual([], self.puts())


if __name__ == "__main__":
    unittest.main()
