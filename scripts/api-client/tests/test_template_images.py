# KI-generiert
"""Kopf-, Fußbild und weitere Bilder einer Vorlage über billing_template()."""

import unittest

from hvapi import Hausverwaltung
from hvapi.report import CREATED, EXISTING, PLANNED, UPDATED

from .fake_api import FakeApi
from .helpers import EXAMPLE_DIR, run_admin, session

LOGO = "kopfbild.png"
RECEIPT = "belege/stadtwerke-wasser-2026-01.pdf"


class TemplateImagesTest(unittest.TestCase):
    def setUp(self):
        self.api = FakeApi()
        run_admin(self.api)
        self.lines = []
        self.session = session(self.api, lines=self.lines)
        self.hv = Hausverwaltung(self.session, EXAMPLE_DIR)
        self.group = self.hv.personal_group()

    def stored(self, template):
        return self.api._get("billing-templates", template.id)

    def posts(self, suffix):
        return sum(1 for method, path, _ in self.api.calls if method == "POST" and path.endswith(suffix))

    def test_a_new_template_gets_header_and_footer_in_one_request_and_its_images(self):
        template = self.hv.billing_template(self.group, "Brief", content="x", header_image=LOGO, footer_image=LOGO,
                                            images={"unterschrift": LOGO, "stempel": RECEIPT})

        stored = self.stored(template)
        self.assertEqual(("kopf.png", "fuss.png"), (stored["header_image_path"], stored["footer_image_path"]))
        self.assertEqual({"unterschrift": "kopfbild.png", "stempel": "stadtwerke-wasser-2026-01.pdf"},
                         {image["name"]: image["original_name"] for image in stored["images"]})
        self.assertEqual(0, self.posts("-image"))
        self.assertEqual(2, self.reported(CREATED, "Vorlagenbild"))

    def reported(self, outcome, kind):
        return sum(1 for line in self.lines if line.strip().startswith(f"{outcome}  {kind}:"))

    def test_a_second_run_uploads_nothing_again(self):
        self.hv.billing_template(self.group, "Brief", content="x", footer_image=LOGO, images={"unterschrift": LOGO})
        before = len(self.api.calls)

        self.hv.billing_template(self.group, "Brief", content="x", footer_image=LOGO, images={"unterschrift": LOGO})

        self.assertEqual([], [call for call in self.api.calls[before:] if call[0] == "POST"])
        self.assertEqual(0, self.session.report.counts[UPDATED])

    def test_an_existing_template_gets_missing_slot_images_and_new_or_changed_images(self):
        template = self.hv.billing_template(self.group, "Brief", content="x", header_image=LOGO, images={"unterschrift": LOGO})

        self.hv.billing_template(self.group, "Brief", content="x", header_image=RECEIPT, footer_image=LOGO,
                                 images={"unterschrift": RECEIPT, "logo": LOGO})

        stored = self.stored(template)
        self.assertEqual("kopf.png", stored["header_image_path"])  # vorhandenes Kopfbild bleibt
        self.assertEqual("kopfbild.png", stored["footer_image_path"])  # fehlendes Fußbild ergänzt
        self.assertEqual(1, self.posts("/footer-image"))
        self.assertEqual(0, self.posts("/header-image"))
        self.assertEqual({"unterschrift": "stadtwerke-wasser-2026-01.pdf", "logo": "kopfbild.png"},
                         {image["name"]: image["original_name"] for image in stored["images"]})
        self.assertEqual(1, self.reported(UPDATED, "Vorlagenbild"))  # unterschrift ersetzt
        # Erster Lauf: unterschrift; zweiter Lauf: Fußbild und logo.
        self.assertEqual(3, self.reported(CREATED, "Vorlagenbild"))

    def test_images_are_only_planned_in_a_dry_run(self):
        self.hv.billing_template(self.group, "Brief", content="x")
        self.session.dry_run = True

        self.hv.billing_template(self.group, "Brief", content="x", footer_image=LOGO, images={"unterschrift": LOGO})

        self.assertEqual(0, self.posts("/images") + self.posts("/footer-image"))
        self.assertEqual(2, self.session.report.counts[PLANNED])

    def test_a_missing_image_file_is_a_problem_of_that_image_only(self):
        template = self.hv.billing_template(self.group, "Brief", content="x", images={"fehlt": "gibt-es-nicht.png", "da": LOGO})

        self.assertEqual(["Vorlagenbild"], [problem.kind for problem in self.session.report.problems])
        self.assertEqual(["da"], [image["name"] for image in self.stored(template)["images"]])

    def test_an_unchanged_image_counts_as_existing(self):
        self.hv.billing_template(self.group, "Brief", content="x", images={"logo": LOGO})
        before = self.session.report.counts[EXISTING]

        self.hv.billing_template(self.group, "Brief", content="x", images={"logo": LOGO})

        self.assertEqual(before + 2, self.session.report.counts[EXISTING])  # Vorlage und Bild


if __name__ == "__main__":
    unittest.main()
