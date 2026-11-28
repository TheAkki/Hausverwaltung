# KI-generiert
"""Serien (Konzept.md "#### Serie") und "gehört zu Serie" einer Rechnung."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import PLANNED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2021-02-01"


class SeriesTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.session = session(self.api, lines=[])
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        group = self.hv.personal_group()
        self.bank = self.hv.invoice_issuer(group, name="Bank", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus")

    def series(self, **fields):
        return self.hv.series(self.bank, self.mg, "yearly", START, [("Zinsen", 6.0)], description="Karte", **fields)

    def invoice(self, series=None, **fields):
        return self.hv.invoice(self.bank, self.mg, "2026-02-06", amount=6.0, allocations=[("Zinsen", None)],
                               description="Karte 2026", series=series, **fields)

    def puts(self):
        return [body for method, path, body in self.api.calls if method == "PUT" and path.startswith("/invoices/")]

    def test_a_series_is_created_with_its_allocation(self):
        series = self.series()

        body = self.api.calls[-1][2]
        self.assertTrue(series.ready)
        self.assertEqual("yearly", body["periodicity"])
        self.assertEqual(f"management_group:{self.mg.id}", body["costable"])
        self.assertEqual([6.0], [allocation["amount"] for allocation in body["allocations"]])
        self.assertNotIn("recurrence_end", body)

    def test_an_existing_series_is_found_again(self):
        first = self.series()

        second = self.series()

        self.assertEqual(first.id, second.id)
        self.assertEqual(1, self.api.count("POST", "/invoice-series"))

    def test_another_start_is_another_series(self):
        self.series()

        self.hv.series(self.bank, self.mg, "yearly", "2022-02-01", [("Zinsen", 6.0)], description="Karte")

        self.assertEqual(2, len(self.api.data["invoice-series"]))

    def test_an_unknown_periodicity_is_rejected_before_any_request(self):
        with self.assertRaises(ValueError):
            self.hv.series(self.bank, self.mg, "weekly", START, [("Zinsen", 6.0)])

        self.assertEqual(0, self.api.count("POST", "/invoice-series"))

    def test_the_invoice_is_created_with_its_series(self):
        series = self.series()

        invoice = self.invoice(series)

        self.assertEqual(series.id, invoice.data["invoice_series_id"])
        self.assertEqual([], self.puts())

    def test_an_existing_invoice_gets_the_series_once(self):
        self.invoice()
        series = self.series()

        self.invoice(series)
        self.invoice(series)

        self.assertEqual(1, len(self.puts()))
        self.assertEqual(series.id, self.puts()[0]["invoice_series_id"])
        self.assertEqual("2026-02-06", self.puts()[0]["invoice_date"])

    def test_without_series_nothing_is_sent(self):
        self.invoice()

        self.assertNotIn("invoice_series_id", self.api.calls[-1][2])

    def test_in_a_dry_run_series_and_invoice_are_only_planned(self):
        self.session.dry_run = True

        series = self.series()
        self.invoice(series)

        self.assertFalse(series.ready)
        self.assertEqual(0, self.api.count("POST", "/invoice-series"))
        self.assertEqual(0, self.api.count("POST", "/invoices"))
        self.assertGreaterEqual(self.session.report.counts[PLANNED], 2)


if __name__ == "__main__":
    unittest.main()
