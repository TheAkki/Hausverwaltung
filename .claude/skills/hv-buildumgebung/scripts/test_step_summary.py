# KI-generiert: Tests für step_summary.py (Zahlen je ci-build-Schritt).
import io
import os
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout

import step_summary

PHP_LOG = (
    "  ......\n\n"
    "  \x1b[2mTests:\x1b[22m    \x1b[32;1m6 passed\x1b[39;22m (7 assertions)\n"
    "  Duration: 0.19s\n"
)
PHP_FAILED_LOG = (
    "  FAILED  Tests\\Unit\\ExampleTest > it works\n"
    "  Tests:    1 failed, 2 skipped, 2869 passed (9100 assertions)\n"
)
NODE_LOG = (
    "✔ formats money (1.2ms)\n"
    "ℹ tests 82\nℹ suites 0\nℹ pass 82\nℹ fail 0\nℹ cancelled 0\nℹ skipped 0\nℹ todo 0\n"
    "ℹ start of coverage report\n"
)
NODE_FAILED_LOG = "ℹ tests 5\nℹ pass 2\nℹ fail 1\nℹ cancelled 1\nℹ skipped 1\nℹ todo 0\n"
PY_LOG = "......\n" + "-" * 70 + "\nRan 364 tests in 0.116s\n\nOK\n"
PY_SKIPPED_LOG = "Ran 10 tests in 0.1s\n\nOK (skipped=2)\n"
PY_FAILED_LOG = "Ran 1 test in 0.1s\n\nFAILED (failures=1, errors=2, odd=3)\n"
PINT_LOG = "\n  ── Laravel  \n    PASS   ........................ 823 files  \n"
PINT_FAILED_LOG = "    FAIL   ................ 823 files, 1 style issue\n  ⨯ app/Foo.php\n"


class SummarizeTest(unittest.TestCase):
    def test_php_summary_without_colour_codes(self):
        self.assertEqual(step_summary.summarize("php-tests", PHP_LOG), "6 passed (7 assertions)")

    def test_php_summary_keeps_failures_and_skips(self):
        self.assertEqual(step_summary.summarize("php-tests", PHP_FAILED_LOG),
                         "1 failed, 2 skipped, 2869 passed (9100 assertions)")

    def test_php_uses_last_summary_line(self):
        text = "Tests:    1 passed\n" + PHP_LOG
        self.assertEqual(step_summary.summarize("php-tests", text), "6 passed (7 assertions)")

    def test_php_without_summary(self):
        self.assertEqual(step_summary.summarize("php-tests", "Fatal error\n"), "")

    def test_node_summary_shows_only_nonzero_counters(self):
        self.assertEqual(step_summary.summarize("js-tests", NODE_LOG), "82 Tests, 82 bestanden")

    def test_node_summary_with_problems(self):
        self.assertEqual(step_summary.summarize("js-tests", NODE_FAILED_LOG),
                         "5 Tests, 2 bestanden, 1 fehlgeschlagen, 1 abgebrochen, 1 übersprungen")

    def test_node_without_counters(self):
        self.assertEqual(step_summary.summarize("js-tests", "npm ERR! missing script\n"), "")

    def test_python_ok(self):
        self.assertEqual(step_summary.summarize("python-tests", PY_LOG), "364 Tests")

    def test_python_skipped(self):
        self.assertEqual(step_summary.summarize("python-tests", PY_SKIPPED_LOG), "10 Tests, 2 übersprungen")

    def test_python_failed_with_unknown_key(self):
        self.assertEqual(step_summary.summarize("python-tests", PY_FAILED_LOG),
                         "1 Tests, 1 fehlgeschlagen, 2 Fehler, 3 odd")

    def test_python_without_ran_line(self):
        self.assertEqual(step_summary.summarize("python-tests", "ImportError\n"), "")

    def test_python_ran_without_status(self):
        self.assertEqual(step_summary.summarize("python-tests", "Ran 3 tests in 1s\n"), "3 Tests")

    def test_pint_pass(self):
        self.assertEqual(step_summary.summarize("pint", PINT_LOG), "823 Dateien")

    def test_pint_fail(self):
        self.assertEqual(step_summary.summarize("pint", PINT_FAILED_LOG), "823 Dateien, 1 style issue")

    def test_pint_without_summary(self):
        self.assertEqual(step_summary.summarize("pint", "Could not open input file\n"), "")

    def test_step_without_numbers(self):
        self.assertEqual(step_summary.summarize("composer", PHP_LOG), "")
        self.assertEqual(step_summary.summarize("unbekannt", PHP_LOG), "")


class ReadTailTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.path = os.path.join(self.directory.name, "step.log")

    def write(self, data):
        with open(self.path, "wb") as handle:
            handle.write(data)

    def test_reads_whole_small_file(self):
        self.write(PY_LOG.encode())
        self.assertEqual(step_summary.read_tail(self.path), PY_LOG)

    def test_reads_only_the_end_of_large_files(self):
        self.write(b"x" * 50 + b"END")
        self.assertEqual(step_summary.read_tail(self.path, max_bytes=3), "END")

    def test_invalid_utf8_is_replaced(self):
        self.write(b"\xff ok")
        self.assertEqual(step_summary.read_tail(self.path), "\ufffd ok")

    def test_missing_file_gives_empty_text(self):
        self.assertEqual(step_summary.read_tail(self.path), "")


class MainTest(unittest.TestCase):
    def run_main(self, argv):
        out, err = io.StringIO(), io.StringIO()
        with redirect_stdout(out), redirect_stderr(err):
            code = step_summary.main(argv)
        return code, out.getvalue(), err.getvalue()

    def test_prints_summary(self):
        with tempfile.NamedTemporaryFile("w", suffix=".log", delete=False) as handle:
            handle.write(PY_LOG)
        self.addCleanup(os.unlink, handle.name)
        self.assertEqual(self.run_main(["python-tests", handle.name]), (0, "364 Tests\n", ""))

    def test_missing_log_prints_nothing(self):
        self.assertEqual(self.run_main(["php-tests", "/nicht/vorhanden.log"]), (0, "", ""))

    def test_wrong_arguments(self):
        code, out, err = self.run_main(["php-tests"])
        self.assertEqual((code, out), (step_summary.EXIT_USAGE, ""))
        self.assertIn("Aufruf", err)


if __name__ == "__main__":
    unittest.main()
