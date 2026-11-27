# KI-generiert
"""Dokumentenplatzhalter: Dateien in Platzhalter legen, weitere Dokumente mit
Beschreibung, Checkboxen je Mietvertrag, Dokumenten-Warnung der Gruppe und die Liste
fehlender Dokumente."""

import os
import tempfile
import unittest

from hvapi import Hausverwaltung
from hvapi.documents import CHECKS_KIND, SLOT_KIND, WARNINGS_KIND, slot_value, warning_start_value
from hvapi.report import CREATED, EXISTING, PLANNED, UPDATED
from hvapi.session import Record

from .fake_api import FakeApi
from .helpers import run_admin, session


class NamesTest(unittest.TestCase):
    def test_slots_and_starts_accept_api_values_and_german_names(self):
        self.assertEqual("privacy", slot_value("DSGVO"))
        self.assertEqual("handover_move_out", slot_value(" protokoll-auszug "))
        self.assertEqual("contract", slot_value("contract"))
        self.assertEqual("lease_start", warning_start_value("Beginn   Mietvertrag"))
        self.assertEqual("contract_stored", warning_start_value("contract_stored"))
        for wrong in (lambda: slot_value("Ausweis"), lambda: warning_start_value("morgen")):
            with self.assertRaises(ValueError):
                wrong()


class DocumentsTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        for name in ("vertrag.pdf", "vertrag-neu.pdf", "foto.jpg"):
            with open(os.path.join(self.directory.name, name), "wb") as handle:
                handle.write(b"%PDF")
        self.hv = self.user()
        self.group = self.hv.personal_group()
        mg = self.hv.management_group(self.group, "Haus")
        house = self.hv.management_unit(mg, "Weg 1", "01234", "Ort")
        unit = self.hv.rental_unit(house, "Wohnung", "EG", size=50.0, is_relevant_for_billing=True)
        tenant = self.hv.tenant(self.group, first_name="Erika", last_name="Muster", street="Weg 1",
                                postal_code="01234", city="Ort")
        self.lease = self.hv.lease(unit, "2025-01-01", tenants=[tenant], rent_adjustment_type="fixed", cold_rent=400.0)

    def user(self, dry_run=False):
        self.lines = []
        self.current = session(self.api, dry_run=dry_run, lines=self.lines)
        return Hausverwaltung(self.current, self.directory.name)

    def documents(self):
        return [(d["original_name"], d.get("slot"), d.get("description")) for d in self.api.data["lease-documents"]]

    def outcomes(self, kind):
        return [line for line in self.lines if kind in line]

    def test_a_slot_file_is_uploaded_once_and_replaced_by_a_new_name(self):
        self.current.report.verbose = True
        self.assertTrue(self.hv.slot_document(self.lease, "Mietvertrag", "vertrag.pdf"))
        self.assertTrue(self.hv.slot_document(self.lease, "contract", "vertrag.pdf"))
        self.assertTrue(self.hv.slot_document(self.lease, "contract", "vertrag-neu.pdf"))

        self.assertEqual([("vertrag-neu.pdf", "contract", None)], self.documents())
        self.assertEqual(2, self.api.count("POST", f"/leases/{self.lease.id}/documents"))
        slot_lines = self.outcomes(SLOT_KIND)
        self.assertEqual([1, 1], [sum(1 for line in slot_lines if outcome in line) for outcome in (CREATED, UPDATED)],
                         "Der erste Upload legt an, der neue Name ersetzt; der gleiche Name bleibt.")

    def test_other_documents_get_a_description_and_ignore_slot_files_with_the_same_name(self):
        self.hv.slot_document(self.lease, "DSGVO", "foto.jpg")
        self.hv.lease_document(self.lease, "foto.jpg", description="Zählerstand")
        self.hv.lease_document(self.lease, "foto.jpg", description="Zählerstand")

        self.assertEqual([("foto.jpg", "privacy", None), ("foto.jpg", None, "Zählerstand")], self.documents())

    def test_document_status_and_missing_documents_are_read(self):
        self.hv.slot_document(self.lease, "contract", "vertrag.pdf")
        self.api.data["missing-documents"] = [{"slot": "handover_move_in", "lease_id": self.lease.id}]

        status = {entry["slot"]: entry["state"] for entry in self.hv.document_status(self.lease)}

        self.assertEqual("present", status["contract"])
        self.assertEqual("missing", status["privacy"])
        self.assertEqual([{"slot": "handover_move_in", "lease_id": self.lease.id}], self.hv.missing_documents())
        self.assertEqual([], self.hv.document_status(Record("Mietvertrag", "geplant")))

    def test_checks_are_sent_only_when_they_change(self):
        self.current.report.verbose = True
        self.assertTrue(self.hv.document_checks(self.lease, {"DSGVO": False, "contract": True}))
        self.assertFalse(self.hv.document_checks(self.lease, {"privacy": False}))

        puts = [body for method, path, body in self.api.calls if method == "PUT" and path.endswith("/document-checks")]
        self.assertEqual([{"checks": {"privacy": False}}], puts)
        self.assertTrue(any(EXISTING in line for line in self.outcomes(CHECKS_KIND)))
        with self.assertRaises(ValueError):
            self.hv.document_checks(self.lease, {"privacy": "nein"})

    def test_warnings_are_sent_only_when_they_change(self):
        self.current.report.verbose = True
        wanted = {"DSGVO": {"active": False, "warning_start": "Erstellen"}, "Mietvertrag": {"active": True}}
        self.assertTrue(self.hv.document_warnings(self.group, wanted))
        self.assertFalse(self.hv.document_warnings(self.group, wanted))

        puts = [body for method, path, body in self.api.calls if method == "PUT" and path.endswith("/document-warnings")]
        self.assertEqual([{"warnings": {"privacy": {"active": False, "warning_start": "created"}}}], puts)
        self.assertTrue(any(EXISTING in line for line in self.outcomes(WARNINGS_KIND)))
        for wrong in ({"DSGVO": {"farbe": "rot"}}, {"DSGVO": {"active": "ja"}}, {"DSGVO": {"warning_start": "bald"}}):
            with self.subTest(wrong=wrong), self.assertRaises(ValueError):
                self.hv.document_warnings(self.group, wrong)

    def test_dry_run_plans_changes_and_planned_records_send_nothing(self):
        hv = self.user(dry_run=True)

        self.assertFalse(hv.document_checks(self.lease, {"privacy": False}))
        self.assertFalse(hv.slot_document(self.lease, "contract", "vertrag.pdf"))
        self.assertFalse(hv.document_warnings(Record("Gruppe", "geplant"), {"DSGVO": {"active": True}}))

        self.assertEqual(3, self.current.report.counts[PLANNED])
        self.assertEqual([], [call for call in self.api.calls if call[0] in ("PUT", "POST") and "document" in call[1]])
        self.assertEqual(1, len(self.outcomes(SLOT_KIND)))

    def test_a_rejected_upload_is_a_problem(self):
        self.api.fail("POST", r"/leases/\d+/documents")

        self.assertFalse(self.hv.slot_document(self.lease, "contract", "vertrag.pdf"))
        self.assertFalse(self.hv.slot_document(self.lease, "contract", "fehlt.pdf"))

        self.assertEqual(2, len(self.current.report.problems))


if __name__ == "__main__":
    unittest.main()
