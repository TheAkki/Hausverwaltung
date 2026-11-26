# KI-generiert
"""Die Beschreibung eines Kundenaccounts erscheint in der Ausgabe des Laufs."""

import unittest

from hvapi import Hausverwaltung
from hvapi.masterdata import issuer_account_label
from hvapi.session import Record

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session


class IssuerAccountLabelTest(unittest.TestCase):
    def setUp(self):
        self.issuer = Record("Rechnungssteller", "Stadtwerke Musterstadt")

    def test_with_description_it_is_appended_in_parentheses(self):
        self.assertEqual("Stadtwerke Musterstadt 4711 (Strom Hausflur)",
                         issuer_account_label(self.issuer, "4711", "Strom Hausflur"))

    def test_surrounding_whitespace_of_the_description_is_dropped(self):
        self.assertEqual("Stadtwerke Musterstadt 4711 (Wasser)",
                         issuer_account_label(self.issuer, "4711", "  Wasser \n"))

    def test_without_description_there_are_no_parentheses(self):
        for description in (None, "", "   ", 42):
            with self.subTest(description=description):
                self.assertEqual("Stadtwerke Musterstadt 4711",
                                 issuer_account_label(self.issuer, "4711", description))


class IssuerAccountOutputTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.hv = Hausverwaltung(session(self.api, lines=self.lines), EXAMPLE_DIR)
        self.issuer = self.hv.invoice_issuer(self.hv.personal_group(), name="Musterbau GmbH",
                                             postal_code="12345", city="Musterstadt")

    def last_line(self):
        return self.lines[-1]

    def test_created_account_shows_its_description(self):
        self.hv.issuer_account(self.issuer, "13050", description="Baustrom", direct_debit=False)

        self.assertIn("angelegt  Kundenaccount: Musterbau GmbH 13050 (Baustrom)", self.last_line())

    def test_existing_account_shows_its_description_too(self):
        self.hv.issuer_account(self.issuer, "13050", description="Baustrom")
        account = self.hv.issuer_account(self.issuer, "13050", description="Baustrom")

        self.assertTrue(account.existed)
        self.assertIn("Kundenaccount: Musterbau GmbH 13050 (Baustrom)", self.last_line())

    def test_account_without_description_keeps_the_old_output(self):
        self.hv.issuer_account(self.issuer, "13050", description="")

        self.assertTrue(self.last_line().endswith("Kundenaccount: Musterbau GmbH 13050"))


if __name__ == "__main__":
    unittest.main()
