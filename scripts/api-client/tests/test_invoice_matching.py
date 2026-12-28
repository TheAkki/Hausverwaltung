# KI-generiert
"""Wiedererkennung geänderter Rechnungen: Rechnungsnummer, Betrag mit Rechnungs- oder
Buchungsdatum, mögliche Dubletten und Rechnungen, die nur noch auf dem Server stehen."""

import os
import unittest

from hvapi import Hausverwaltung, cli
from hvapi.report import CREATED, PLANNED

from .fake_api import FakeApi, FakeClient
from .helpers import EXAMPLE_DIR, run_admin, session

INVOICE_DATE = "2025-01-01"
BOOKING_DATE = "2025-01-02"
AMOUNT = 3096.09
DESCRIPTION = "Wohngebäudeversicherung"


class InvoiceMatchingTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.hv = self.fresh_run()
        group = self.hv.personal_group()
        self.issuer = self.hv.invoice_issuer(group, name="Versicherung", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus")

    def fresh_run(self, dry_run=False):
        """Ein neuer Lauf derselben Datendatei (eigene Sitzung, eigener Bericht)."""
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, dry_run, self.lines), EXAMPLE_DIR)
        return self.hv

    def again(self, dry_run=False):
        """Zweiter Lauf: Rechnungssteller und Verwaltungsgruppe werden wiedergefunden."""
        hv = self.fresh_run(dry_run)
        group = hv.personal_group()
        self.issuer = hv.invoice_issuer(group, name="Versicherung", postal_code="1", city="O")
        self.mg = hv.management_group(group, "Haus")
        return hv

    def invoice(self, invoice_date=INVOICE_DATE, amount=AMOUNT, description=DESCRIPTION, **fields):
        fields.setdefault("booking_date", BOOKING_DATE)
        return self.hv.invoice(self.issuer, self.mg, invoice_date, amount=amount, allocations=[("Zinsen", None)],
                               description=description, **fields)

    def puts(self):
        return [body for method, path, body in self.api.calls if method == "PUT" and path.startswith("/invoices/")]

    def posts(self):
        """Neu angelegte Rechnungen (nicht /invoices/{id}/series usw.)."""
        return sum(1 for method, path, _ in self.api.calls if method == "POST" and path == "/invoices")

    def corrections(self):
        return [line for line in self.lines if "Rechnung angepasst" in line]

    def report(self):
        return self.hv.session.report

    # --- Wiedererkennung ---------------------------------------------------

    def test_a_changed_invoice_date_is_recognised_by_the_booking_date(self):
        first = self.invoice()
        self.again()

        again = self.invoice(invoice_date="2024-11-30")

        self.assertEqual(first.id, again.id)
        self.assertEqual(1, self.posts())
        self.assertEqual("2024-11-30", self.puts()[-1]["invoice_date"])
        self.assertEqual(1, len(self.corrections()))
        self.assertIn("erkannt an Buchungsdatum: invoice_date", self.corrections()[0])

    def test_the_same_invoice_number_adjusts_the_amount(self):
        first = self.invoice(invoice_number="R-1")
        self.again()

        again = self.invoice(amount=3100.0, invoice_number="R-1", invoice_date="2025-01-03", booking_date="2025-01-04")

        self.assertEqual(first.id, again.id)
        body = self.puts()[-1]
        self.assertEqual((3100.0, "2025-01-03", "2025-01-04"), (body["amount"], body["invoice_date"], body["booking_date"]))
        self.assertTrue(any("erkannt an Rechnungsnummer" in line for line in self.lines))

    def test_a_new_invoice_number_is_taken_over_when_the_invoice_date_matches(self):
        first = self.invoice()
        self.again()

        again = self.invoice(invoice_number="R-9", description="Gebäudeversicherung")

        self.assertEqual(first.id, again.id)
        body = self.puts()[-1]
        self.assertEqual(("R-9", "Gebäudeversicherung"), (body["invoice_number"], body["description"]))
        self.assertTrue(any("erkannt an Rechnungsdatum" in line for line in self.lines))

    def test_a_different_invoice_number_still_matches_by_date_and_amount(self):
        first = self.invoice(invoice_number="R-1")
        self.again()

        again = self.invoice(invoice_number="R-2", description="korrigiert")

        self.assertEqual(first.id, again.id)
        self.assertEqual("R-2", self.puts()[-1]["invoice_number"])

    def test_another_amount_without_the_same_number_is_a_new_invoice(self):
        self.invoice()
        self.again()

        self.invoice(amount=100.0, invoice_date="2025-02-01")

        self.assertEqual(2, self.posts())
        self.assertEqual([], self.puts())

    def test_another_periodicity_is_never_taken_for_the_same_invoice(self):
        self.invoice()
        self.again()

        self.hv.invoice(self.issuer, self.mg, "2024-11-30", "monthly", amount=AMOUNT, allocations=[("Zinsen", None)],
                        description=DESCRIPTION, booking_date=BOOKING_DATE, recurrence_end="2025-03-31")

        self.assertEqual(2, self.posts())

    def test_an_exact_match_sends_nothing(self):
        self.invoice(invoice_number="R-1")
        self.again()

        self.invoice(invoice_number="R-1")

        self.assertEqual([], self.puts())
        self.assertEqual([], self.corrections())

    # --- mehrere Kandidaten -------------------------------------------------

    def test_two_invoices_on_the_same_day_with_the_same_amount_stay_two(self):
        first = self.invoice(description="Gebühr A")
        second = self.invoice(description="Gebühr B")

        self.assertNotEqual(first.id, second.id)
        self.assertEqual(2, self.posts())
        self.assertEqual([], self.report().notices)

    def test_the_candidate_with_the_same_description_wins(self):
        self.invoice(description="Gebühr A", invoice_date="2025-01-05")
        wanted = self.invoice(description="Gebühr B", invoice_date="2025-01-06")
        self.again()

        again = self.invoice(description="Gebühr B", invoice_date="2025-01-07")

        self.assertEqual(wanted.id, again.id)
        self.assertEqual("2025-01-07", self.puts()[-1]["invoice_date"])

    def test_an_ambiguous_match_creates_a_new_invoice_and_warns(self):
        self.invoice(description="Gebühr A")
        self.invoice(description="Gebühr B")
        self.again()

        created = self.invoice(description="Gebühr C")

        self.assertEqual(3, self.posts())
        self.assertFalse(created.existed)
        self.assertEqual(1, len(self.report().notices))
        self.assertIn("mögliche Dublette", self.report().notices[0].message)
        self.assertEqual(1, self.report().counts[CREATED])

    def test_a_redeclared_invoice_in_the_same_run_is_found_again(self):
        first = self.invoice()

        again = self.invoice()

        self.assertEqual(first.id, again.id)
        self.assertEqual(1, self.posts())

    # --- Kostenzeilen und Zahlungen --------------------------------------

    def test_a_manual_cost_sync_is_reported_as_problem_and_no_series_is_extended(self):
        self.invoice(invoice_number="R-1")
        self.again()
        self.api.cost_sync = "manual"

        self.invoice(amount=3100.0, invoice_number="R-1")

        self.assertEqual(1, len(self.report().problems))
        self.assertIn("Kostenzeilen und Zahlungen bitte von Hand prüfen", self.report().problems[0].message)
        self.assertFalse(any(path.endswith("/series") for _, path, _ in self.api.calls))

    def test_a_synced_change_is_no_problem(self):
        self.invoice(invoice_number="R-1")
        self.again()
        self.api.cost_sync = "synced"

        self.invoice(amount=3100.0, invoice_number="R-1")

        self.assertEqual([], self.report().problems)

    def test_a_changed_amount_of_a_recurring_invoice_is_reported(self):
        self.hv.invoice(self.issuer, self.mg, "2025-01-01", "monthly", amount=10.0, allocations=[("Zinsen", None)],
                        invoice_number="M-1", recurrence_end="2025-03-31")
        self.again()

        self.hv.invoice(self.issuer, self.mg, "2025-01-01", "monthly", amount=12.0, allocations=[("Zinsen", None)],
                        invoice_number="M-1", recurrence_end="2025-03-31")

        self.assertEqual(12.0, self.puts()[-1]["amount"])
        self.assertEqual(1, len(self.report().problems))

    def test_the_amount_cap_switch_is_kept_on_update(self):
        self.invoice(invoice_number="R-1", disable_amount_cap=True)
        self.again()

        self.invoice(invoice_number="R-1", invoice_date="2025-01-03")

        self.assertTrue(self.puts()[-1]["disable_amount_cap"])

    def test_the_dry_run_only_plans_the_correction(self):
        self.invoice()
        self.again(dry_run=True)

        self.invoice(invoice_date="2024-11-30")

        self.assertEqual([], self.puts())
        self.assertEqual(1, self.report().counts[PLANNED])

    # --- Abschlussbericht ---------------------------------------------------

    def test_invoices_left_on_the_server_are_listed_after_the_run(self):
        self.invoice(description="bleibt")
        self.invoice(amount=50.0, invoice_date="2025-06-01", description="veraltet", invoice_number="X-7")
        self.again()

        self.invoice(description="bleibt")
        self.hv.finish()

        self.assertEqual(1, len(self.report().notices))
        notice = self.report().notices[0]
        self.assertIn("veraltet", notice.label)
        self.assertIn("Nr. X-7", notice.label)
        self.assertIn("nicht in der Datendatei", notice.message)

    def test_finish_without_invoices_reports_nothing(self):
        self.hv.finish()

        self.assertEqual([], self.report().notices)

    def test_notices_appear_in_the_summary_and_keep_the_exit_code(self):
        output = []
        code = cli.main(cli.USER, [os.path.join(EXAMPLE_DIR, "meine_daten.py"), "--dry-run"], out=output.append,
                        environ={cli.ENV_TOKEN: "t"}, client_factory=lambda url: FakeClient(self.api))
        self.hv.session.report.notice("Rechnung", "X", "Hinweis zum Test")

        self.assertEqual(cli.EXIT_OK, code)
        self.assertIn("1 Hinweis(e):", self.hv.session.report.summary())


if __name__ == "__main__":
    unittest.main()
