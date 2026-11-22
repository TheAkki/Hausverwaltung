# KI-generiert
"""Konten mit Initialbuchung (Startdatum, Startsaldo) und Saldenbuchungen."""

import unittest

from hvapi import Hausverwaltung

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2025-01-01"


class AccountTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, lines=self.lines), EXAMPLE_DIR)
        self.mg = self.hv.management_group(self.hv.personal_group(), "Haus", kontosystem_enabled=True)

    def puts(self, prefix):
        return [body for method, path, body in self.api.calls if method == "PUT" and path.startswith(prefix)]

    def test_a_new_account_is_created_with_its_initial_booking(self):
        giro = self.hv.account(self.mg, "Giro", START, 1200.5, is_default=True)

        stored = self.api._get("accounts", giro.id)
        self.assertEqual(START, stored["start_date"])
        self.assertEqual(1200.5, stored["initial_balance"])
        self.assertTrue(stored["is_default"])

    def test_the_initial_balance_defaults_to_zero(self):
        self.assertEqual(0.0, self.api._get("accounts", self.hv.account(self.mg, "Giro", START).id)["initial_balance"])

    def test_an_unchanged_account_is_not_updated_again(self):
        self.hv.account(self.mg, "Giro", START, 100.0)
        self.hv.account(self.mg, "Giro", START, 100.0)

        self.assertEqual(1, len(self.api.data["accounts"]))
        self.assertEqual([], self.puts("/accounts/"))

    def test_a_changed_initial_booking_updates_the_existing_account(self):
        giro = self.hv.account(self.mg, "Giro", START, 100.0, description="Laufend", is_default=True)

        self.hv.account(self.mg, "Giro", "2024-06-01", 250.0)

        self.assertEqual([{"name": "Giro", "description": "Laufend", "is_default": True,
                           "start_date": "2024-06-01", "initial_balance": 250.0}], self.puts(f"/accounts/{giro.id}"))
        self.assertEqual(1, len(self.api.data["accounts"]))

    def test_a_balance_booking_is_created_and_recognised_again(self):
        giro = self.hv.account(self.mg, "Giro", START)

        first = self.hv.balance(self.mg, giro, "2025-03-31", "end", 512.3, "Kontoauszug 3")
        again = self.hv.balance(self.mg, giro, "2025-03-31", "end", 512.3, "Kontoauszug 3")

        self.assertEqual(first.id, again.id)
        self.assertEqual(1, len(self.api.data["balances"]))
        self.assertEqual({"id": first.id, "account_id": giro.id, "booking_date": "2025-03-31", "position": "end",
                          "balance": 512.3, "comment": "Kontoauszug 3"}, self.api.data["balances"][0])
        self.assertEqual([], self.puts("/balance-bookings/"))

    def test_the_same_day_at_the_other_position_is_a_separate_balance_booking(self):
        giro = self.hv.account(self.mg, "Giro", START)

        self.hv.balance(self.mg, giro, "2025-03-31", "start", 400.0)
        self.hv.balance(self.mg, giro, "2025-03-31", "end", 512.3)

        self.assertEqual(["start", "end"], [b["position"] for b in self.api.data["balances"]])

    def test_a_changed_amount_or_note_updates_the_balance_booking(self):
        giro = self.hv.account(self.mg, "Giro", START)
        booking = self.hv.balance(self.mg, giro, "2025-03-31", "end", 512.3)

        self.hv.balance(self.mg, giro, "2025-03-31", "end", 600.0, "korrigiert")

        self.assertEqual([{"booking_date": "2025-03-31", "position": "end", "balance": 600.0, "comment": "korrigiert"}],
                         self.puts(f"/balance-bookings/{booking.id}"))
        self.assertEqual(600.0, self.api.data["balances"][0]["balance"])

    def test_an_unknown_position_is_rejected_before_calling_the_api(self):
        giro = self.hv.account(self.mg, "Giro", START)
        calls = len(self.api.calls)

        with self.assertRaises(ValueError):
            self.hv.balance(self.mg, giro, "2025-03-31", "Mittag", 1.0)

        self.assertEqual(calls, len(self.api.calls))

    def test_a_rejected_account_is_reported_and_blocks_its_balance_bookings(self):
        giro = self.hv.account(self.mg, "Giro", "")

        self.assertFalse(giro.ready)
        self.hv.balance(self.mg, giro, "2025-03-31", "end", 1.0)
        self.assertEqual([], self.api.data["balances"])
        self.assertTrue(any("Problem" in line and "start_date" in line for line in self.lines))


if __name__ == "__main__":
    unittest.main()
