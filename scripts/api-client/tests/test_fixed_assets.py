# KI-generiert
"""Anlagegüter (AfA): anlegen, wiedererkennen, angleichen, Trockenlauf."""

import unittest

from hvapi import Hausverwaltung
from hvapi.structure import FIXED_ASSET_BUILDING, FIXED_ASSET_MOVABLE

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

KIND = "fixed-assets"
ACQUIRED = "2026-03-01"


class FixedAssetTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.hv = self.user()
        group = self.hv.personal_group()
        self.mg = self.hv.management_group(group, "Haus")
        self.house = self.hv.management_unit(self.mg, "Weg 1", "01234", "Ort")

    def user(self, dry_run=False):
        return Hausverwaltung(session(self.api, dry_run=dry_run, lines=[]), EXAMPLE_DIR)

    def kitchen(self, hv=None, **fields):
        values = {"useful_life_years": 10, "management_unit": self.house, **fields}
        return (hv or self.hv).fixed_asset(self.mg, "Einbauküche", ACQUIRED, values.pop("acquisition_cost", 6000.0), **values)

    def posts(self):
        return [call for call in self.api.calls if call[0] == "POST" and call[1] == f"/{KIND}"]

    def puts(self):
        return [call for call in self.api.calls if call[0] == "PUT" and call[1].startswith(f"/{KIND}/")]

    # KI-generiert
    def test_an_asset_is_created_with_all_fields(self):
        asset = self.kitchen(notes="Notiz")

        stored = self.api._get(KIND, asset.id)
        self.assertEqual(self.mg.id, stored["management_group_id"])
        self.assertEqual(FIXED_ASSET_MOVABLE, stored["type"])
        self.assertEqual(10, stored["useful_life_years"])
        self.assertIsNone(stored["depreciation_rate"])
        self.assertEqual(self.house.id, stored["management_unit_id"])
        self.assertIsNone(stored["invoice_id"])
        self.assertEqual("Notiz", stored["notes"])

    # KI-generiert
    def test_a_second_identical_call_changes_nothing(self):
        self.kitchen()
        self.kitchen(hv=self.user())

        self.assertEqual(1, len(self.posts()))
        self.assertEqual([], self.puts())

    # KI-generiert
    def test_changed_values_are_sent_completely(self):
        asset = self.kitchen()
        self.kitchen(hv=self.user(), useful_life_years=None, depreciation_rate=20.0,
                     disposal_date="2028-05-01", disposal_type="scrapping")

        self.assertEqual(1, len(self.posts()))
        self.assertEqual(1, len(self.puts()))
        body = self.puts()[0][2]
        self.assertEqual(f"/{KIND}/{asset.id}", self.puts()[0][1])
        self.assertIsNone(body["useful_life_years"])
        self.assertEqual(20.0, body["depreciation_rate"])
        self.assertEqual("scrapping", body["disposal_type"])
        self.assertEqual(self.house.id, body["management_unit_id"])

    # KI-generiert
    def test_api_strings_for_numbers_and_dates_count_as_unchanged(self):
        asset = self.kitchen()
        stored = self.api._get(KIND, asset.id)
        stored.update({"acquisition_cost": "6000.00", "acquisition_date": f"{ACQUIRED}T00:00:00.000000Z"})

        self.kitchen(hv=self.user())

        self.assertEqual([], self.puts())

    # KI-generiert
    def test_the_same_description_with_another_invoice_is_another_asset(self):
        issuer = self.hv.invoice_issuer(self.hv.personal_group(), name="Möbelhaus", street="A", postal_code="1", city="B")
        invoice = self.hv.invoice(issuer, self.mg, "2026-02-20", amount=6000.0)

        self.kitchen()
        self.kitchen(invoice=invoice)

        self.assertEqual(2, len(self.posts()))
        self.assertEqual(invoice.id, self.posts()[1][2]["invoice_id"])

    # KI-generiert
    def test_a_building_is_sent_with_its_rate(self):
        self.hv.fixed_asset(self.mg, "Wohngebäude", "2020-01-01", 250000.0, depreciation_rate=2.0, type=FIXED_ASSET_BUILDING)

        body = self.posts()[0][2]
        self.assertEqual(FIXED_ASSET_BUILDING, body["type"])
        self.assertEqual(2.0, body["depreciation_rate"])
        self.assertIsNone(body["useful_life_years"])

    # KI-generiert
    def test_an_unknown_type_or_disposal_type_is_refused(self):
        with self.assertRaises(ValueError):
            self.kitchen(type="vehicle")
        with self.assertRaises(ValueError):
            self.kitchen(disposal_date="2030-01-01", disposal_type="gift")

        self.assertEqual([], self.posts())

    # KI-generiert
    def test_a_dry_run_creates_nothing(self):
        self.kitchen(hv=self.user(dry_run=True))

        self.assertEqual([], self.posts())


if __name__ == "__main__":
    unittest.main()
