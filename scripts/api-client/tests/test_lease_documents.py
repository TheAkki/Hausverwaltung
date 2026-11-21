# KI-generiert
"""Dokumente eines Mietvertrags über lease(documents=…) und lease_document()."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import CREATED, EXISTING, PLANNED, SKIPPED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, run_user, session

CONTRACT = "dokumente/mietvertrag-eg-links.pdf"
RECEIPT = "belege/stadtwerke-wasser-2026-01.pdf"
LEASE_START = "2026-01-01"


class LeaseDocumentsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        group = self.hv.personal_group()
        tenant = self.hv.tenant(group, first_name="Max", last_name="Muster", street="Weg 1", postal_code="01234", city="Ort")
        house = self.hv.management_unit(self.hv.management_group(group, "Haus"), "Weg 1", "01234", "Ort")
        self.unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        self.tenant = tenant

    def lease(self, documents=()):
        return self.hv.lease(self.unit, LEASE_START, tenants=[self.tenant], rent_adjustment_type="fixed",
                             cold_rent=400.0, documents=documents)

    def names(self):
        return [document["original_name"] for document in self.api.data["lease-documents"]]

    def reported(self, outcome):
        return sum(1 for line in self.lines if line.strip().startswith(f"{outcome}  Mietvertragsdokument:"))

    def test_every_document_is_uploaded_to_the_lease(self):
        lease = self.lease([CONTRACT, RECEIPT])

        self.assertEqual(["mietvertrag-eg-links.pdf", "stadtwerke-wasser-2026-01.pdf"], self.names())
        self.assertTrue(all(document["lease_id"] == lease.id for document in self.api.data["lease-documents"]))
        self.assertEqual(2, self.reported(CREATED))

    def test_a_single_path_is_one_document(self):
        self.lease(CONTRACT)

        self.assertEqual(["mietvertrag-eg-links.pdf"], self.names())

    def test_a_second_run_uploads_only_new_documents(self):
        self.lease([CONTRACT])
        before = self.session.report.counts[EXISTING]

        self.lease([CONTRACT, RECEIPT])

        self.assertEqual(["mietvertrag-eg-links.pdf", "stadtwerke-wasser-2026-01.pdf"], self.names())
        self.assertEqual(2, self.reported(CREATED))
        self.assertEqual(before + 2, self.session.report.counts[EXISTING])  # Mietvertrag und Mietvertrag.pdf

    def test_lease_document_attaches_a_file_afterwards(self):
        lease = self.lease()

        self.assertTrue(self.hv.lease_document(lease, CONTRACT))
        self.assertTrue(self.hv.lease_document(lease, CONTRACT))

        self.assertEqual(["mietvertrag-eg-links.pdf"], self.names())

    def test_a_missing_file_is_a_problem_of_that_document_only(self):
        self.lease(["gibt-es-nicht.pdf", CONTRACT])

        self.assertEqual(["Mietvertragsdokument"], [problem.kind for problem in self.session.report.problems])
        self.assertEqual(["mietvertrag-eg-links.pdf"], self.names())

    def test_a_rejected_upload_is_reported(self):
        self.api.fail("POST", r"/leases/\d+/documents")

        self.lease([CONTRACT])

        self.assertEqual(["Mietvertragsdokument"], [problem.kind for problem in self.session.report.problems])
        self.assertEqual([], self.names())

    def test_documents_are_only_planned_in_a_dry_run(self):
        self.lease()
        self.session.dry_run = True

        self.lease([CONTRACT])

        self.assertEqual([], self.names())
        self.assertEqual(1, self.session.report.counts[PLANNED])

    def test_documents_of_a_failed_lease_are_skipped(self):
        self.api.fail("POST", r"/leases")

        self.lease([CONTRACT])

        self.assertEqual([], self.names())
        self.assertEqual(1, self.session.report.counts[SKIPPED])

    def test_the_example_uploads_its_lease_document_once(self):
        run_user(self.api)
        run_user(self.api)

        self.assertEqual(1, self.names().count("mietvertrag-eg-links.pdf"))


if __name__ == "__main__":
    unittest.main()
