# KI-generiert
"""Kontoarten, Darlehenskonto einer Rechnung und externe Sondertilgungen eines Kredits."""

import os
import unittest

from hvapi import ACCOUNT_CONTRIBUTION, ACCOUNT_LOAN, Hausverwaltung

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"
RECEIPT = "belege/{}"


class LoanAccountTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, lines=self.lines), EXAMPLE_DIR)
        group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(group, name="Bank", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus", kontosystem_enabled=True)
        self.giro = self.hv.account(self.mg, "Giro", START, is_default=True)

    def calls(self, method, prefix):
        return [body for m, path, body in self.api.calls if m == method and path.startswith(prefix)]

    def loan(self):
        return self.hv.account(self.mg, "Darlehen", START, -100000.0, account_type=ACCOUNT_LOAN)

    # --- Kontoart ---------------------------------------------------------------

    def test_the_account_type_is_sent_when_the_account_is_created(self):
        loan = self.loan()

        self.assertEqual(ACCOUNT_LOAN, self.api._get("accounts", loan.id)["type"])

    def test_without_account_type_none_is_sent(self):
        self.assertNotIn("type", self.calls("POST", "/accounts")[0])

    def test_an_unknown_account_type_is_rejected_before_any_request(self):
        before = len(self.api.calls)

        with self.assertRaises(ValueError):
            self.hv.account(self.mg, "Sparbuch", START, account_type="savings")

        self.assertEqual(before, len(self.api.calls))

    def test_a_changed_account_type_updates_the_existing_account_with_all_required_fields(self):
        partner = self.hv.account(self.mg, "Partner", START, 50.0, description="Einlage A")

        self.hv.account(self.mg, "Partner", START, 50.0, account_type=ACCOUNT_CONTRIBUTION)

        self.assertEqual([{"name": "Partner", "description": "Einlage A", "is_default": False, "start_date": START,
                           "initial_balance": 50.0, "type": ACCOUNT_CONTRIBUTION}], self.calls("PUT", f"/accounts/{partner.id}"))

    def test_an_unchanged_account_type_is_not_updated_again(self):
        self.loan()
        self.loan()

        self.assertEqual([], self.calls("PUT", "/accounts/"))

    # --- Darlehenskonto einer Rechnung ------------------------------------------

    def invoice(self, **fields):
        return self.hv.invoice(self.issuer, self.mg, START, amount=500.0,
                               allocations=[("Zinsen", 200.0), ("Tilgung", 300.0)], description="Rate", **fields)

    def test_the_loan_account_is_sent_when_the_invoice_is_created(self):
        loan = self.loan()

        self.invoice(loan_account=loan)

        self.assertEqual(loan.id, self.calls("POST", "/invoices")[-1]["loan_account_id"])

    def test_without_loan_account_none_is_sent(self):
        self.invoice()

        self.assertNotIn("loan_account_id", self.calls("POST", "/invoices")[-1])

    def test_a_loan_account_given_later_updates_the_existing_invoice(self):
        invoice = self.invoice()
        loan = self.loan()

        self.invoice(loan_account=loan)

        updates = self.calls("PUT", f"/invoices/{invoice.id}")
        self.assertEqual(loan.id, updates[-1]["loan_account_id"])
        self.assertEqual(500.0, updates[-1]["amount"])

    def test_an_unchanged_loan_account_is_not_sent_again(self):
        loan = self.loan()
        self.invoice(loan_account=loan)

        self.invoice(loan_account=loan)

        self.assertEqual([], self.calls("PUT", "/invoices/"))

    # --- Externe Sondertilgungen ----------------------------------------------------

    def test_an_external_repayment_is_created_and_recognised_again(self):
        loan = self.loan()

        first = self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0, "Tilgungszuschuss")
        again = self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0, "Tilgungszuschuss")

        self.assertEqual(first.id, again.id)
        self.assertEqual([{"id": first.id, "account_id": loan.id, "repayment_date": "2025-06-30", "amount": 2500.0,
                           "comment": "Tilgungszuschuss"}], self.api.data["external-repayments"])
        self.assertEqual([], self.calls("PUT", "/external-repayments/"))

    def test_a_changed_comment_updates_the_external_repayment(self):
        loan = self.loan()
        repayment = self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0)

        self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0, "korrigiert")

        self.assertEqual([{"repayment_date": "2025-06-30", "amount": 2500.0, "comment": "korrigiert"}],
                         self.calls("PUT", f"/external-repayments/{repayment.id}"))

    def test_another_amount_is_a_separate_external_repayment(self):
        loan = self.loan()

        self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0)
        self.hv.external_repayment(self.mg, loan, "2025-06-30", 100.0)

        self.assertEqual(2, len(self.api.data["external-repayments"]))

    def test_an_external_repayment_gets_its_receipt(self):
        loan = self.loan()
        name = sorted(os.listdir(os.path.join(EXAMPLE_DIR, "belege")))[0]

        repayment = self.hv.external_repayment(self.mg, loan, "2025-06-30", 2500.0, file=RECEIPT.format(name))

        self.assertEqual(name, self.api._get("external-repayments", repayment.id)["file_original_name"])

    def test_a_rejected_external_repayment_is_reported(self):
        self.hv.external_repayment(self.mg, self.giro, "2025-06-30", 2500.0)

        self.assertEqual([], self.api.data["external-repayments"])
        self.assertTrue(any("Sondertilgung" in line for line in self.lines))


if __name__ == "__main__":
    unittest.main()
