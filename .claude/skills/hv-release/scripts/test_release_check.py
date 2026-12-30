"""Tests für release_check.py (Releaseprüfung). KI-generiert."""
import datetime
import io
import json
import os
import subprocess
import sys
import tempfile
import unittest
import urllib.error
from contextlib import redirect_stdout
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import release_check as rc  # noqa: E402

TODAY = datetime.date(2026, 6, 1)


def statuses(findings):
    return [f.status for f in findings]


class VersionTest(unittest.TestCase):
    # KI-generiert
    def test_version_tuple_strips_prefix_prerelease_and_build(self):
        self.assertEqual((1, 2, 3), rc.version_tuple("v1.2.3-rc.1+20260101"))
        self.assertEqual((8, 3), rc.version_tuple("8.3"))
        self.assertEqual((), rc.version_tuple("dev-main"))

    # KI-generiert
    def test_is_breaking_major_and_zero_minor(self):
        self.assertTrue(rc.is_breaking("9.2.5", "10.1.0"))
        self.assertFalse(rc.is_breaking("3.15.12", "3.17.6"))
        self.assertTrue(rc.is_breaking("0.5.2", "0.6.0"))
        self.assertFalse(rc.is_breaking("0.5.2", "0.5.9"))
        self.assertFalse(rc.is_breaking("dev", "1.0.0"))


class HelperTest(unittest.TestCase):
    # KI-generiert
    def test_run_returns_output_and_handles_missing_program_and_timeout(self):
        code, out = rc.run([sys.executable, "-c", "print('x')"], os.getcwd())
        self.assertEqual((0, "x\n"), (code, out))
        self.assertEqual((127, ""), rc.run(["kein-programm-hv-release-test"], os.getcwd()))
        with mock.patch.object(rc.subprocess, "run", side_effect=subprocess.TimeoutExpired("x", 1)):
            self.assertEqual((124, ""), rc.run(["x"], os.getcwd()))

    # KI-generiert
    def test_fetch_json_success_and_errors(self):
        response = mock.MagicMock()
        response.__enter__.return_value.read.return_value = b'{"a": 1}'
        with mock.patch.object(rc.urllib.request, "urlopen", return_value=response):
            self.assertEqual({"a": 1}, rc.fetch_json("https://example.invalid/"))
        with mock.patch.object(rc.urllib.request, "urlopen", side_effect=urllib.error.URLError("nein")):
            self.assertIsNone(rc.fetch_json("https://example.invalid/"))

    # KI-generiert
    def test_parse_json_and_read_text(self):
        self.assertEqual([], rc.parse_json("[]"))
        self.assertIsNone(rc.parse_json("kein json"))
        self.assertIsNone(rc.parse_json(None))
        self.assertIsNone(rc.read_text(tempfile.gettempdir(), "gibt-es-nicht-hv-release.txt"))


class GitTest(unittest.TestCase):
    # KI-generiert
    def test_clean_state_on_main(self):
        findings = rc.git_findings("main", [], (0, 0), "v1.0.0", 3)
        self.assertEqual([rc.OK, rc.OK, rc.OK], statuses(findings))

    # KI-generiert
    def test_wrong_branch_dirty_behind_and_ahead(self):
        findings = rc.git_findings("feature", [" M a.php"], (2, 1), None, None)
        self.assertEqual([rc.WARNUNG, rc.WARNUNG, rc.WARNUNG, rc.HINWEIS, rc.HINWEIS], statuses(findings))
        self.assertEqual([" M a.php"], findings[1].details)

    # KI-generiert
    def test_no_remote_and_head_already_tagged(self):
        findings = rc.git_findings("main", [], None, "v1.0.0", 0)
        self.assertEqual([rc.OK, rc.HINWEIS, rc.HINWEIS], statuses(findings))
        self.assertIn("bereits", findings[2].text)

    # KI-generiert
    def test_private_paths_match_folders_and_exact_files_only(self):
        self.assertTrue(rc.is_private("private-assets/daten.yaml"))
        self.assertTrue(rc.is_private(".env"))
        self.assertFalse(rc.is_private(".env.example"))
        self.assertFalse(rc.is_private("docs/private-assets.md"))
        leaked = rc.private_findings(["README.md", "scripts/api-client/meine_daten/x.py"])
        self.assertEqual(rc.FEHLER, leaked[0].status)
        self.assertEqual(rc.OK, rc.private_findings(["README.md"])[0].status)

    # KI-generiert
    def test_collect_git_parses_commands(self):
        answers = {
            "rev-parse": (0, "main\n"), "status": (0, " M a\n"), "fetch": (0, ""),
            "describe": (0, "v1.0.0\n"), "ls-files": (0, "a\nb\n"),
        }

        def fake_run(cmd, cwd):
            if cmd[1] == "rev-list":
                return (0, "1\t2\n") if "--left-right" in cmd else (0, "4\n")
            return answers[cmd[1]]

        with mock.patch.object(rc, "run", side_effect=fake_run):
            data = rc.collect_git("/p", True)
        self.assertEqual(("main", [" M a"], (1, 2), "v1.0.0", 4, ["a", "b"]), data)

    # KI-generiert
    def test_collect_git_without_remote_and_tag(self):
        def fake_run(cmd, cwd):
            return (128, "") if cmd[1] in ("rev-list", "describe") else (0, "")

        with mock.patch.object(rc, "run", side_effect=fake_run):
            data = rc.collect_git("/p", False)
        self.assertEqual(("", [], None, None, None, []), data)


class ChangelogTest(unittest.TestCase):
    TEXT = "# Changelog\n\n## [Unveröffentlicht]\n\n- **Neu:** etwas\n* noch etwas\n\n## [1.0.0] - 2026-01-01\n\n- alt\n"

    # KI-generiert
    def test_unreleased_entries_stop_at_next_section(self):
        self.assertEqual(2, len(rc.unreleased_entries(self.TEXT)))
        self.assertIsNone(rc.unreleased_entries("# Changelog\n"))

    # KI-generiert
    def test_filled_section_and_tag_present(self):
        findings = rc.changelog_findings(self.TEXT, "v1.0.0", 5)
        self.assertEqual([rc.OK], statuses(findings))

    # KI-generiert
    def test_missing_file_section_empty_section_and_missing_tag(self):
        self.assertEqual([rc.FEHLER], statuses(rc.changelog_findings(None, None, None)))
        self.assertEqual([rc.WARNUNG], statuses(rc.changelog_findings("# Changelog\n", None, None)))
        empty = "## [Unveröffentlicht]\n\n## [0.9.0]\n"
        self.assertEqual([rc.WARNUNG, rc.HINWEIS], statuses(rc.changelog_findings(empty, "v1.0.0", 2)))


class OutdatedTest(unittest.TestCase):
    # KI-generiert
    def test_composer_categories(self):
        data = {"locked": [
            {"name": "a/safe", "version": "v1.0.0", "latest": "v1.1.0", "latest-status": "semver-safe-update",
             "abandoned": False},
            {"name": "b/major", "version": "1.0.0", "latest": "2.0.0", "latest-status": "update-possible", "abandoned": "c/neu"},
            {"name": "d/alt", "version": "1.0.0", "latest": "1.0.0", "latest-status": "up-to-date", "abandoned": True},
        ]}
        findings = rc.composer_findings(data)
        self.assertEqual([rc.WARNUNG, rc.HINWEIS, rc.WARNUNG], statuses(findings))
        self.assertEqual(["b/major (Ersatz: c/neu)", "d/alt (Ersatz: keiner)"], findings[2].details)

    # KI-generiert
    def test_composer_up_to_date_and_unreadable(self):
        self.assertEqual([rc.OK], statuses(rc.composer_findings({"installed": []})))
        self.assertEqual([rc.HINWEIS], statuses(rc.composer_findings(None)))

    # KI-generiert
    def test_npm_uses_lock_version_and_separates_major(self):
        lock = {"packages": {"node_modules/vite": {"version": "8.0.0"}}}
        data = {
            "vite": {"current": "8.3.0", "wanted": "8.4.0", "latest": "9.0.0"},
            "kein-stand": {"wanted": "1.0.0", "latest": "1.0.0"},
        }
        findings = rc.npm_findings(data, lock)
        self.assertEqual([rc.WARNUNG, rc.HINWEIS], statuses(findings))
        self.assertEqual(["vite 8.0.0 -> 8.4.0"], findings[0].details)

    # KI-generiert
    def test_npm_up_to_date_and_unreadable(self):
        self.assertEqual([rc.OK], statuses(rc.npm_findings({}, None)))
        self.assertEqual([rc.HINWEIS], statuses(rc.npm_findings(None, None)))


class ActionsTest(unittest.TestCase):
    WORKFLOW = "steps:\n  - uses: actions/checkout@v6\n    uses: docker/setup-buildx-action@v4\n" \
               "  - uses: ./.github/workflows/tests.yml\n  - uses: github/codeql-action/init@v3\n"

    # KI-generiert
    def test_used_actions_takes_lowest_major_and_skips_local(self):
        actions = rc.used_actions([self.WORKFLOW, "      - uses: actions/checkout@v7\n"])
        self.assertEqual({"actions/checkout": 6, "docker/setup-buildx-action": 4, "github/codeql-action": 3}, actions)

    # KI-generiert
    def test_actions_findings(self):
        actions = {"a/x": 6, "b/y": 4, "c/z": 1}
        findings = rc.actions_findings(actions, {"a/x": "v7.0.1", "b/y": "v4.2.0"})
        self.assertEqual([rc.WARNUNG, rc.HINWEIS], statuses(findings))
        self.assertEqual(["a/x@v6 -> v7.0.1"], findings[0].details)
        self.assertEqual([rc.OK], statuses(rc.actions_findings({"a/x": 7}, {"a/x": "v7.0.1"})))

    # KI-generiert
    def test_collect_actions_reads_workflows_and_fetches(self):
        with tempfile.TemporaryDirectory() as project:
            directory = os.path.join(project, rc.WORKFLOW_DIR)
            os.makedirs(directory)
            with open(os.path.join(directory, "a.yml"), "w", encoding="utf-8") as handle:
                handle.write(self.WORKFLOW)
            with open(os.path.join(directory, "notiz.txt"), "w", encoding="utf-8") as handle:
                handle.write("uses: x/y@v1\n")
            with mock.patch.object(rc, "fetch_json", side_effect=lambda url: {"tag_name": "v9"} if "checkout" in url else None):
                actions, latest = rc.collect_actions(project, False)
            self.assertEqual(3, len(actions))
            self.assertEqual({"actions/checkout": "v9"}, latest)
            self.assertEqual({}, rc.collect_actions(project, True)[1])
            self.assertEqual(({}, {}), rc.collect_actions(os.path.join(project, "leer"), False))


class RuntimeTest(unittest.TestCase):
    PHP = [
        {"cycle": "8.6", "eol": "2030-12-31", "support": "2028-12-31"},
        {"cycle": "8.3", "eol": "2026-08-31", "support": "2025-12-31"},
        {"cycle": "7.4", "eol": "2022-11-28"},
        {"cycle": "5.6", "eol": True},
        {"cycle": "9.0", "eol": False},
    ]
    NODE = [
        {"cycle": "27", "lts": False, "eol": "2027-06-01"},
        {"cycle": "26", "lts": "2026-10-28", "eol": "2029-04-30"},
        {"cycle": "24", "lts": "2025-10-28", "eol": "2028-04-30"},
        {"cycle": "22", "lts": True, "eol": "2027-04-30"},
    ]

    # KI-generiert
    def test_eol_states(self):
        soon = rc.eol_finding("php", "8.3", self.PHP, TODAY)
        self.assertEqual(rc.WARNUNG, soon.status)
        self.assertIn("Neueste: 8.6", soon.text)
        self.assertIn("nur noch Sicherheitsupdates", soon.text)
        self.assertEqual(rc.FEHLER, rc.eol_finding("php", "7.4", self.PHP, TODAY).status)
        self.assertEqual(rc.FEHLER, rc.eol_finding("php", "5.6", self.PHP, TODAY).status)
        self.assertEqual(rc.OK, rc.eol_finding("php", "9.0", self.PHP, TODAY).status)
        self.assertEqual(rc.OK, rc.eol_finding("php", "8.6", self.PHP, TODAY).status)
        self.assertEqual(rc.HINWEIS, rc.eol_finding("php", "1.0", self.PHP, TODAY).status)

    # KI-generiert
    def test_node_newest_is_latest_active_lts_and_codename_matches(self):
        self.assertEqual("24", rc.newest_cycle("nodejs", self.NODE, TODAY))
        self.assertEqual("22", rc.newest_cycle("nodejs", self.NODE[3:], TODAY))
        self.assertIsNone(rc.newest_cycle("nodejs", self.NODE[:1], TODAY))
        debian = [{"cycle": "13", "codename": "Trixie", "eol": "2030-06-30"}]
        self.assertEqual(rc.OK, rc.eol_finding("debian", "trixie", debian, TODAY).status)

    # KI-generiert
    def test_php_constraint_minimum(self):
        self.assertEqual((8, 3), rc.php_constraint_minimum({"require": {"php": "^8.3"}}))
        self.assertIsNone(rc.php_constraint_minimum({"require": {}}))
        self.assertIsNone(rc.php_constraint_minimum(None))

    # KI-generiert
    def test_runtime_findings_mismatch_minimum_and_missing_arg(self):
        docker_args = {"PHP_VERSION": "8.2", "NODE_VERSION": "22"}
        workflow_env = {"PHP_VERSION": "8.3", "NODE_VERSION": "22"}
        findings = rc.runtime_findings(docker_args, workflow_env, (8, 3), {"nodejs": self.NODE}, TODAY)
        self.assertEqual([rc.WARNUNG, rc.FEHLER, rc.OK, rc.WARNUNG], statuses(findings))
        self.assertIn("DEBIAN_RELEASE", findings[3].text)

    # KI-generiert
    def test_collect_runtime_reads_files_and_fetches(self):
        with tempfile.TemporaryDirectory() as project:
            os.makedirs(os.path.join(project, ".github", "workflows"))
            files = {
                rc.DOCKERFILE: "ARG PHP_VERSION=8.3\nARG NODE_VERSION=22\nFROM x\n",
                rc.TESTS_WORKFLOW: 'env:\n  PHP_VERSION: "8.3"\n  NODE_VERSION: "22"\n',
                rc.COMPOSER_JSON: json.dumps({"require": {"php": "^8.3"}}),
            }
            for name, text in files.items():
                with open(os.path.join(project, name), "w", encoding="utf-8") as handle:
                    handle.write(text)
            with mock.patch.object(rc, "fetch_json", side_effect=lambda url: [] if "php" in url else None):
                docker_args, workflow_env, minimum, cycles = rc.collect_runtime(project, False)
            self.assertEqual({"PHP_VERSION": "8.3", "NODE_VERSION": "22"}, docker_args)
            self.assertEqual("8.3", workflow_env["PHP_VERSION"])
            self.assertEqual((8, 3), minimum)
            self.assertEqual({"php": []}, cycles)
            self.assertEqual({}, rc.collect_runtime(project, True)[3])


class LicenseTest(unittest.TestCase):
    NOTICES = (
        "| Paket | Version | Lizenz |\n|---|---|---|\n"
        "| `a/mit` | 1.0.0 | MIT |\n"
        "| `b/dual` | 2.0 | BSD-3-Clause oder GPL-3.0-only |\n"
        "| `alpinejs` | 3.0.0 | MIT |\n"
        "| `weg/alt` | 1.0 | MIT |\n"
    )

    # KI-generiert
    def test_license_status(self):
        self.assertEqual(rc.OK, rc.license_status("x", ["MIT"], {})[0])
        self.assertEqual(rc.OK, rc.license_status("x", ["BSD-3-Clause", "GPL-3.0-only"], {})[0])
        self.assertEqual((rc.WARNUNG, rc.REVIEW_REASONS["Apache-2.0"]), rc.license_status("x", ["Apache-2.0"], {}))
        self.assertEqual(rc.OK, rc.license_status("x", ["Apache-2.0"], {"x": "Apache-2.0"})[0])
        self.assertEqual(rc.WARNUNG, rc.license_status("x", ["Apache-2.0"], {"x": "MIT"})[0])
        self.assertEqual(rc.FEHLER, rc.license_status("x", ["AGPL-3.0-only"], {})[0])
        self.assertEqual(rc.WARNUNG, rc.license_status("x", ["WTFPL"], {})[0])
        self.assertEqual(rc.WARNUNG, rc.license_status("x", [], {})[0])

    # KI-generiert
    def test_load_exceptions_requires_reason(self):
        with tempfile.TemporaryDirectory() as directory:
            path = os.path.join(directory, "ausnahmen.json")
            with open(path, "w", encoding="utf-8") as handle:
                json.dump([{"paket": "a", "lizenz": "Apache-2.0", "begruendung": "geprüft"},
                           {"paket": "b", "lizenz": "MPL-2.0"}, "kaputt"], handle)
            self.assertEqual({"a": "Apache-2.0"}, rc.load_exceptions(path))
            self.assertEqual({}, rc.load_exceptions(os.path.join(directory, "fehlt.json")))

    # KI-generiert
    def test_all_consistent(self):
        composer = {"dependencies": {
            "a/mit": {"version": "v1.0.0", "license": ["MIT"]},
            "b/dual": {"version": "2.0", "license": ["BSD-3-Clause", "GPL-3.0-only"]},
        }}
        notices = rc.parse_notices(self.NOTICES)
        del notices["weg/alt"]
        lock = {"packages": {"node_modules/alpinejs": {"version": "3.0.0"}}}
        self.assertEqual([rc.OK], statuses(rc.license_findings(composer, notices, lock, {})))

    # KI-generiert
    def test_problems_and_drift(self):
        composer = {"dependencies": {
            "a/mit": {"version": "v1.1.0", "license": ["MIT"]},
            "b/dual": {"version": "2.0", "license": ["BSD-3-Clause"]},
            "c/agpl": {"version": "1.0", "license": ["AGPL-3.0-only"]},
            "d/apache": {"version": "1.0", "license": ["Apache-2.0"]},
        }}
        notices = rc.parse_notices(self.NOTICES + "| `swagger` | 1.0 | Apache-2.0 |\n")
        lock = {"packages": {"node_modules/alpinejs": {"version": "3.1.0"}, "node_modules/swagger": {"version": "1.0"}}}
        findings = rc.license_findings(composer, notices, lock, {})
        self.assertEqual([rc.FEHLER, rc.WARNUNG, rc.WARNUNG], statuses(findings))
        self.assertEqual(2, len(findings[1].details))
        drift = "\n".join(findings[2].details)
        for expected in ("a/mit: THIRD-PARTY-NOTICES.md 1.0.0, composer.lock 1.1.0", "b/dual: Lizenz", "c/agpl 1.0: fehlt",
                         "alpinejs: THIRD-PARTY-NOTICES.md 3.0.0, package-lock.json 3.1.0", "weg/alt: steht in"):
            self.assertIn(expected, drift)

    # KI-generiert
    def test_unreadable_composer(self):
        self.assertEqual([rc.HINWEIS], statuses(rc.license_findings(None, {}, None, {})))


class ReportAndMainTest(unittest.TestCase):
    # KI-generiert
    def test_format_report_verdicts_and_detail_limit(self):
        many = [str(i) for i in range(rc.DETAIL_LIMIT + 2)]
        report = rc.format_report([rc.Finding("npm", rc.WARNUNG, "viel", many)])
        self.assertIn("… und 2 weitere", report)
        self.assertIn("releasefähig mit Warnungen", report)
        self.assertIn("NICHT releasefähig", rc.format_report([rc.Finding("privat", rc.FEHLER, "x")]))
        self.assertIn("Ergebnis: releasefähig (0 Fehler", rc.format_report([rc.Finding("git", rc.OK, "x")]))

    # KI-generiert
    def test_parse_args_rejects_unknown_check(self):
        args, selected = rc.parse_args(["--nur", "git, npm", "--offline"])
        self.assertEqual({"git", "npm"}, selected)
        self.assertTrue(args.offline)
        self.assertEqual(set(rc.CHECKS), rc.parse_args([])[1])
        with redirect_stdout(io.StringIO()), mock.patch("sys.stderr", io.StringIO()):
            with self.assertRaises(SystemExit):
                rc.parse_args(["--nur", "gibtsnicht"])

    # KI-generiert
    def test_run_checks_offline_calls_no_network(self):
        git_data = ("main", [], (0, 0), "v1.0.0", 1, ["README.md"])
        with mock.patch.object(rc, "collect_git", return_value=git_data), \
                mock.patch.object(rc, "fetch_json", side_effect=AssertionError("Netz")), \
                mock.patch.object(rc, "run", return_value=(0, json.dumps({"dependencies": {}}))), \
                mock.patch.object(rc, "read_text", return_value=None):
            findings = rc.run_checks("/p", set(rc.CHECKS), True, True, TODAY)
        areas = {f.area for f in findings}
        self.assertEqual(set(rc.CHECKS), areas)
        self.assertIn(rc.HINWEIS, [f.status for f in findings if f.area == "composer"])

    # KI-generiert
    def test_run_checks_online_parses_tools(self):
        def fake_run(cmd, cwd):
            if cmd[:2] == ["composer", "outdated"]:
                return 0, json.dumps({"locked": []})
            if cmd[:2] == ["npm", "outdated"]:
                return 0, ""
            return 1, ""

        with mock.patch.object(rc, "run", side_effect=fake_run), mock.patch.object(rc, "read_text", return_value=None):
            findings = rc.run_checks("/p", {"composer", "npm"}, False, False, TODAY)
        self.assertEqual([("composer", rc.OK), ("npm", rc.OK)], [(f.area, f.status) for f in findings])

    # KI-generiert
    def test_main_text_json_and_exit_codes(self):
        with mock.patch.object(rc, "run", return_value=(0, "/p\n")), \
                mock.patch.object(rc, "run_checks", return_value=[rc.Finding("privat", rc.FEHLER, "x")]):
            out = io.StringIO()
            with redirect_stdout(out):
                self.assertEqual(1, rc.main(["--json"], TODAY))
            self.assertEqual("FEHLER", json.loads(out.getvalue())[0]["status"])
        with mock.patch.object(rc, "run", return_value=(0, "/p\n")), \
                mock.patch.object(rc, "run_checks", return_value=[rc.Finding("git", rc.OK, "x")]):
            with redirect_stdout(io.StringIO()):
                self.assertEqual(0, rc.main([], TODAY))
        with mock.patch.object(rc, "run", return_value=(128, "")), mock.patch("sys.stderr", io.StringIO()):
            self.assertEqual(2, rc.main([], TODAY))


if __name__ == "__main__":
    unittest.main()
