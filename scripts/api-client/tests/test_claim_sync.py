# KI-generiert
"""Vorhandene Forderung angleichen: Buchungsdatum, Betrag und Notiz aus der Datendatei
gelten auch dann, wenn die Forderung schon auf dem Server steht."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import EXISTING, UPDATED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"
CLAIM_DATE = "2026-03-01"
BOOKING_DATE = "2026-03-10"
AMOUNT = -50.0
KIND = "settlement-claims"


class ClaimSyncTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.hv = self.user()
        group = self.hv.personal_group()
        self.mg = self.hv.management_group(group, "Haus")
        house = self.hv.management_unit(self.mg, "Weg 1", "01234", "Ort")
        self.unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        tenant = self.hv.tenant(group, first_name="Erika", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        self.lease = self.hv.lease(self.unit, START, tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)
        self.interval = self.hv.billing_interval(self.mg, START, "2025-12-31")
        self.giro = self.hv.account(self.mg, "Giro", START, is_default=True)
        self.reserve = self.hv.account(self.mg, "Rücklage", START)

    def user(self, dry_run=False):
        self.current = session(self.api, dry_run=dry_run, lines=[])
        return Hausverwaltung(self.current, EXAMPLE_DIR)

    def claim(self, hv=None, amount=AMOUNT, owner=None, **fields):
        return (hv or self.hv).settlement_claim(owner or self.lease, self.interval, CLAIM_DATE, amount, **fields)

    def puts(self):
        return [call for call in self.api.calls if call[0] == "PUT" and f"/{KIND}/" in call[1]]

    def stored(self, claim):
        return self.api._get(KIND, claim.id)

    # KI-generiert
    def test_a_booking_date_added_later_reaches_the_existing_claim(self):
        claim = self.claim()

        self.claim(self.user(), booking_date=BOOKING_DATE)

        self.assertEqual(1, len(self.puts()))
        self.assertEqual(BOOKING_DATE, self.stored(claim)["booking_date"])
        self.assertEqual(1, self.current.report.counts[UPDATED])

    # KI-generiert
    def test_the_put_keeps_the_other_fields_of_the_claim(self):
        self.claim(notes="BKA 2025")

        self.claim(self.user(), booking_date=BOOKING_DATE)

        body = self.puts()[0][2]
        self.assertEqual((self.interval.id, CLAIM_DATE, AMOUNT, BOOKING_DATE, "BKA 2025"),
                         (body["billing_interval_id"], body["date"], body["amount"], body["booking_date"], body["notes"]))
        self.assertNotIn("account_id", body)

    # KI-generiert
    def test_a_changed_booking_date_is_updated(self):
        claim = self.claim(booking_date=BOOKING_DATE)

        self.claim(self.user(), booking_date="2026-04-01")

        self.assertEqual("2026-04-01", self.stored(claim)["booking_date"])

    # KI-generiert
    def test_an_explicit_none_removes_the_booking_date(self):
        claim = self.claim(booking_date=BOOKING_DATE)

        self.claim(self.user(), booking_date=None)

        self.assertIsNone(self.stored(claim)["booking_date"])

    # KI-generiert
    def test_without_a_booking_date_in_the_data_file_the_existing_one_stays(self):
        claim = self.claim(booking_date=BOOKING_DATE)

        self.claim(self.user())

        self.assertEqual([], self.puts())
        self.assertEqual(BOOKING_DATE, self.stored(claim)["booking_date"])

    # KI-generiert
    def test_a_changed_amount_is_updated(self):
        claim = self.claim()

        self.claim(self.user(), amount=-75.5)

        self.assertEqual(-75.5, self.stored(claim)["amount"])

    # KI-generiert
    def test_changed_notes_are_updated(self):
        claim = self.claim(notes="alt")

        self.claim(self.user(), notes="neu")

        self.assertEqual("neu", self.stored(claim)["notes"])

    # KI-generiert
    def test_values_as_the_server_returns_them_count_as_equal(self):
        claim = self.claim(booking_date=BOOKING_DATE, notes="BKA")
        self.stored(claim).update({"amount": "-50.00", "booking_date": f"{BOOKING_DATE}T00:00:00.000000Z",
                                   "date": f"{CLAIM_DATE}T00:00:00.000000Z", "notes": " BKA "})

        self.claim(self.user(), booking_date=BOOKING_DATE, notes="BKA")

        self.assertEqual([], self.puts())
        self.assertEqual(1, self.current.report.counts[EXISTING])

    # KI-generiert
    def test_a_long_unchanged_note_is_not_cut_to_a_date(self):
        note = "Betriebskostenabrechnung 2024 (Korrektur)"
        self.claim(booking_date=BOOKING_DATE, notes=note)

        self.claim(self.user(), booking_date=BOOKING_DATE, notes=note)

        self.assertEqual([], self.puts())

    # KI-generiert
    def test_a_note_differing_only_after_ten_characters_is_updated(self):
        claim = self.claim(notes="Abrechnung 2023")

        self.claim(self.user(), notes="Abrechnung 2024")

        self.assertEqual("Abrechnung 2024", self.stored(claim)["notes"])

    # KI-generiert
    def test_an_empty_note_equals_a_missing_one(self):
        self.claim()

        self.claim(self.user(), notes="")

        self.assertEqual([], self.puts())

    # KI-generiert
    def test_account_and_booking_date_change_in_one_call(self):
        claim = self.claim(account=self.giro)

        self.claim(self.user(), account=self.reserve, booking_date=BOOKING_DATE)

        self.assertEqual(1, len(self.puts()))
        body = self.puts()[0][2]
        self.assertEqual((self.reserve.id, BOOKING_DATE), (body["account_id"], body["booking_date"]))
        self.assertEqual(self.reserve.id, self.stored(claim)["account_id"])

    # KI-generiert
    def test_the_same_account_with_a_new_booking_date_sends_no_account(self):
        self.claim(account=self.giro)

        self.claim(self.user(), account=self.giro, booking_date=BOOKING_DATE)

        self.assertNotIn("account_id", self.puts()[0][2])

    # KI-generiert
    def test_a_dry_run_reports_the_change_but_sends_nothing(self):
        claim = self.claim()

        self.claim(self.user(dry_run=True), booking_date=BOOKING_DATE)

        self.assertEqual([], self.puts())
        self.assertNotIn("booking_date", self.stored(claim))

    # KI-generiert
    def test_a_vacancy_claim_at_the_rental_unit_is_updated_too(self):
        claim = self.claim(owner=self.unit)

        self.claim(self.user(), owner=self.unit, booking_date=BOOKING_DATE)

        self.assertEqual(1, len(self.puts()))
        self.assertEqual(BOOKING_DATE, self.stored(claim)["booking_date"])


if __name__ == "__main__":
    unittest.main()
