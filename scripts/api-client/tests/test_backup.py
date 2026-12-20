# KI-generiert
"""Backup herunterladen und einspielen: Passwortquellen, sichere Übertragung, Dateien."""

import datetime
import io
import json
import os
import stat
import subprocess
import tempfile
import unittest
import zipfile
from urllib.error import HTTPError, URLError

from hvapi import backup
from hvapi.backup import BackupError
from hvapi.backup_cli import export_main, import_main, target_path
from hvapi.client import ApiClient, ApiError

PASSWORD = "ein-langes-test-passwort-123"
SECURE_URL = "https://hv.example.test/api"
LOCAL_URL = "http://127.0.0.1:8000/api"
REMOTE_HTTP_URL = "http://hv.example.test/api"
ZIP_BYTES = b"PK\x03\x04-test-"
LOCAL_HEADER = b"PK\x03\x04"
CENTRAL_HEADER = b"PK\x01\x02"
LOCAL_FLAG_OFFSET = 6
CENTRAL_FLAG_OFFSET = 8


def read_bytes(path: str) -> bytes:
    with open(path, "rb") as handle:
        return handle.read()


def write_bytes(path: str, data: bytes) -> None:
    with open(path, "wb") as handle:
        handle.write(data)


def write_zip(path: str, encrypted: bool) -> str:
    """Ein ZIP mit einem Eintrag; ``encrypted`` setzt das Verschlüsselungs-Bit wie AES-ZIPs."""
    with zipfile.ZipFile(path, "w") as archive:
        archive.writestr("backup.json", "{}")
    if encrypted:
        data = bytearray(read_bytes(path))
        for signature, offset in ((LOCAL_HEADER, LOCAL_FLAG_OFFSET), (CENTRAL_HEADER, CENTRAL_FLAG_OFFSET)):
            position = data.index(signature) + offset
            data[position] |= backup.ZIP_ENCRYPTED_FLAG
        write_bytes(path, bytes(data))
    return path


class FakeBackupClient:
    """Steht für ApiClient: merkt sich Aufrufe, liefert ZIP-Bytes oder eine Meldung."""

    def __init__(self, base_url=SECURE_URL, error=None, response=None):
        self.base_url = base_url
        self.error = error
        self.response = {"message": "Backup importiert"} if response is None else response
        self.downloads = []
        self.uploads = []
        self.token = ""
        self.logged_out = False

    def download(self, path, target, headers=None):
        self.downloads.append((path, headers))
        if self.error:
            raise self.error
        target.write(ZIP_BYTES)

    def upload_file(self, path, field, file_path, headers=None):
        self.uploads.append((path, field, file_path, headers))
        if self.error:
            raise self.error
        return self.response

    def login(self, email, password):
        return self

    def logout(self):
        self.logged_out = True


class TempDirTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = self.tmp.name

    def tearDown(self):
        self.tmp.cleanup()

    def secret_file(self, content: str, mode: int = 0o600) -> str:
        path = os.path.join(self.dir, "passwort")
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(content)
        os.chmod(path, mode)
        return path


class PasswordSourceTest(TempDirTest):
    def test_the_password_file_comes_first_and_loses_exactly_one_line_end(self):
        path = self.secret_file(PASSWORD + " \n\n")
        environ = {backup.ENV_PASSWORD_FILE: path, backup.ENV_PASSWORD_COMMAND: "nicht-benutzt"}
        self.assertEqual(PASSWORD + " \n", backup.read_password(environ))
        self.assertEqual(PASSWORD, backup.password_from_file(self.secret_file(PASSWORD + "\r\n")))
        self.assertEqual(PASSWORD, backup.password_from_file(self.secret_file(PASSWORD)))

    def test_a_password_file_others_can_read_is_refused(self):
        path = self.secret_file(PASSWORD, 0o644)
        with self.assertRaisesRegex(BackupError, "chmod 600"):
            backup.password_from_file(path)

    def test_a_missing_or_empty_password_file_is_refused(self):
        with self.assertRaisesRegex(BackupError, "nicht lesbar"):
            backup.password_from_file(os.path.join(self.dir, "fehlt"))
        with self.assertRaisesRegex(BackupError, "leer"):
            backup.password_from_file(self.secret_file("\n"))

    def test_a_password_file_of_another_user_is_refused(self):
        path = self.secret_file(PASSWORD)
        original = os.getuid
        os.getuid = lambda: os.stat(path).st_uid + 1
        try:
            with self.assertRaisesRegex(BackupError, "anderen Benutzer"):
                backup.password_from_file(path)
        finally:
            os.getuid = original

    def test_the_systemd_credential_is_used_next(self):
        path = os.path.join(self.dir, backup.CREDENTIAL_NAME)
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(PASSWORD)
        # systemd gibt den Lesezugriff per ACL; die Gruppenbits zeigen dann die ACL-Maske.
        os.chmod(path, 0o440)
        environ = {backup.ENV_CREDENTIALS_DIRECTORY: self.dir, backup.ENV_PASSWORD_COMMAND: "nicht-benutzt"}
        self.assertEqual(PASSWORD, backup.read_password(environ))

    def test_a_credentials_directory_without_the_file_falls_through(self):
        environ = {backup.ENV_CREDENTIALS_DIRECTORY: self.dir}
        self.assertEqual(PASSWORD, backup.read_password(environ, prompt=lambda text: PASSWORD, interactive=True))

    def test_the_command_runs_without_shell_and_its_output_is_the_password(self):
        calls = []

        def run(arguments, **options):
            calls.append((arguments, options))
            return subprocess.CompletedProcess(arguments, 0, PASSWORD + "\n", "")

        environ = {backup.ENV_PASSWORD_COMMAND: "pass show 'hv/backup'"}
        self.assertEqual(PASSWORD, backup.read_password(environ, run=run))
        arguments, options = calls[0]
        self.assertEqual(["pass", "show", "hv/backup"], arguments)
        self.assertNotIn("shell", options)
        self.assertTrue(options["capture_output"])

    def test_a_failing_or_missing_command_is_reported_without_its_output(self):
        def failing(arguments, **options):
            return subprocess.CompletedProcess(arguments, 1, PASSWORD, "")

        with self.assertRaises(BackupError) as raised:
            backup.password_from_command("pass show x", failing)
        self.assertNotIn(PASSWORD, str(raised.exception))
        self.assertIn("Code 1", str(raised.exception))

        def missing(arguments, **options):
            raise FileNotFoundError(2, "No such file")

        with self.assertRaisesRegex(BackupError, "nicht ausführbar"):
            backup.password_from_command("gibt-es-nicht", missing)

        def slow(arguments, **options):
            raise subprocess.TimeoutExpired(arguments, options["timeout"])

        with self.assertRaisesRegex(BackupError, "nicht ausführbar"):
            backup.password_from_command("langsam", slow)

        with self.assertRaisesRegex(BackupError, "leer"):
            backup.password_from_command("   ")

    def test_an_empty_command_output_is_refused(self):
        def empty(arguments, **options):
            return subprocess.CompletedProcess(arguments, 0, "\n", "")

        with self.assertRaisesRegex(BackupError, "leer"):
            backup.password_from_command("echo", empty)

    def test_the_prompt_asks_twice_for_an_export_and_checks_both(self):
        answers = iter([PASSWORD, PASSWORD])
        self.assertEqual(PASSWORD, backup.read_password({}, confirm=True, prompt=lambda text: next(answers), interactive=True))

        answers = iter([PASSWORD, "anders"])
        with self.assertRaisesRegex(BackupError, "nicht überein"):
            backup.read_password({}, confirm=True, prompt=lambda text: next(answers), interactive=True)

        with self.assertRaisesRegex(BackupError, "leer"):
            backup.read_password({}, prompt=lambda text: "", interactive=True)

    def test_without_terminal_and_without_source_there_is_no_password(self):
        with self.assertRaisesRegex(BackupError, backup.ENV_PASSWORD_FILE):
            backup.read_password({}, prompt=lambda text: PASSWORD, interactive=False)


class SecureUrlTest(unittest.TestCase):
    def test_https_and_this_machine_are_allowed(self):
        backup.require_secure_url(SECURE_URL)
        backup.require_secure_url(LOCAL_URL)
        backup.require_secure_url("http://localhost:8000/api")
        backup.require_secure_url("http://[::1]:8000/api")

    def test_plain_http_to_another_machine_is_refused(self):
        with self.assertRaisesRegex(BackupError, "HTTPS"):
            backup.require_secure_url(REMOTE_HTTP_URL)


class ArchiveTest(TempDirTest):
    def test_encrypted_entries_are_recognised(self):
        self.assertTrue(backup.is_encrypted_archive(write_zip(os.path.join(self.dir, "a.zip"), True)))
        self.assertFalse(backup.is_encrypted_archive(write_zip(os.path.join(self.dir, "b.zip"), False)))

    def test_a_file_that_is_no_zip_is_reported(self):
        path = os.path.join(self.dir, "kein.zip")
        write_bytes(path, b"kein zip")
        with self.assertRaisesRegex(BackupError, "ZIP"):
            backup.is_encrypted_archive(path)
        with self.assertRaisesRegex(BackupError, "ZIP"):
            backup.is_encrypted_archive(os.path.join(self.dir, "fehlt.zip"))


class DownloadTest(TempDirTest):
    def test_an_encrypted_backup_is_requested_with_header_and_stored_privately(self):
        client = FakeBackupClient()
        target = os.path.join(self.dir, "b.zip")

        self.assertEqual(target, backup.download_backup(client, target, full=True, password=PASSWORD))

        path, headers = client.downloads[0]
        self.assertEqual("/backup/full?encryption=aes-256", path)
        self.assertNotIn(PASSWORD, path)
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, headers)
        self.assertEqual(ZIP_BYTES, read_bytes(target))
        self.assertEqual(0o600, stat.S_IMODE(os.stat(target).st_mode))
        self.assertEqual(["b.zip"], os.listdir(self.dir))

    def test_an_unencrypted_backup_sends_no_password(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        backup.download_backup(client, os.path.join(self.dir, "b.zip"))
        self.assertEqual([("/backup", None)], client.downloads)

    def test_an_existing_file_is_kept_unless_overwrite_is_asked_for(self):
        target = os.path.join(self.dir, "b.zip")
        write_bytes(target, b"alt")
        with self.assertRaisesRegex(BackupError, "gibt es schon"):
            backup.download_backup(FakeBackupClient(), target, password=PASSWORD)
        self.assertEqual(b"alt", read_bytes(target))

        backup.download_backup(FakeBackupClient(), target, password=PASSWORD, overwrite=True)
        self.assertEqual(ZIP_BYTES, read_bytes(target))

    def test_a_password_is_never_sent_over_plain_http_to_another_machine(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        with self.assertRaisesRegex(BackupError, "HTTPS"):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"), password=PASSWORD)
        self.assertEqual([], client.downloads)

    def test_an_api_error_leaves_no_partial_file(self):
        client = FakeBackupClient(error=ApiError("GET", "/backup", 422, {"message": "x"}))
        with self.assertRaises(ApiError):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"), password=PASSWORD)
        self.assertEqual([], os.listdir(self.dir))


class RestoreTest(TempDirTest):
    def test_the_password_goes_in_the_header(self):
        client = FakeBackupClient()
        self.assertEqual("Backup importiert", backup.restore_backup(client, "a.zip", PASSWORD))
        self.assertEqual([("/backup", "backup", "a.zip", {backup.PASSWORD_HEADER: PASSWORD})], client.uploads)

    def test_without_password_no_header_is_sent_and_odd_answers_are_text(self):
        client = FakeBackupClient(REMOTE_HTTP_URL, response="ok")
        self.assertEqual("ok", backup.restore_backup(client, "a.zip"))
        self.assertIsNone(client.uploads[0][3])
        self.assertEqual("", backup.restore_backup(FakeBackupClient(response={}), "a.zip"))

    def test_a_password_is_never_sent_over_plain_http_to_another_machine(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        with self.assertRaisesRegex(BackupError, "HTTPS"):
            backup.restore_backup(client, "a.zip", PASSWORD)
        self.assertEqual([], client.uploads)


class FakeResponse(io.BytesIO):
    status = 200

    def __enter__(self):
        return self

    def __exit__(self, *args):
        return False


class StreamingClientTest(TempDirTest):
    def test_upload_file_streams_a_multipart_body_with_extra_headers(self):
        path = os.path.join(self.dir, "backup.zip")
        write_bytes(path, b"ZIPDATEN")
        seen = {}

        def opener(req, timeout):
            seen["request"] = req
            seen["body"] = b"".join(req.data)
            return FakeResponse(json.dumps({"message": "ok"}).encode())

        client = ApiClient(SECURE_URL, "t", opener=opener)
        self.assertEqual({"message": "ok"}, client.upload_file("/backup", "backup", path, {backup.PASSWORD_HEADER: PASSWORD}))

        req = seen["request"]
        self.assertEqual("POST", req.get_method())
        self.assertEqual(PASSWORD, req.headers["X-backup-password"])
        self.assertEqual("Bearer t", req.headers["Authorization"])
        self.assertEqual(str(len(seen["body"])), req.headers["Content-length"])
        self.assertIn(b'name="backup"; filename="backup.zip"', seen["body"])
        self.assertIn(b"Content-Type: application/zip", seen["body"])
        self.assertIn(b"ZIPDATEN", seen["body"])

    def test_download_copies_the_answer_into_the_file(self):
        seen = {}

        def opener(req, timeout):
            seen["request"] = req
            return FakeResponse(ZIP_BYTES)

        target = io.BytesIO()
        client = ApiClient(SECURE_URL, "t", opener=opener)
        client.download("/backup?encryption=aes-256", target, {backup.PASSWORD_HEADER: PASSWORD})

        self.assertEqual(ZIP_BYTES, target.getvalue())
        self.assertEqual(f"{SECURE_URL}/backup?encryption=aes-256", seen["request"].full_url)
        self.assertEqual(PASSWORD, seen["request"].headers["X-backup-password"])

    def test_download_errors_become_api_errors(self):
        body = json.dumps({"message": "x", "errors": {"password": ["zu kurz"]}}).encode()

        def opener(req, timeout):
            raise HTTPError(req.full_url, 422, "x", {}, io.BytesIO(body))

        with self.assertRaises(ApiError) as raised:
            ApiClient(SECURE_URL, opener=opener).download("/backup", io.BytesIO())
        self.assertEqual("password: zu kurz", raised.exception.summary())


class BackupCliTest(TempDirTest):
    def setUp(self):
        super().setUp()
        self.client = FakeBackupClient()
        self.lines = []
        self.environ = {"HV_API_TOKEN": "t", "HV_API_URL": SECURE_URL,
                        backup.ENV_PASSWORD_FILE: self.secret_file(PASSWORD)}

    def factory(self, url):
        self.client.base_url = url
        return self.client

    def export(self, *argv, **options):
        return export_main(list(argv), self.lines.append, self.environ, self.factory,
                           today=datetime.date(2030, 1, 2), **options)

    def test_a_directory_gets_the_dated_file_name(self):
        self.assertEqual(os.path.join(self.dir, "hausverwaltung-backup-2030-01-02.zip"),
                         target_path(self.dir, False, datetime.date(2030, 1, 2)))
        self.assertEqual(os.path.join(self.dir, "hausverwaltung-gesamtbackup-2030-01-02.zip"),
                         target_path(self.dir, True, datetime.date(2030, 1, 2)))
        self.assertEqual("x.zip", target_path("x.zip", True, datetime.date(2030, 1, 2)))

    def test_export_is_encrypted_by_default(self):
        self.assertEqual(0, self.export(self.dir, "--gesamt"))
        self.assertEqual("/backup/full?encryption=aes-256", self.client.downloads[0][0])
        self.assertTrue(os.path.isfile(os.path.join(self.dir, "hausverwaltung-gesamtbackup-2030-01-02.zip")))
        self.assertIn("Backup gespeichert", self.lines[-1])
        self.assertNotIn("unverschlüsselt", self.lines[-1])

    def test_export_without_encryption_needs_the_explicit_option(self):
        del self.environ[backup.ENV_PASSWORD_FILE]
        self.assertEqual(0, self.export(os.path.join(self.dir, "b.zip"), "--ohne-verschluesselung"))
        self.assertEqual([("/backup", None)], self.client.downloads)
        self.assertIn("unverschlüsselt", self.lines[-1])

    def test_export_asks_at_the_terminal_twice(self):
        del self.environ[backup.ENV_PASSWORD_FILE]
        answers = iter([PASSWORD, PASSWORD])
        self.assertEqual(0, self.export(self.dir, prompt=lambda text: next(answers), interactive=True))
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, self.client.downloads[0][1])

    def test_export_errors_are_reported(self):
        self.environ["HV_API_URL"] = REMOTE_HTTP_URL
        self.assertEqual(2, self.export(self.dir))
        self.assertIn("HTTPS", self.lines[-1])

        self.environ["HV_API_URL"] = SECURE_URL
        self.client.error = ApiError("GET", "/backup", 403, {"message": "verboten"})
        self.assertEqual(2, self.export(os.path.join(self.dir, "x.zip")))
        self.assertIn("Fehler der API", self.lines[-1])

        self.client.error = URLError("weg")
        self.assertEqual(2, self.export(os.path.join(self.dir, "y.zip")))
        self.assertIn("Keine Verbindung", self.lines[-1])

        self.assertEqual(2, export_main([self.dir], self.lines.append, {}, self.factory))
        self.assertIn("HV_API_TOKEN", self.lines[-1])

    def test_a_login_with_email_is_logged_out_afterwards(self):
        del self.environ["HV_API_TOKEN"]
        self.environ.update({"HV_API_EMAIL": "a@example.test", "HV_API_PASSWORD": "pw"})
        self.assertEqual(0, self.export(self.dir))
        self.assertTrue(self.client.logged_out)

    def test_import_asks_for_a_password_only_for_an_encrypted_archive(self):
        plain = write_zip(os.path.join(self.dir, "plain.zip"), False)
        encrypted = write_zip(os.path.join(self.dir, "enc.zip"), True)
        environ = {"HV_API_TOKEN": "t", "HV_API_URL": SECURE_URL}
        asked = []

        def prompt(text):
            asked.append(text)
            return PASSWORD

        self.assertEqual(0, import_main([plain], self.lines.append, environ, self.factory, prompt=prompt, interactive=True))
        self.assertEqual([], asked)
        self.assertIsNone(self.client.uploads[-1][3])

        self.assertEqual(0, import_main([encrypted], self.lines.append, environ, self.factory, prompt=prompt, interactive=True))
        self.assertEqual(1, len(asked))
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, self.client.uploads[-1][3])
        self.assertEqual("Backup importiert", self.lines[-1])

    def test_import_of_a_missing_file_is_reported(self):
        self.assertEqual(2, import_main([os.path.join(self.dir, "fehlt.zip")], self.lines.append, self.environ, self.factory))
        self.assertIn("nicht gefunden", self.lines[-1])
        self.assertEqual([], self.client.uploads)


if __name__ == "__main__":
    unittest.main()
