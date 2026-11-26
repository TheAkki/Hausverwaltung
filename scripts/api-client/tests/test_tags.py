# KI-generiert
"""Tags an Rechnungen und Forderungen: beim Anlegen mitgeben, bei vorhandenen setzen,
auflisten und löschen."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import DELETED, EXISTING, PLANNED, SKIPPED, UPDATED
from hvapi.session import Record
from hvapi.tags import TAG_KIND, TAG_NAME_MAX_LENGTH, tag_names

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

INVOICE_DATE = "2026-01-01"


class TagNamesTest(unittest.TestCase):
    def test_names_are_cleaned_and_deduplicated_ignoring_case(self):
        self.assertEqual(["Heizung", "Wartung 2026", "2026"], tag_names([" Heizung", "heizung", "Wartung   2026", 2026]))
        self.assertEqual(["AA", "bb"], tag_names("AA, bb ,, aa,BB"))
        self.assertEqual([], tag_names(None))

    def test_invalid_names_are_rejected(self):
        for names in (["a,b"], ["x" * (TAG_NAME_MAX_LENGTH + 1)], [["x"]], [True]):
            with self.subTest(names=names), self.assertRaises(ValueError):
                tag_names(names)


class TagsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.hv = self.user()
        group = self.hv.personal_group()
        self.group = group
        self.issuer = self.hv.invoice_issuer(group, name="Stadtwerke", postal_code="1", city="O")
        self.mg = self.hv.management_group(group, "Haus")
        house = self.hv.management_unit(self.mg, "Weg 1", "01234", "Ort")
        unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        tenant = self.hv.tenant(group, first_name="Erika", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        self.lease = self.hv.lease(unit, "2025-01-01", tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)
        self.interval = self.hv.billing_interval(self.mg, "2025-01-01", "2025-12-31")

    def user(self, dry_run=False):
        self.lines = []
        self.current = session(self.api, dry_run=dry_run, lines=self.lines)
        return Hausverwaltung(self.current, EXAMPLE_DIR)

    def invoice(self, hv=None, **fields):
        return (hv or self.hv).invoice(self.issuer, self.mg, INVOICE_DATE, amount=80.0, allocations=[("Zinsen", None)],
                                       description="Wasser", **fields)

    def claim(self, hv=None, **fields):
        return (hv or self.hv).settlement_claim(self.lease, self.interval, "2026-03-01", 120.5, **fields)

    def tag_puts(self):
        return [(path, body) for method, path, body in self.api.calls if method == "PUT" and path.endswith("/tags")]

    @staticmethod
    def names(record):
        return [tag["name"] for tag in record.data["tags"]]

    def test_tags_are_sent_when_creating(self):
        invoice = self.invoice(tags="AA, Wasser, aa")
        claim = self.claim(tags=["AA"])

        self.assertEqual(["AA", "Wasser"], self.names(invoice))
        self.assertEqual(["AA"], self.names(claim))
        self.assertEqual([], self.tag_puts())
        self.assertEqual(2, len(self.api.data["tags"]), "Rechnung und Forderung teilen sich das Tag AA.")

    def test_an_existing_record_gets_changed_tags_once(self):
        self.invoice(tags=["Alt"])
        self.claim()
        hv = self.user()

        hv.invoice(self.issuer, self.mg, INVOICE_DATE, amount=80.0, allocations=[("Zinsen", None)],
                   description="Wasser", tags=["Neu"])
        claim = hv.settlement_claim(self.lease, self.interval, "2026-03-01", 120.5, tags=["BKA"])

        self.assertEqual([("/invoices/{}/tags".format(self.api.data["invoices"][0]["id"]), {"tags": ["Neu"]}),
                          (f"/settlement-claims/{claim.id}/tags", {"tags": ["BKA"]})], self.tag_puts())
        self.assertEqual(["BKA"], self.names(claim))
        self.assertEqual(2, sum(1 for line in self.lines if UPDATED in line and TAG_KIND in line))

    def test_unchanged_or_missing_tags_send_nothing(self):
        self.invoice(tags=["AA"])
        hv = self.user()
        hv.session.report.verbose = True

        self.invoice(hv, tags=["aa"])
        self.invoice(hv)

        self.assertEqual([], self.tag_puts())
        self.assertTrue(any(EXISTING in line and TAG_KIND in line for line in self.lines))

    def test_dry_run_only_plans_changed_tags(self):
        invoice = self.invoice(tags=["Alt"])
        hv = self.user(dry_run=True)

        self.assertFalse(hv.tag(Record("Rechnung", invoice.label, invoice.id, dict(invoice.data)), ["Neu"]))

        self.assertEqual([], self.tag_puts())
        self.assertEqual(1, self.current.report.counts[PLANNED])

    def test_only_invoices_and_claims_have_tags_and_bad_names_fail_early(self):
        with self.assertRaises(ValueError):
            self.hv.tag(self.lease, ["AA"])
        with self.assertRaises(ValueError):
            self.invoice(tags=["a,b"])

    def test_a_rejected_tag_update_is_a_problem(self):
        invoice = self.invoice()
        self.api.fail("PUT", r"/invoices/\d+/tags")

        self.assertFalse(self.hv.tag(invoice, ["AA"]))

        self.assertEqual(1, len(self.current.report.problems))

    def test_tags_are_listed_and_deleted_by_name(self):
        self.invoice(tags=["AA"])
        self.claim(tags=["aa", "BKA"])
        self.assertEqual(["AA", "BKA"], [tag["name"] for tag in self.hv.tags()])
        self.assertEqual(["AA"], [tag["name"] for tag in self.hv.tags(name="aa")])
        self.assertEqual([], self.hv.tags(Record("Gruppe", "geplant")))

        self.assertFalse(self.hv.delete_tag(Record("Gruppe", "geplant"), "AA"))
        group = Record("Gruppe", "G", 7)
        self.api.data["tags"][0]["group_id"] = 7
        self.assertTrue(self.hv.delete_tag(group, " aa "))
        self.assertTrue(self.hv.delete_tag(group, "AA"))

        self.assertEqual(["BKA"], [tag["name"] for tag in self.api.data["tags"]])
        self.assertEqual([], self.api.data["invoices"][0]["tags"])
        self.assertEqual(1, self.current.report.counts[DELETED])
        self.assertEqual(1, self.current.report.counts[SKIPPED])
        with self.assertRaises(ValueError):
            self.hv.delete_tag(group, "  ")


if __name__ == "__main__":
    unittest.main()
