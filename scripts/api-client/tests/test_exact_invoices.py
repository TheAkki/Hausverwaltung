# KI-generiert
"""Rechnungen mit genauen Kostenzeilen und Zahlungen (costs=/payments=), wie sie
``php artisan export:python`` schreibt: nichts wird nachgerechnet, ein erneuter Lauf
setzt die Rechnung wieder auf diesen Stand."""

import unittest

from hvapi import Hausverwaltung
from hvapi.invoices import cost_key, pair_rows, payment_key
from hvapi.report import PLANNED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

TERM = "2025-01-05"
NEXT_TERM = "2025-02-05"
PAID = "2025-01-06"
CATEGORY = "Wasserversorgung"
OTHER_CATEGORY = "Entwässerung"


class ExactInvoiceTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.fresh()

    def fresh(self, dry_run=False):
        """Ein Lauf der Datendatei: Gruppe, Steller, Verwaltungsgruppe, Intervall, Konto."""
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, dry_run, self.lines), EXAMPLE_DIR)
        group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(group, name="Stadtwerke", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus", kontosystem_enabled=True)
        self.interval = self.hv.billing_interval(self.mg, "2025-01-01", "2025-12-31")
        self.account = self.hv.account(self.mg, "Giro", "2025-01-01", is_default=True)
        self.unit = self.hv.management_unit(self.mg, "Weg 1", "1", "O")

    def invoice(self, costs=None, payments=None, **fields):
        costs = [(TERM, CATEGORY, 30.0, self.interval), (TERM, OTHER_CATEGORY, 15.0, self.interval)] if costs is None else costs
        payments = [(TERM, PAID, 45.0, self.account)] if payments is None else payments
        return self.hv.invoice(self.issuer, self.mg, TERM, "monthly", amount=45.0, recurrence_start=TERM,
                               costs=costs, payments=payments, **fields)

    def posts(self, prefix):
        return [body for method, path, body in self.api.calls if method == "POST" and path.startswith(prefix)]

    def deletes(self, prefix):
        return [(path, query) for method, path, query in self.api.queries if method == "DELETE" and path.startswith(prefix)]

    # --- Anlegen ----------------------------------------------------------------

    def test_the_invoice_is_created_without_automatic_costs_and_allocations(self):
        self.invoice(allocations=[(CATEGORY, None)])

        body = self.posts("/invoices")[0]
        self.assertIs(False, body["generate_costs"])
        self.assertNotIn("allocations", body)

    def test_every_cost_row_is_created_without_forecast_and_amount_check(self):
        record = self.invoice()

        rows = self.posts("/costs")
        self.assertEqual(2, len(rows))
        self.assertEqual({"invoice_id": record.id, "costable_type": "management_group", "costable_id": self.mg.id,
                          "billing_interval_id": self.interval.id, "cost_category_id": rows[0]["cost_category_id"],
                          "amount": 30.0, "period_date": TERM, "note": None,
                          "refresh_forecast": False, "check_amount": False}, rows[0])

    def test_a_note_and_another_costable_are_sent_with_the_cost_row(self):
        self.invoice(costs=[(TERM, CATEGORY, 45.0, self.interval, "Hinweis", self.unit)])

        row = self.posts("/costs")[0]
        self.assertEqual(("Hinweis", "management_unit", self.unit.id), (row["note"], row["costable_type"], row["costable_id"]))

    def test_payments_are_created_with_term_and_account(self):
        record = self.invoice()

        self.assertEqual([{"period_date": TERM, "payment_date": PAID, "amount": 45.0, "account_id": self.account.id,
                           "refresh_forecast": False, "check_amount": False}], self.posts(f"/invoices/{record.id}/payments"))

    def test_a_payment_without_account_leaves_the_account_out(self):
        record = self.invoice(payments=[(TERM, PAID, 45.0)])

        self.assertNotIn("account_id", self.posts(f"/invoices/{record.id}/payments")[0])

    def test_manual_occurrences_are_sent(self):
        self.hv.invoice(self.issuer, self.mg, TERM, "manual", occurrences=[(TERM, 10.0), (NEXT_TERM, 12.0)], costs=[])

        self.assertEqual([{"occurrence_date": TERM, "amount": 10.0}, {"occurrence_date": NEXT_TERM, "amount": 12.0}],
                         self.posts("/invoices")[0]["occurrences"])

    def test_segments_keep_the_series_route_and_are_replaced_by_the_exact_costs(self):
        self.hv.invoice(self.issuer, self.mg, TERM, "monthly",
                        segments=[{"start_date": TERM, "end_date": None, "amount": 45.0, "allocations": [(CATEGORY, 45.0)]}],
                        costs=[(TERM, CATEGORY, 45.0, self.interval)], payments=[])

        body = self.posts("/invoices")[0]
        self.assertNotIn("generate_costs", body)
        self.assertEqual(45.0, body["segments"][0]["amount"])
        self.assertEqual(1, len(self.posts("/costs")))

    # --- Erneuter Lauf ------------------------------------------------------------

    def test_a_second_run_changes_nothing(self):
        self.invoice()
        self.fresh()
        before = len(self.api.calls)

        self.invoice()

        changes = [call for call in self.api.calls[before:] if call[0] in ("POST", "PUT", "DELETE")]
        self.assertEqual([], changes)

    def test_a_second_run_does_not_extend_the_series(self):
        self.invoice(allocations=[(CATEGORY, None)])
        self.fresh()

        self.invoice(allocations=[(CATEGORY, None)])

        series = [path for method, path, _ in self.api.calls if method == "POST" and path.endswith("/series")]
        self.assertEqual([], series)

    def test_a_cost_row_missing_in_the_file_is_removed_without_forecast(self):
        record = self.invoice()
        self.fresh()

        self.invoice(costs=[(TERM, CATEGORY, 30.0, self.interval)])

        self.assertEqual(1, len([c for c in self.api.data["costs"] if c["invoice_id"] == record.id]))
        path, query = self.deletes("/costs/")[0]
        self.assertEqual({"refresh_forecast": ["0"]}, query)

    def test_a_changed_amount_replaces_the_cost_row(self):
        record = self.invoice()
        self.fresh()

        self.invoice(costs=[(TERM, CATEGORY, 31.0, self.interval), (TERM, OTHER_CATEGORY, 15.0, self.interval)])

        amounts = sorted(c["amount"] for c in self.api.data["costs"] if c["invoice_id"] == record.id)
        self.assertEqual([15.0, 31.0], amounts)

    def test_a_payment_missing_in_the_file_is_removed(self):
        record = self.invoice()
        self.fresh()

        self.invoice(payments=[])

        self.assertEqual([], [p for p in self.api.data["payments"] if p["invoice_id"] == record.id])
        self.assertEqual({"refresh_forecast": ["0"]}, self.deletes("/invoice-payments/")[0][1])

    def test_a_payment_without_account_matches_one_on_any_account(self):
        self.api.default_account = 99
        record = self.invoice(payments=[(TERM, PAID, 45.0)])
        self.fresh()
        before = len(self.posts(f"/invoices/{record.id}/payments"))

        self.invoice(payments=[(TERM, PAID, 45.0)])

        self.assertEqual(before, len(self.posts(f"/invoices/{record.id}/payments")))

    def test_two_identical_invoices_stay_two_invoices(self):
        first = self.invoice()
        second = self.invoice()

        self.assertNotEqual(first.id, second.id)
        self.assertEqual(2, len(self.api.data["invoices"]))

    def test_without_exact_costs_an_identical_invoice_is_found_again(self):
        first = self.hv.invoice(self.issuer, self.mg, TERM, amount=5.0, allocations=[(CATEGORY, None)])
        second = self.hv.invoice(self.issuer, self.mg, TERM, amount=5.0, allocations=[(CATEGORY, None)])

        self.assertEqual(first.id, second.id)

    # --- Fehler und Trockenlauf -----------------------------------------------------

    def test_a_malformed_cost_row_is_reported_as_problem(self):
        record = self.invoice(costs=[(TERM, CATEGORY)])

        self.assertTrue(record.ready)
        problems = [str(problem) for problem in self.hv.session.report.problems]
        self.assertTrue(any("Kostenzeile" in line and "erwartet 4 bis 6 Werte" in line for line in problems))

    def test_a_malformed_payment_is_reported_as_problem(self):
        self.invoice(payments=[(TERM,)])

        self.assertTrue(any("Zahlung" in str(problem) for problem in self.hv.session.report.problems))

    def test_the_dry_run_plans_costs_and_payments_without_changes(self):
        self.fresh(dry_run=True)

        self.invoice()

        self.assertEqual([], self.posts("/costs"))
        self.assertTrue(any(PLANNED in line and "Kostenzeilen" in line for line in self.lines))


class PairRowsTest(unittest.TestCase):
    def test_each_existing_row_is_used_once(self):
        wanted = [{"amount": 1.0}, {"amount": 1.0}]
        current = [{"id": 1, "amount": "1.00"}]

        missing, stale = pair_rows(wanted, current, lambda row, other=None: row["amount"] and float(row["amount"]))

        self.assertEqual(([{"amount": 1.0}], []), (missing, stale))

    def test_cost_key_compares_dates_amounts_and_empty_notes_like_the_api(self):
        stored = {"period_date": "2025-01-05T00:00:00.000000Z", "cost_category_id": 1, "billing_interval_id": 2,
                  "amount": "30.00", "note": "", "costable_type": "lease", "costable_id": 3}
        wanted = {"period_date": TERM, "cost_category_id": 1, "billing_interval_id": 2, "amount": 30.0, "note": None,
                  "costable_type": "lease", "costable_id": 3}

        self.assertEqual(cost_key(wanted), cost_key(stored))

    def test_payment_key_ignores_the_account_only_when_none_is_wanted(self):
        stored = {"period_date": TERM, "payment_date": PAID, "amount": "45.00", "account_id": 7}

        self.assertEqual(payment_key({"period_date": TERM, "payment_date": PAID, "amount": 45.0}),
                         payment_key(stored, {"period_date": TERM}))
        self.assertNotEqual(payment_key({"period_date": TERM, "payment_date": PAID, "amount": 45.0, "account_id": 8}),
                            payment_key(stored, {"account_id": 8}))


if __name__ == "__main__":
    unittest.main()
