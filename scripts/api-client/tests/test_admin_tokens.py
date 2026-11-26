# KI-generiert
"""Der Administrator erzeugt API-Tokens für Benutzer – standardmäßig nur für neue."""

import unittest

from hvapi.admin import DEFAULT_TOKEN_ABILITIES, DEFAULT_TOKEN_NAME, TOKEN_KIND, Admin
from hvapi.report import CREATED, EXISTING, PLANNED, SKIPPED
from hvapi.session import FAILED, Record

from .fake_api import FakeApi
from .helpers import START_PASSWORD, session

EMAIL = "erika.muster@example.com"


class AdminTokenTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()

    def admin(self, dry_run=False):
        self.lines = []
        self.current = session(self.api, dry_run=dry_run, lines=self.lines)
        return Admin(self.current, START_PASSWORD, out=self.lines.append)

    def token_calls(self):
        return [(path, body) for method, path, body in self.api.calls if method == "POST" and path.endswith("/tokens")]

    def test_a_new_user_gets_a_token_that_is_shown_once(self):
        admin = self.admin()
        user = admin.user("Erika Muster", EMAIL)

        token = admin.token(user)

        self.assertTrue(token.endswith("fake-token-" + token.split("|")[0]))
        self.assertEqual([(f"/users/{user.id}/tokens", {"name": DEFAULT_TOKEN_NAME})], self.token_calls())
        self.assertIn(f"API-Token für {EMAIL} ({DEFAULT_TOKEN_NAME}): {token}", self.lines)
        self.assertEqual(2, self.current.report.counts[CREATED])  # Benutzer und Token

    def test_a_second_run_does_not_create_another_token(self):
        first = self.admin()
        first.token(first.user("Erika Muster", EMAIL))
        again = self.admin()

        self.assertIsNone(again.token(again.user("Erika Muster", EMAIL)))

        self.assertEqual(1, len(self.token_calls()))
        self.assertEqual(2, self.current.report.counts[EXISTING])
        self.assertFalse(any("fake-token" in line for line in self.lines))

    def test_force_creates_a_token_for_an_existing_user_with_its_name(self):
        self.admin().user("Erika Muster", EMAIL)
        admin = self.admin()

        token = admin.token(admin.user("Erika Muster", EMAIL), "  Laptop ", force=True)

        self.assertIsNotNone(token)
        self.assertEqual({"name": "Laptop"}, self.token_calls()[-1][1])

    def test_dry_run_only_plans_the_token(self):
        admin = self.admin(dry_run=True)

        self.assertIsNone(admin.token(admin.user("Erika Muster", EMAIL)))

        self.assertEqual([], self.token_calls())
        self.assertIn(f"{PLANNED}  {TOKEN_KIND}: {EMAIL}: {DEFAULT_TOKEN_NAME}", self.lines[-1])

    def test_a_failed_user_skips_the_token(self):
        admin = self.admin()

        self.assertIsNone(admin.token(Record("Benutzer", EMAIL, state=FAILED)))

        self.assertEqual(1, self.current.report.counts[SKIPPED])

    def test_a_rejected_request_is_a_problem(self):
        admin = self.admin()
        user = admin.user("Erika Muster", EMAIL)
        self.api.fail("POST", r"/users/\d+/tokens", status=403)

        self.assertIsNone(admin.token(user))

        self.assertEqual(1, len(self.current.report.problems))

    def stored_abilities(self):
        return [token["abilities"] for token in self.api.data["tokens"]]

    def test_the_token_gets_read_and_write_by_default(self):
        admin = self.admin()
        admin.token(admin.user("Erika Muster", EMAIL))

        self.assertEqual([list(DEFAULT_TOKEN_ABILITIES)], self.stored_abilities())
        self.assertIn("(read, write)", self.lines[-1])

    def test_chosen_abilities_are_set_once_each(self):
        admin = self.admin()
        admin.token(admin.user("Erika Muster", EMAIL), abilities=["export", "read", "export"])

        self.assertEqual([["export", "read"]], self.stored_abilities())

    def test_without_abilities_no_permissions_are_set(self):
        admin = self.admin()
        admin.token(admin.user("Erika Muster", EMAIL), abilities=())

        self.assertEqual([[]], self.stored_abilities())
        self.assertFalse(any(method == "PUT" for method, _, _ in self.api.calls))
        self.assertIn("ohne Berechtigung", self.lines[-1])

    def test_unknown_abilities_are_rejected_before_any_request(self):
        admin = self.admin()
        user = admin.user("Erika Muster", EMAIL)

        with self.assertRaises(ValueError):
            admin.token(user, abilities=["read", "admin"])
        self.assertEqual([], self.token_calls())

    def test_a_failed_permission_update_shows_no_token(self):
        admin = self.admin()
        user = admin.user("Erika Muster", EMAIL)
        self.api.fail("PUT", r"/users/\d+/tokens/\d+", status=422)

        self.assertIsNone(admin.token(user))

        self.assertEqual(1, len(self.current.report.problems))
        self.assertFalse(any("fake-token" in line for line in self.lines))

    def test_an_empty_name_is_rejected(self):
        admin = self.admin()
        user = admin.user("Erika Muster", EMAIL)

        for name in ("", "   ", None):
            with self.subTest(name=name), self.assertRaises(ValueError):
                admin.token(user, name)


if __name__ == "__main__":
    unittest.main()
