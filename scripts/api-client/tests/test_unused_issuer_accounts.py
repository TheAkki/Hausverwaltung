# KI-generiert
"""Gruppen-Administration im Client: leere Kundenaccounts auflisten und löschen."""

import unittest

from hvapi import Hausverwaltung
from hvapi.masterdata import UNUSED_ACCOUNT_KIND, unused_account_label
from hvapi.report import DELETED, PLANNED, SKIPPED
from hvapi.session import FAILED, Record

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2026-01-01"


class UnusedIssuerAccountsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.hv = self.library()
        self.group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(self.group, name="Stadtwerke", postal_code="12345", city="Musterstadt")
        self.water = self.hv.issuer_account(self.issuer, "100", description="Wasser")
        self.power = self.hv.issuer_account(self.issuer, "200", description="Strom")
        self.mg = self.hv.management_group(self.group, "Musterhaus")
        self.hv.invoice(self.issuer, self.mg, START, amount=5.0, allocations=[("Zinsen", None)],
                        description="Abschlag", issuer_account=self.power)

    def library(self, dry_run=False):
        self.lines = []
        return Hausverwaltung(session(self.api, dry_run=dry_run, lines=self.lines), EXAMPLE_DIR)

    def deletes(self):
        return [path for method, path, _ in self.api.calls if method == "DELETE"]

    def remaining_ids(self):
        return [account["id"] for account in self._issuer_data()["accounts"]]

    def _issuer_data(self):
        return self.api._get("invoice-issuers", self.issuer.id)

    def test_the_list_holds_only_accounts_without_invoice(self):
        accounts = self.hv.unused_issuer_accounts(self.group)

        self.assertEqual([self.water.id], [account["id"] for account in accounts])

    def test_a_group_that_is_not_ready_gives_an_empty_list(self):
        self.assertEqual([], self.hv.unused_issuer_accounts(Record("Gruppe", "geplant")))
        self.assertEqual(0, self.hv.delete_unused_issuer_accounts(Record("Gruppe", "geplant")))

    def test_delete_all_removes_the_empty_accounts_and_reports_them(self):
        hv = self.library()

        self.assertEqual(1, hv.delete_unused_issuer_accounts(self.group))

        self.assertEqual([self.power.id], self.remaining_ids())
        self.assertIn(f"{DELETED}  {UNUSED_ACCOUNT_KIND}: Stadtwerke 100", self.lines[-1])
        self.assertEqual(1, hv.session.report.counts[DELETED])

    def test_only_the_given_accounts_are_deleted(self):
        other = self.hv.issuer_account(self.issuer, "300")
        chosen = [a for a in self.hv.unused_issuer_accounts(self.group) if a["customer_number"] == "300"]

        self.assertEqual(1, self.library().delete_unused_issuer_accounts(self.group, chosen))

        self.assertIn(self.water.id, self.remaining_ids())
        self.assertNotIn(other.id, self.remaining_ids())

    def test_dry_run_only_shows_what_would_be_deleted(self):
        hv = self.library(dry_run=True)

        self.assertEqual(0, hv.delete_unused_issuer_accounts(self.group))

        self.assertEqual([], self.deletes())
        self.assertIn(f"{PLANNED}  {UNUSED_ACCOUNT_KIND}: Stadtwerke 100", self.lines[-1])
        self.assertIn(self.water.id, self.remaining_ids())

    def test_an_account_used_meanwhile_is_reported_as_problem(self):
        accounts = self.hv.unused_issuer_accounts(self.group)
        self.hv.invoice(self.issuer, self.mg, "2026-02-01", amount=5.0, allocations=[("Zinsen", None)],
                        description="Wasser", issuer_account=self.water)
        hv = self.library()

        self.assertEqual(0, hv.delete_unused_issuer_accounts(self.group, accounts))

        self.assertEqual(1, len(hv.session.report.problems))
        self.assertIn("invoice_issuer_account", str(hv.session.report.problems[0]))
        self.assertIn(self.water.id, self.remaining_ids())

    def test_entries_without_id_are_problems_not_crashes(self):
        hv = self.library()

        self.assertEqual(0, hv.delete_unused_issuer_accounts(self.group, [{"customer_number": "100"}, "100", {"id": True}]))

        self.assertEqual(3, len(hv.session.report.problems))
        self.assertEqual([], self.deletes())

    def test_a_failed_group_skips_the_deletion(self):
        hv = self.library()

        self.assertEqual(0, hv.delete_unused_issuer_accounts(
            Record("Gruppe", "kaputt", state=FAILED), [{"id": self.water.id}]))

        self.assertEqual(1, hv.session.report.counts[SKIPPED])
        self.assertEqual([], self.deletes())


class UnusedAccountLabelTest(unittest.TestCase):
    def test_issuer_name_and_server_label(self):
        self.assertEqual("Stadtwerke Musterstadt 4711 (Strom)", unused_account_label({
            "label": "4711 (Strom)", "customer_number": "4711",
            "invoice_issuer": {"name": "Stadtwerke", "full_name": "Stadtwerke Musterstadt"}}))

    def test_fallbacks_for_missing_fields(self):
        self.assertEqual("Stadtwerke 4711", unused_account_label({
            "customer_number": "4711", "invoice_issuer": {"name": "Stadtwerke"}}))
        self.assertEqual("4711", unused_account_label({"customer_number": "4711"}))
        self.assertEqual("", unused_account_label({}))
        self.assertEqual("100", unused_account_label("100"))


if __name__ == "__main__":
    unittest.main()
