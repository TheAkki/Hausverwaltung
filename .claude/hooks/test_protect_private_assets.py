# KI-generiert
"""Tests für protect_private_assets.py (KI-generiert).

Aufruf: python3 -m unittest discover -s .claude/hooks
Jeder Test baut ein eigenes, leeres Projekt im Temp-Ordner – die echten
privaten Daten werden nie berührt.
"""

import io
import json
import os
import subprocess
import sys
import tempfile
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import protect_private_assets as hook  # noqa: E402

HOOK_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                         "protect_private_assets.py")


class HookTestCase(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.project = os.path.realpath(self.tmp.name)
        self.protected = os.path.join(self.project, hook.PROTECTED_DIR_NAME)
        self.scratch = os.path.join(self.project, "scratch")
        os.makedirs(os.path.join(self.protected, "files"))
        os.makedirs(self.scratch)
        os.symlink(os.path.join(self.protected, "files"),
                   os.path.join(self.scratch, "files-link"))
        patcher = mock.patch.dict(os.environ, {hook.PROJECT_DIR_ENV: self.project})
        patcher.start()
        self.addCleanup(patcher.stop)
        self.addCleanup(self.tmp.cleanup)

    def bash(self, command, cwd=None):
        return hook.decide({"tool_name": "Bash", "cwd": cwd or self.project,
                            "tool_input": {"command": command}})

    def assertDenied(self, command, cwd=None):  # noqa: N802
        reason = self.bash(command, cwd)
        self.assertIsNotNone(reason, command)
        self.assertIn(hook.PROTECTED_DIR_NAME, reason)

    def assertAllowed(self, command, cwd=None):  # noqa: N802
        self.assertIsNone(self.bash(command, cwd), command)


class FileToolTest(HookTestCase):
    # KI-generiert
    def test_edit_and_write_into_protected_dir_are_denied(self):
        for tool in ("Edit", "Write", "MultiEdit"):
            reason = hook.decide({"tool_name": tool, "cwd": self.project, "tool_input": {
                "file_path": os.path.join(self.protected, "fn4-daten.yaml")}})
            self.assertIsNotNone(reason, tool)

    # KI-generiert
    def test_notebook_edit_uses_notebook_path(self):
        reason = hook.decide({"tool_name": "NotebookEdit", "cwd": self.project,
                              "tool_input": {"notebook_path": "private-assets/a.ipynb"}})
        self.assertIsNotNone(reason)

    # KI-generiert
    def test_write_through_a_symlink_is_denied(self):
        reason = hook.decide({"tool_name": "Write", "cwd": self.project, "tool_input": {
            "file_path": os.path.join(self.scratch, "files-link", "x.pdf")}})
        self.assertIsNotNone(reason)

    # KI-generiert
    def test_writes_elsewhere_and_other_tools_are_allowed(self):
        self.assertIsNone(hook.decide({"tool_name": "Edit", "cwd": self.project, "tool_input": {
            "file_path": os.path.join(self.project, "app", "x.php")}}))
        self.assertIsNone(hook.decide({"tool_name": "Read", "cwd": self.project, "tool_input": {
            "file_path": os.path.join(self.protected, "fn4-daten.yaml")}}))
        self.assertIsNone(hook.decide({"tool_name": "Edit", "cwd": self.project,
                                       "tool_input": {"file_path": 7}}))

    # KI-generiert
    def test_a_similarly_named_sibling_is_not_protected(self):
        self.assertIsNone(hook.decide({"tool_name": "Write", "cwd": self.project, "tool_input": {
            "file_path": self.protected + "-copy/x.yaml"}}))


class IncidentTest(HookTestCase):
    """Die beiden Vorfälle vom 25.11.2026 (anonymisiert)."""

    # KI-generiert
    def test_cd_into_protected_dir_and_cp_over_a_file_is_denied(self):
        self.assertDenied(
            f"cd {self.protected} && S={self.scratch} && stat -c '%y %s' x.yaml "
            "&& cp $S/out/x.yaml x.yaml && wc -l x.yaml")

    # KI-generiert
    def test_inline_python_writing_from_inside_protected_dir_is_denied(self):
        self.assertDenied(
            f"cd {self.protected} && python3 -I - fn4-daten.yaml {self.scratch}/blk.yaml <<'EOF'\n"
            "import sys\np = sys.argv[1]\ns = open(p, encoding='utf-8').read()\n"
            "open(p, 'w', encoding='utf-8').write(s)\nEOF")

    # KI-generiert
    def test_running_a_script_from_inside_protected_dir_is_denied(self):
        self.assertDenied(f'cd {self.protected} && python3 -I {self.scratch}/gen.py "$PWD" {self.scratch}/out')


class BashDenyTest(HookTestCase):
    # KI-generiert
    def test_redirections_into_protected_dir_are_denied(self):
        for command in ("echo x > private-assets/a", "echo x >> private-assets/a",
                        "echo x &> private-assets/a", "cat <<EOF > private-assets/a\nhi\nEOF",
                        "ls 2> private-assets/err"):
            self.assertDenied(command)

    # KI-generiert
    def test_copy_move_and_delete_commands_are_denied(self):
        for command in ("cp out/a.yaml private-assets/a.yaml", "cp -t private-assets a b",
                        "rsync -a scratch/ private-assets/", "mv private-assets/a /tmp/b",
                        "rm -rf private-assets/files", "touch private-assets/a",
                        "echo x | tee private-assets/a", "mkdir private-assets/neu",
                        "ln -s /etc/hosts private-assets/hosts", "sudo cp a private-assets/",
                        "timeout 5 cp a private-assets/", "cp a b 2>/dev/null; cp c private-assets/"):
            self.assertDenied(command)

    # KI-generiert
    def test_in_place_editors_are_denied(self):
        for command in ("sed -i 's/a/b/' private-assets/x.yaml", "sed -Ei 's/a/b/' private-assets/x",
                        "sed --in-place -e 's/a/b/' private-assets/x", "perl -pi -e 's/a/b/' private-assets/x",
                        "awk -i inplace '{print}' private-assets/x"):
            self.assertDenied(command)

    # KI-generiert
    def test_variables_and_symlinks_are_followed(self):
        self.assertDenied("P=private-assets; cp a $P/b")
        self.assertDenied("export P=private-assets && cp a ${P}/b")
        self.assertDenied(f"cp a {self.scratch}/files-link/b.pdf")
        self.assertDenied("touch $HV_UNKNOWN_VAR/private-assets/x")

    # KI-generiert
    def test_archives_downloads_and_dd_are_denied(self):
        for command in ("tar -xzf a.tgz -C private-assets", "tar -C private-assets -xf a.tar",
                        "tar czf private-assets/a.tgz scratch", "unzip a.zip -d private-assets",
                        "dd if=/dev/zero of=private-assets/x", "curl -o private-assets/x https://example.invalid",
                        "wget -O private-assets/x https://example.invalid",
                        "soffice --convert-to pdf --outdir private-assets a.docx"):
            self.assertDenied(command)

    # KI-generiert
    def test_find_with_side_effects_and_git_clean_are_denied(self):
        self.assertDenied("find private-assets -name '*.bak' -delete")
        self.assertDenied("find private-assets -name '*.bak' -exec rm {} \\;")
        self.assertDenied("git clean -fdx")
        self.assertDenied("git stash --all")

    # KI-generiert
    def test_nested_shells_and_inline_code_are_denied(self):
        self.assertDenied("bash -c \"cp a private-assets/b\"")
        self.assertDenied("bash <<'EOF'\nrm private-assets/a\nEOF")
        self.assertDenied("python3 -c \"open('private-assets/x', 'w').write('1')\"")
        self.assertDenied("python3 - private-assets/x.yaml <<'EOF'\nimport sys, shutil\n"
                          "shutil.copy('a', sys.argv[1])\nEOF")
        self.assertDenied("php -r \"file_put_contents('private-assets/x', 'y');\"")

    # KI-generiert
    def test_unknown_programs_inside_protected_dir_are_denied(self):
        self.assertDenied("cd private-assets && make")
        self.assertDenied("make", cwd=self.protected)
        self.assertAllowed("ls", cwd=self.protected)
        self.assertDenied("wget https://example.invalid/x", cwd=self.protected)

    # KI-generiert
    def test_unparsable_command_mentioning_protected_dir_is_denied(self):
        self.assertDenied("echo 'offen > private-assets/x")


class BashAllowTest(HookTestCase):
    # KI-generiert
    def test_reading_commands_are_allowed(self):
        for command in ("cat private-assets/fn4-daten.yaml", "grep -n x private-assets/*.yaml",
                        "ls -la private-assets | head", "head -c 578 private-assets/x > scratch/x",
                        "cp private-assets/a.yaml scratch/a.yaml", "diff private-assets/a scratch/a",
                        "tar czf scratch/a.tgz private-assets", "find private-assets -name '*.pdf'",
                        "find private-assets -name '*.pdf' -exec ls -la {} \\;",
                        "sed -n '1,20p' private-assets/x.yaml", "tar tzf private-assets/a.tgz",
                        "unzip -l private-assets/a.zip"):
            self.assertAllowed(command)

    # KI-generiert
    def test_probe_copy_into_scratch_is_allowed(self):
        self.assertAllowed(
            f"rsync -a --exclude 'Archiv.tar.gz' private-assets/ {self.scratch}/pa/ && "
            f"sed -i -E \"s#(\\./)?private-assets/#{self.scratch}/pa/#g\" {self.scratch}/pa/*.yaml")

    # KI-generiert
    def test_inline_python_that_only_reads_is_allowed(self):
        self.assertAllowed("python3 -I - <<'EOF'\nimport yaml\n"
                           "print(yaml.safe_load(open('private-assets/x.yaml')))\nEOF")
        self.assertAllowed(f"python3 -I {self.scratch}/gen.py {self.project} {self.scratch}/out")

    # KI-generiert
    def test_read_only_commands_inside_protected_dir_are_allowed(self):
        self.assertAllowed("cd private-assets && ls files | head && grep -c x *.yaml")
        self.assertAllowed("cd private-assets && cd .. && cp a b")
        self.assertAllowed("cd private-assets; cd; cp a b")

    # KI-generiert
    def test_unrelated_commands_are_allowed(self):
        for command in ("git status", "php artisan migrate:fresh --seed --force 2>&1 | tail -5",
                        "echo hi > /dev/null", "cmd 2>&1 | tail", "", "VAR=1",
                        "echo 'offen", "rm -rf scratch/out", "git clean -fd"):
            self.assertAllowed(command)


class EdgeCaseTest(HookTestCase):
    # KI-generiert
    def test_option_forms_and_wrappers_are_understood(self):
        self.assertDenied("env A=1 cp a private-assets/")
        self.assertDenied("nice -n 5 cp a private-assets/")
        self.assertDenied("xargs -I {} cp {} private-assets/")
        self.assertDenied("sudo -u www-data touch private-assets/x")
        self.assertDenied("cp -t ../private-assets a", cwd=self.scratch)
        self.assertAllowed("cp -t private-assets a", cwd=self.scratch)
        self.assertAllowed("cp -t")
        self.assertDenied("rm -- private-assets/x")
        self.assertDenied("cp --target-directory=private-assets a b")
        self.assertDenied("tar --create --file private-assets/a.tar scratch")

    # KI-generiert
    def test_cd_inside_a_subshell_does_not_leak(self):
        self.assertAllowed('for f in $(cd private-assets && find . -name "*.yaml"); do echo "$f"; done; make')
        self.assertAllowed("(cd private-assets && ls) && make")
        self.assertAllowed("diff <(cd private-assets && cat a) b && make")
        self.assertDenied("(cd private-assets && make)")
        self.assertDenied('for f in a b; do cp "$f" private-assets/; done')
        self.assertDenied("if true; then touch private-assets/x; fi")
        self.assertDenied("cat a > >(tee private-assets/x)")

    # KI-generiert
    def test_reading_redirects_dashes_and_plain_scripts_are_allowed(self):
        self.assertAllowed("wc -l < private-assets/x.yaml")
        self.assertAllowed("echo x | tee -")
        self.assertAllowed("bash scripts/build.sh")
        self.assertAllowed("curl -s https://example.invalid")
        self.assertAllowed("env")


class MainTest(HookTestCase):
    # KI-generiert
    def test_main_in_process_writes_the_decision(self):
        payload = json.dumps({"tool_name": "Write", "cwd": self.project,
                              "tool_input": {"file_path": "private-assets/x"}})
        with mock.patch.object(sys, "stdin", io.StringIO(payload)), \
                mock.patch.object(sys, "stdout", io.StringIO()) as out:
            self.assertEqual(0, hook.main())
        self.assertEqual("deny", json.loads(out.getvalue())["hookSpecificOutput"]["permissionDecision"])
        with mock.patch.object(sys, "stdin", io.StringIO("{kaputt")), \
                mock.patch.object(sys, "stdout", io.StringIO()) as out:
            self.assertEqual(0, hook.main())
        self.assertEqual("", out.getvalue())

    def run_hook(self, stdin):
        env = dict(os.environ, **{hook.PROJECT_DIR_ENV: self.project})
        return subprocess.run([sys.executable, "-I", HOOK_PATH], input=stdin, env=env,
                              capture_output=True, text=True, check=True)

    # KI-generiert
    def test_denial_is_reported_as_pre_tool_use_json(self):
        result = self.run_hook(json.dumps({"tool_name": "Bash", "cwd": self.project,
                                           "tool_input": {"command": "touch private-assets/x"}}))
        output = json.loads(result.stdout)["hookSpecificOutput"]
        self.assertEqual("PreToolUse", output["hookEventName"])
        self.assertEqual("deny", output["permissionDecision"])
        self.assertIn("AGENTS.md", output["permissionDecisionReason"])

    # KI-generiert
    def test_allowed_and_invalid_input_produce_no_output(self):
        self.assertEqual("", self.run_hook(json.dumps({"tool_name": "Bash", "cwd": self.project,
                                                       "tool_input": {"command": "ls"}})).stdout)
        self.assertEqual("", self.run_hook("kein json").stdout)


if __name__ == "__main__":
    unittest.main()
