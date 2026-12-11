# KI-generiert
"""Mietzahlungen über rent_payments(): reine Daten oder (datum, monat)."""

import unittest

from hvapi import Hausverwaltung

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

BOOK = "/rent-payments/book"


class RentPaymentsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        group = self.hv.personal_group()
        tenant = self.hv.tenant(group, first_name="Max", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        house = self.hv.management_unit(self.hv.management_group(group, "Haus"), "Weg 1", "01234", "Ort")
        unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        self.lease = self.hv.lease(unit, "2023-01-01", tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)

    def bodies(self):
        return [call[2] for call in self.api.calls if call[1].endswith(BOOK)]

    # KI-generiert
    def test_plain_dates_are_sent_as_booking_dates(self):
        self.hv.rent_payments(self.lease, ["2023-10-02", "2023-10-02"])

        self.assertEqual([{"booking_dates": ["2023-10-02", "2023-10-02"]}], self.bodies())

    # KI-generiert
    def test_a_month_sends_every_entry_as_payment(self):
        self.hv.rent_payments(self.lease, ["2023-10-02", ("2023-10-02", "2023-07")])

        self.assertEqual([{"payments": [{"booking_date": "2023-10-02"},
                                        {"booking_date": "2023-10-02", "month": "2023-07"}]}], self.bodies())

    # KI-generiert
    def test_a_month_of_none_is_left_out(self):
        self.hv.rent_payments(self.lease, [("2023-10-02", None)])

        self.assertEqual([{"payments": [{"booking_date": "2023-10-02"}]}], self.bodies())

    # KI-generiert
    def test_an_entry_with_the_wrong_number_of_parts_is_a_problem(self):
        result = self.hv.rent_payments(self.lease, [("2023-10-02",)])

        self.assertEqual([], self.bodies())
        self.assertFalse(result)
        self.assertIn("(datum, monat)", self.session.report.problems[-1].message)

    # KI-generiert
    def test_unmatched_payments_with_a_month_are_mentioned(self):
        self.api.rent_unmatched.add("2023-10-02")

        self.hv.rent_payments(self.lease, [("2023-10-02", "2023-07")])

        self.assertTrue(any("keine offene Miete für 2023-10-02" in line for line in self.lines))


if __name__ == "__main__":
    unittest.main()
