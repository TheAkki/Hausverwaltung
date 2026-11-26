# KI-generiert
"""Eine schon vorhandene Verwaltungsgruppe bekommt das Kontensystem, wenn das Script es
verlangt – ausgeschaltet wird es nie."""

import unittest
from unittest import mock

from hvapi import Hausverwaltung
from hvapi.report import PLANNED, UPDATED
from hvapi.structure import KONTOSYSTEM_LABEL

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

START = "2020-01-01"
NAME = "Musterhaus GbR"


class KontosystemSwitchTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)

    def run_import(self, kontosystem_enabled, dry_run=False):
        """Ein Lauf mit eigener Sitzung, wie ein erneuter Aufruf des Scripts."""
        self.lines = []
        hv = Hausverwaltung(session(self.api, dry_run=dry_run, lines=self.lines), EXAMPLE_DIR)
        return hv, hv.management_group(hv.personal_group(), NAME, kontosystem_enabled=kontosystem_enabled)

    def stored(self, record):
        return self.api._get("management-groups", record.id)

    def puts(self):
        return [body for method, path, body in self.api.calls
                if method == "PUT" and path.startswith("/management-groups/")]

    def test_an_existing_group_without_kontosystem_gets_it_switched_on(self):
        _, before = self.run_import(False)
        hv, record = self.run_import(True)

        self.assertTrue(self.stored(record)["kontosystem_enabled"])
        self.assertTrue(record.data["kontosystem_enabled"])
        self.assertIn(f"{UPDATED}  {KONTOSYSTEM_LABEL}: {NAME}", self.lines[-1])
        self.assertEqual(before.id, record.id)

    def test_only_description_group_and_switch_are_sent(self):
        self.run_import(False)
        _, record = self.run_import(True)

        self.assertEqual([{"description": NAME, "user_group_id": self.stored(record)["user_group_id"],
                           "kontosystem_enabled": True}], self.puts())

    def test_accounts_can_be_created_afterwards(self):
        self.run_import(False)
        hv, record = self.run_import(True)

        account = hv.account(record, "Sparkasse", START)

        self.assertIsNotNone(account.id)

    def test_a_group_that_already_has_it_is_left_alone(self):
        self.run_import(True)
        self.run_import(True)

        self.assertEqual([], self.puts())
        self.assertNotIn(KONTOSYSTEM_LABEL, "\n".join(self.lines))

    def test_the_switch_is_never_turned_off(self):
        _, record = self.run_import(True)
        self.run_import(False)

        self.assertEqual([], self.puts())
        self.assertTrue(self.stored(record)["kontosystem_enabled"])

    def test_without_the_request_nothing_changes(self):
        _, record = self.run_import(False)
        self.run_import(False)

        self.assertEqual([], self.puts())
        self.assertFalse(self.stored(record)["kontosystem_enabled"])

    def test_a_new_group_needs_no_extra_update(self):
        _, record = self.run_import(True)

        self.assertTrue(self.stored(record)["kontosystem_enabled"])
        self.assertEqual([], self.puts())

    def test_dry_run_only_plans_the_switch(self):
        _, record = self.run_import(False)
        self.run_import(True, dry_run=True)

        self.assertEqual([], self.puts())
        self.assertFalse(self.stored(record)["kontosystem_enabled"])
        self.assertIn(f"{PLANNED}  {KONTOSYSTEM_LABEL}: {NAME}", self.lines[-1])

    def test_a_switch_made_meanwhile_on_the_server_is_recognised(self):
        self.run_import(False)
        show = self.api.show_management_group

        def switched_meanwhile(*args, **kwargs):
            return {**show(*args, **kwargs), "kontosystem_enabled": True}

        with mock.patch.object(self.api, "show_management_group", switched_meanwhile):
            hv, _ = self.run_import(True)

        self.assertEqual([], self.puts())
        self.assertEqual(0, hv.session.report.counts[UPDATED])
        self.assertNotIn(KONTOSYSTEM_LABEL, "\n".join(self.lines))

    def test_a_rejected_update_is_reported_as_problem(self):
        self.run_import(False)
        self.api.fail("PUT", r"/management-groups/\d+")

        hv, record = self.run_import(True)

        self.assertEqual(1, len(hv.session.report.problems))
        self.assertIn(KONTOSYSTEM_LABEL, str(hv.session.report.problems[0]))
        self.assertFalse(record.data["kontosystem_enabled"])


if __name__ == "__main__":
    unittest.main()
