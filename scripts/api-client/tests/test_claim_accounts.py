# KI-generiert
"""Konto einer Forderung: beim Anlegen mitgeben, bei einer vorhandenen umbuchen."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import UPDATED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"
CLAIM_DATE = "2026-03-01"


class ClaimAccountsTest(unittest.TestCase):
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

    def claim(self, hv=None, **fields):
        return (hv or self.hv).settlement_claim(self.lease, self.interval, CLAIM_DATE, -50.0,
                                                booking_date="2026-03-10", **fields)

    def puts(self):
        return [call for call in self.api.calls if call[0] == "PUT" and "/settlement-claims/" in call[1]]

    # KI-generiert
    def test_an_account_is_sent_when_the_claim_is_created(self):
        claim = self.claim(account=self.reserve)

        self.assertEqual(self.reserve.id, self.api._get("settlement-claims", claim.id)["account_id"])

    # KI-generiert
    def test_without_an_account_none_is_sent(self):
        claim = self.claim()

        self.assertNotIn("account_id", self.api._get("settlement-claims", claim.id))

    # KI-generiert
    def test_a_rerun_with_another_account_moves_the_existing_claim(self):
        self.claim(account=self.giro)
        hv = self.user()

        claim = self.claim(hv, account=self.reserve)

        self.assertEqual(1, len(self.puts()))
        body = self.puts()[0][2]
        self.assertEqual((self.reserve.id, CLAIM_DATE, "2026-03-10", -50.0),
                         (body["account_id"], body["date"], body["booking_date"], body["amount"]))
        self.assertEqual(self.reserve.id, claim.data["account_id"])
        self.assertEqual(1, self.current.report.counts[UPDATED])

    # KI-generiert
    def test_a_rerun_with_the_same_or_no_account_changes_nothing(self):
        self.claim(account=self.giro)

        self.claim(self.user(), account=self.giro)
        self.claim(self.user())

        self.assertEqual([], self.puts())


if __name__ == "__main__":
    unittest.main()
