# KI-generiert
"""Sondervorauszahlung eines Mietvertrags: anlegen, wiedererkennen, angleichen, Beleg."""

import unittest

from hvapi import Hausverwaltung

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"
PAYMENT_DATE = "2025-06-15"
BOOKING_DATE = "2025-06-16"
AMOUNT = 150.0
KIND = "special-advance-payments"


class SpecialAdvancePaymentTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.hv = self.user()
        group = self.hv.personal_group()
        self.mg = self.hv.management_group(group, "Haus")
        house = self.hv.management_unit(self.mg, "Weg 1", "01234", "Ort")
        unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        tenant = self.hv.tenant(group, first_name="Erika", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        self.lease = self.hv.lease(unit, START, tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)
        self.interval = self.hv.billing_interval(self.mg, START, "2025-12-31")
        self.giro = self.hv.account(self.mg, "Giro", START, is_default=True)
        self.reserve = self.hv.account(self.mg, "Rücklage", START)

    def user(self):
        self.current = session(self.api, lines=[])
        return Hausverwaltung(self.current, EXAMPLE_DIR)

    def payment(self, hv=None, **fields):
        values = {"booking_date": BOOKING_DATE, **fields}
        return (hv or self.hv).special_advance_payment(self.lease, self.interval, PAYMENT_DATE, values.pop("amount", AMOUNT),
                                                       **values)

    def posts(self):
        return [call for call in self.api.calls if call[0] == "POST" and call[1] == f"/{KIND}"]

    def puts(self):
        return [call for call in self.api.calls if call[0] == "PUT" and f"/{KIND}/" in call[1]]

    # KI-generiert
    def test_the_payment_is_created_at_the_lease(self):
        payment = self.payment(notes="Heizöl")

        stored = self.api._get(KIND, payment.id)
        self.assertEqual(self.lease.id, stored["lease_id"])
        self.assertEqual(self.interval.id, stored["billing_interval_id"])
        self.assertEqual(AMOUNT, stored["amount"])
        self.assertEqual(BOOKING_DATE, stored["booking_date"])
        self.assertEqual("Heizöl", stored["notes"])
        self.assertNotIn("account_id", stored)

    # KI-generiert
    def test_an_account_is_sent_when_given(self):
        payment = self.payment(account=self.reserve)

        self.assertEqual(self.reserve.id, self.api._get(KIND, payment.id)["account_id"])

    # KI-generiert
    def test_a_rerun_with_the_same_values_changes_nothing(self):
        self.payment(notes="Heizöl")
        hv = self.user()

        self.payment(hv, notes="Heizöl")

        self.assertEqual(1, len(self.posts()))
        self.assertEqual([], self.puts())

    # KI-generiert
    def test_a_rerun_with_another_amount_updates_the_existing_payment(self):
        first = self.payment()
        hv = self.user()

        second = self.payment(hv, amount=200.0)

        self.assertEqual(first.id, second.id)
        self.assertEqual(1, len(self.posts()))
        self.assertEqual(1, len(self.puts()))
        self.assertEqual(200.0, self.api._get(KIND, first.id)["amount"])

    # KI-generiert
    def test_a_rerun_with_another_account_moves_the_payment(self):
        first = self.payment(account=self.giro)
        hv = self.user()

        self.payment(hv, account=self.reserve)

        self.assertEqual(self.reserve.id, self.api._get(KIND, first.id)["account_id"])

    # KI-generiert
    def test_another_date_is_another_payment(self):
        self.payment()
        self.hv.special_advance_payment(self.lease, self.interval, "2025-09-01", AMOUNT)

        self.assertEqual(2, len(self.posts()))

    # KI-generiert
    def test_a_receipt_is_uploaded_to_the_payment(self):
        payment = self.payment(file="belege/stadtwerke-wasser-2026-01.pdf")

        self.assertEqual("stadtwerke-wasser-2026-01.pdf", self.api._get(KIND, payment.id)["file_original_name"])


if __name__ == "__main__":
    unittest.main()
