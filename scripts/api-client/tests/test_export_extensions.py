# KI-generiert
"""Erweiterungen für den Import eines Exports (php artisan export:python):
Wartungsverträge, Prognosemodus und Abrechnungsbeginn der Verwaltungsgruppe,
Tilgungskategorien und Forderungen an einer leerstehenden Mieteinheit."""

import unittest

from hvapi import Hausverwaltung

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"
END = "2025-12-31"
CONTRACT = ("Heizungswartung", "Wartung", "Firma", START)


class ExportExtensionsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.fresh()

    def fresh(self):
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, lines=self.lines), EXAMPLE_DIR)
        self.group = self.hv.personal_group()
        self.mg = self.hv.management_group(self.group, "Haus")

    def calls(self, method, prefix):
        return [body for m, path, body in self.api.calls if m == method and path.startswith(prefix)]

    # --- Wartungsvertrag -------------------------------------------------------

    def test_a_maintenance_contract_is_created_once(self):
        self.hv.maintenance_contract(self.mg, *CONTRACT, end_date=END)
        self.fresh()
        self.hv.maintenance_contract(self.mg, *CONTRACT, end_date=END)

        self.assertEqual([{"name": "Heizungswartung", "type": "Wartung", "provider": "Firma", "start_date": START,
                           "end_date": END, "management_group_id": self.mg.id}], self.calls("POST", "/maintenance-contracts"))
        self.assertEqual([], self.calls("PUT", "/maintenance-contracts"))

    def test_a_changed_end_updates_the_contract(self):
        contract = self.hv.maintenance_contract(self.mg, *CONTRACT)
        self.fresh()

        self.hv.maintenance_contract(self.mg, *CONTRACT, end_date=END)

        self.assertEqual(END, self.api._get("maintenance-contracts", contract.id)["end_date"])

    # --- Verwaltungsgruppe -----------------------------------------------------

    def test_forecast_mode_and_billing_start_are_sent_on_create(self):
        self.hv.management_group(self.group, "Neu", variable_cost_forecast_mode="regression", billing_start=START)

        body = self.calls("POST", "/management-groups")[-1]
        self.assertEqual(("regression", START), (body["variable_cost_forecast_mode"], body["billing_start"]))

    def test_without_settings_none_are_sent(self):
        self.assertNotIn("variable_cost_forecast_mode", self.calls("POST", "/management-groups")[0])

    def test_a_changed_forecast_mode_updates_an_existing_group(self):
        self.hv.management_group(self.group, "Haus", variable_cost_forecast_mode="none")

        body = self.calls("PUT", f"/management-groups/{self.mg.id}")[-1]
        sent = (body["variable_cost_forecast_mode"], body["description"], body["user_group_id"])
        self.assertEqual(("none", "Haus", self.group.id), sent)

    def test_an_unchanged_forecast_mode_sends_nothing(self):
        self.hv.management_group(self.group, "Haus", variable_cost_forecast_mode="none")
        self.fresh()
        before = len(self.calls("PUT", "/management-groups"))

        self.hv.management_group(self.group, "Haus", variable_cost_forecast_mode="none")

        self.assertEqual(before, len(self.calls("PUT", "/management-groups")))

    def test_an_unknown_forecast_mode_is_rejected_before_any_request(self):
        before = len(self.api.calls)

        with self.assertRaises(ValueError):
            self.hv.management_group(self.group, "Haus", variable_cost_forecast_mode="raten")

        self.assertEqual(before, len(self.api.calls))

    # --- Kategorien ------------------------------------------------------------

    def test_a_loan_repayment_category_is_marked(self):
        self.hv.category(self.group, "Rate", is_loan_repayment=True)

        self.assertIs(True, self.calls("POST", "/cost-categories")[0]["is_loan_repayment"])

    def test_an_ordinary_category_sends_no_loan_flag(self):
        self.hv.category(self.group, "Porto")

        self.assertNotIn("is_loan_repayment", self.calls("POST", "/cost-categories")[0])

    # --- Forderung an einer Mieteinheit ----------------------------------------

    def vacant_claim(self):
        unit = self.hv.management_unit(self.mg, "Weg 1", "1", "O")
        vacant = self.hv.rental_unit(unit, "Wohnung", "leer")
        interval = self.hv.billing_interval(self.mg, START, END)
        return vacant, interval, self.hv.settlement_claim(vacant, interval, "2026-03-01", 30.0, notes="Leerstand")

    def test_a_claim_on_a_vacant_rental_unit_sends_the_rental_unit(self):
        vacant, _, _ = self.vacant_claim()

        body = self.calls("POST", "/settlement-claims")[0]
        self.assertEqual(vacant.id, body["rental_unit_id"])
        self.assertNotIn("lease_id", body)

    def test_a_claim_on_a_vacant_rental_unit_is_found_again(self):
        vacant, interval, claim = self.vacant_claim()

        again = self.hv.settlement_claim(vacant, interval, "2026-03-01", 30.0)

        self.assertEqual(claim.id, again.id)
        self.assertEqual(1, len(self.calls("POST", "/settlement-claims")))

    def test_a_claim_on_another_record_is_rejected(self):
        interval = self.hv.billing_interval(self.mg, START, END)

        with self.assertRaises(ValueError):
            self.hv.settlement_claim(self.mg, interval, "2026-03-01", 1.0)


if __name__ == "__main__":
    unittest.main()
