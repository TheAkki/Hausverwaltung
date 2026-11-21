# KI-generiert
"""Schalter "Wird über die Betriebskostenabrechnung verrechnet" (settled_via_billing)."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import PLANNED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

INVOICE_DATE = "2026-01-01"


class SettledViaBillingTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(group, name="Handwerk", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus")
        house = self.hv.management_unit(self.mg, "Weg 1", "01234", "Ort")
        unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        tenant = self.hv.tenant(group, first_name="Erika", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        self.lease = self.hv.lease(unit, "2025-01-01", tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)

    def invoice(self, costable, **fields):
        return self.hv.invoice(self.issuer, costable, INVOICE_DATE, amount=80.0, allocations=[("Zinsen", None)],
                               description="Reparatur", **fields)

    def puts(self):
        return [body for method, path, body in self.api.calls if method == "PUT" and path.startswith("/invoices/")]

    def test_without_the_switch_the_server_decides_by_assignment(self):
        self.assertTrue(self.invoice(self.lease).data["settled_via_billing"])
        self.assertNotIn("settled_via_billing", self.api.calls[-1][2])

    def test_the_switch_is_sent_when_creating(self):
        invoice = self.invoice(self.lease, settled_via_billing=False)

        self.assertFalse(invoice.data["settled_via_billing"])
        self.assertEqual([], self.puts())

    def test_a_changed_switch_updates_the_existing_invoice_once(self):
        self.invoice(self.lease)

        self.invoice(self.lease, settled_via_billing=False)
        self.invoice(self.lease, settled_via_billing=False)

        self.assertEqual(1, len(self.puts()))
        body = self.puts()[0]
        self.assertFalse(body["settled_via_billing"])
        self.assertEqual(INVOICE_DATE, body["invoice_date"])
        self.assertEqual(self.issuer.id, body["invoice_issuer_id"])
        self.assertFalse(self.api.data["invoices"][0]["settled_via_billing"])

    def test_without_the_switch_an_existing_invoice_is_left_alone(self):
        self.invoice(self.lease, settled_via_billing=False)

        self.invoice(self.lease)

        self.assertEqual([], self.puts())
        self.assertFalse(self.api.data["invoices"][0]["settled_via_billing"])

    def test_the_change_is_only_planned_in_a_dry_run(self):
        self.invoice(self.lease)
        self.session.dry_run = True

        self.invoice(self.lease, settled_via_billing=False)

        self.assertEqual([], self.puts())
        self.assertEqual(1, self.session.report.counts[PLANNED])

    def test_the_switch_on_another_assignment_is_reported_as_a_problem(self):
        invoice = self.invoice(self.mg, settled_via_billing=True)

        self.assertIsNone(invoice.id)
        self.assertEqual(["Rechnung"], [problem.kind for problem in self.session.report.problems])
        self.assertEqual([], self.api.data["invoices"])


if __name__ == "__main__":
    unittest.main()
