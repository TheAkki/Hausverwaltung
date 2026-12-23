# KI-generiert
"""Mieter in eine andere Gruppe kopieren (copy_tenant) und verschieben (move_tenant)."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import CREATED, EXISTING, PLANNED, SKIPPED, UPDATED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

SELF_DISCLOSURE = "dokumente/selbstauskunft-meier.pdf"
CONTRACT = "dokumente/mietvertrag-eg-links.pdf"


class TenantTransferTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        self.own = self.hv.personal_group()
        self.shared = self.hv.group("Gemeinsam", create=True)

    def tenant(self, documents=()):
        return self.hv.tenant(self.own, first_name="Erika", last_name="Muster", street="Weg 1",
                              postal_code="01234", city="Ort", documents=documents)

    def tenants_in(self, group):
        return [t for t in self.api.data["tenants"] if t.get("user_group_id") == group.id]

    def documents_of(self, tenant_id):
        return [d["original_name"] for d in self.api.data["tenant-documents"] if d["tenant_id"] == tenant_id]

    # --- Kopieren -----------------------------------------------------------------

    def test_a_copy_is_created_once_and_found_on_the_next_run(self):
        tenant = self.tenant([SELF_DISCLOSURE])

        copy = self.hv.copy_tenant(tenant, self.shared)
        again = self.hv.copy_tenant(tenant, self.shared)

        self.assertEqual(1, len(self.tenants_in(self.shared)))
        self.assertEqual(copy.id, again.id)
        self.assertTrue(again.existed)
        self.assertEqual([], self.documents_of(copy.id))
        self.assertEqual(1, self.api.count("POST", f"/tenants/{tenant.id}/copy"))
        self.assertEqual(tenant.data["user_group_id"], self.own.id)

    def test_documents_come_along_only_when_asked(self):
        tenant = self.tenant([SELF_DISCLOSURE])

        copy = self.hv.copy_tenant(tenant, self.shared, documents=True)

        self.assertEqual(["selbstauskunft-meier.pdf"], self.documents_of(copy.id))
        self.assertTrue(self.api.calls[-1][2]["with_documents"])

    def test_missing_documents_are_added_to_an_existing_copy(self):
        tenant = self.tenant([SELF_DISCLOSURE])
        copy = self.hv.copy_tenant(tenant, self.shared)
        self.hv.tenant_document(tenant, CONTRACT)
        before = self.session.report.counts[UPDATED]

        self.hv.copy_tenant(tenant, self.shared, documents=True)
        self.assertEqual(before + 1, self.session.report.counts[UPDATED])
        existing = self.session.report.counts[EXISTING]

        self.hv.copy_tenant(tenant, self.shared, documents=True)

        self.assertEqual(["selbstauskunft-meier.pdf", "mietvertrag-eg-links.pdf"], self.documents_of(copy.id))
        self.assertEqual(before + 1, self.session.report.counts[UPDATED])
        self.assertEqual(existing + 2, self.session.report.counts[EXISTING])  # Kopie und Dokumente

    def test_a_failed_tenant_is_not_copied(self):
        self.api.fail("POST", r"/tenants")
        tenant = self.tenant()

        copy = self.hv.copy_tenant(tenant, self.shared, documents=True)

        self.assertFalse(copy.ready)
        self.assertEqual(0, self.api.count("POST", "/tenants/"))
        self.assertGreaterEqual(self.session.report.counts[SKIPPED], 1)

    def test_a_rejected_copy_is_a_problem(self):
        tenant = self.tenant()
        self.api.fail("POST", r"/tenants/\d+/copy")

        copy = self.hv.copy_tenant(tenant, self.shared)

        self.assertFalse(copy.ready)
        self.assertEqual(["Mieter"], [problem.kind for problem in self.session.report.problems])

    def test_copying_is_only_planned_in_a_dry_run(self):
        tenant = self.tenant()
        self.session.dry_run = True

        self.hv.copy_tenant(tenant, self.shared)

        self.assertEqual([], self.tenants_in(self.shared))
        self.assertEqual(1, self.session.report.counts[PLANNED])

    # --- Verschieben ----------------------------------------------------------------

    def test_a_tenant_without_lease_is_moved_once(self):
        tenant = self.tenant()

        updated = self.session.report.counts[UPDATED]
        self.assertTrue(self.hv.move_tenant(tenant, self.shared))
        existing = self.session.report.counts[EXISTING]
        self.assertTrue(self.hv.move_tenant(tenant, self.shared))

        self.assertEqual(self.shared.id, tenant.data["user_group_id"])
        self.assertEqual([tenant.id], [t["id"] for t in self.tenants_in(self.shared)])
        self.assertEqual(1, self.api.count("POST", f"/tenants/{tenant.id}/move"))
        self.assertEqual(updated + 1, self.session.report.counts[UPDATED])
        self.assertEqual(existing + 1, self.session.report.counts[EXISTING])

    def test_a_tenant_with_a_lease_is_reported_as_a_problem(self):
        tenant = self.tenant()
        self.api.data["leases"].append({"id": 999, "tenant_ids": [tenant.id]})

        self.assertFalse(self.hv.move_tenant(tenant, self.shared))

        self.assertEqual(self.own.id, tenant.data["user_group_id"])
        self.assertEqual(["Mieter verschieben"], [problem.kind for problem in self.session.report.problems])

    def test_moving_is_only_planned_in_a_dry_run(self):
        tenant = self.tenant()
        self.session.dry_run = True

        self.assertFalse(self.hv.move_tenant(tenant, self.shared))

        self.assertEqual(self.own.id, self.api.data["tenants"][-1]["user_group_id"])
        self.assertEqual(1, self.session.report.counts[PLANNED])

    def test_counts_use_the_report_outcomes(self):
        tenant = self.tenant()
        created_before = self.session.report.counts[CREATED]

        self.hv.copy_tenant(tenant, self.shared)

        self.assertEqual(created_before + 1, self.session.report.counts[CREATED])


if __name__ == "__main__":
    unittest.main()
