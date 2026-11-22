# KI-generiert
"""Konto (Kontensystem) der gebuchten Kostenzeilen einer Rechnung und ihrer Abbuchungen."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import PLANNED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2026-01-01"


class InvoiceAccountTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(group, name="Drogerie", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus", kontosystem_enabled=True)
        self.giro = self.hv.account(self.mg, "Giro", START, is_default=True)
        self.cash = self.hv.account(self.mg, "Kasse", START)

    def posted(self, suffix):
        return [body for method, path, body in self.api.calls if method == "POST" and path.endswith(suffix)]

    def invoice(self, **fields):
        return self.hv.invoice(self.issuer, self.mg, START, amount=7.0, allocations=[("Zinsen", None)],
                               description="Müllsäcke", **fields)

    def test_the_account_is_sent_when_the_invoice_is_created(self):
        self.invoice(booking_date="2026-01-06", account=self.cash)

        self.assertEqual(self.cash.id, self.posted("/invoices")[-1]["account_id"])

    def test_without_account_none_is_sent_and_the_server_uses_the_default(self):
        self.invoice(booking_date="2026-01-06")

        self.assertNotIn("account_id", self.posted("/invoices")[-1])

    def test_bookings_use_the_account_of_the_invoice(self):
        invoice = self.invoice(periodicity="monthly", recurrence_start=START, account=self.cash)

        self.hv.bookings(invoice, [("2026-01-02", 7.0)])

        self.assertEqual(self.cash.id, self.posted("/bookings")[-1]["account_id"])

    def test_an_account_given_for_bookings_wins_over_the_invoice(self):
        invoice = self.invoice(periodicity="monthly", recurrence_start=START, account=self.cash)

        self.hv.bookings(invoice, [("2026-01-02", 7.0)], account=self.giro)

        self.assertEqual(self.giro.id, self.posted("/bookings")[-1]["account_id"])

    def test_bookings_without_any_account_leave_the_choice_to_the_server(self):
        invoice = self.invoice(periodicity="monthly", recurrence_start=START)

        self.hv.bookings(invoice, [("2026-01-02", 7.0)])

        self.assertNotIn("account_id", self.posted("/bookings")[-1])

    def test_a_planned_account_plans_the_invoice_in_a_dry_run(self):
        self.session.dry_run = True
        planned = self.hv.account(self.mg, "Neu", START)

        self.invoice(booking_date="2026-01-06", account=planned)

        self.assertEqual([], self.posted("/invoices"))
        self.assertTrue(any(PLANNED in line and "Rechnung" in line for line in self.lines))


if __name__ == "__main__":
    unittest.main()
