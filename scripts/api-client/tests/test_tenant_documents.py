# KI-generiert
"""Dokumente eines Mieters über tenant(documents=…) und tenant_document()."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import CREATED, EXISTING, PLANNED, SKIPPED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, run_user, session

SELF_DISCLOSURE = "dokumente/selbstauskunft-meier.pdf"
CONTRACT = "dokumente/mietvertrag-eg-links.pdf"
KIND = "Mieterdokument"


class TenantDocumentsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        self.group = self.hv.personal_group()

    def tenant(self, documents=()):
        return self.hv.tenant(self.group, first_name="Erika", last_name="Muster", street="Weg 1",
                              postal_code="01234", city="Ort", documents=documents)

    def names(self):
        return [document["original_name"] for document in self.api.data["tenant-documents"]]

    def reported(self, outcome):
        return sum(1 for line in self.lines if line.strip().startswith(f"{outcome}  {KIND}:"))

    def test_every_document_is_uploaded_to_the_tenant(self):
        tenant = self.tenant([SELF_DISCLOSURE, CONTRACT])

        self.assertEqual(["selbstauskunft-meier.pdf", "mietvertrag-eg-links.pdf"], self.names())
        self.assertTrue(all(document["tenant_id"] == tenant.id for document in self.api.data["tenant-documents"]))
        self.assertEqual(2, self.reported(CREATED))

    def test_a_single_path_is_one_document(self):
        self.tenant(SELF_DISCLOSURE)

        self.assertEqual(["selbstauskunft-meier.pdf"], self.names())

    def test_a_tenant_without_documents_uploads_nothing(self):
        self.tenant()

        self.assertEqual([], self.names())
        self.assertFalse(any(method == "GET" and path.startswith("/tenants/") for method, path, _ in self.api.calls))

    def test_a_second_run_uploads_only_new_documents(self):
        self.tenant([SELF_DISCLOSURE])
        before = self.session.report.counts[EXISTING]

        self.tenant([SELF_DISCLOSURE, CONTRACT])

        self.assertEqual(["selbstauskunft-meier.pdf", "mietvertrag-eg-links.pdf"], self.names())
        self.assertEqual(2, self.reported(CREATED))
        self.assertEqual(before + 2, self.session.report.counts[EXISTING])  # Mieter und Selbstauskunft

    def test_tenant_document_attaches_a_file_afterwards(self):
        tenant = self.tenant()

        self.assertTrue(self.hv.tenant_document(tenant, SELF_DISCLOSURE))
        self.assertTrue(self.hv.tenant_document(tenant, SELF_DISCLOSURE))

        self.assertEqual(["selbstauskunft-meier.pdf"], self.names())

    def test_a_missing_file_is_a_problem_of_that_document_only(self):
        self.tenant(["gibt-es-nicht.pdf", SELF_DISCLOSURE])

        self.assertEqual([KIND], [problem.kind for problem in self.session.report.problems])
        self.assertEqual(["selbstauskunft-meier.pdf"], self.names())

    def test_a_rejected_upload_is_reported(self):
        self.api.fail("POST", r"/tenants/\d+/documents")

        self.tenant([SELF_DISCLOSURE])

        self.assertEqual([KIND], [problem.kind for problem in self.session.report.problems])
        self.assertEqual([], self.names())

    def test_documents_are_only_planned_in_a_dry_run(self):
        self.tenant()
        self.session.dry_run = True

        self.tenant([SELF_DISCLOSURE])

        self.assertEqual([], self.names())
        self.assertEqual(1, self.session.report.counts[PLANNED])

    def test_documents_of_a_failed_tenant_are_skipped(self):
        self.api.fail("POST", r"/tenants")

        self.tenant([SELF_DISCLOSURE])

        self.assertEqual([], self.names())
        self.assertEqual(1, self.session.report.counts[SKIPPED])

    def test_the_example_uploads_its_tenant_document_once(self):
        run_user(self.api)
        run_user(self.api)

        self.assertEqual(1, self.names().count("selbstauskunft-meier.pdf"))


if __name__ == "__main__":
    unittest.main()
