# KI-generiert
"""Backup herunterladen und einspielen: Passwortquellen, sichere Übertragung, Dateien."""

import contextlib
import datetime
import hashlib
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


RUN_ID = "a1b2c3d4-0000-4000-8000-000000000001"
NO_PAUSE = {"poll_seconds": 0, "sleep": lambda seconds: None}
NOT_FOUND = 404


class FakeBackupClient:
    """Steht für ApiClient: merkt sich Aufrufe und spielt einen Server mit Hintergrund-Läufen
    nach (``legacy`` einen älteren ohne). ``run_states`` sind die Zustände, die der Stand
    der Reihe nach meldet (danach der letzte); ``post_errors`` Fehler je Pfad-Anfang."""

    def __init__(self, base_url=SECURE_URL, error=None, response=None, legacy=False, run_states=None,
                 chunk_size=4, post_errors=None, chunk_errors=None):
        self.base_url = base_url
        self.error = error
        self.response = {"message": "Backup importiert"} if response is None else response
        self.legacy = legacy
        self.run_states = list(run_states or [backup.STATUS_DONE])
        self.chunk_size = chunk_size
        self.post_errors = post_errors or {}
        self.chunk_errors = list(chunk_errors or [])
        self.downloads = []
        self.uploads = []
        self.posts = []
        self.gets = []
        self.deletes = []
        self.chunks = []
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

    def post(self, path, body=None, headers=None):
        self.posts.append((path, body, headers))
        for prefix, errors in self.post_errors.items():
            if path.startswith(prefix) and errors:
                raise errors.pop(0)
        if self.legacy and (path.startswith(backup.EXPORTS_PATH) or path == backup.UPLOADS_PATH):
            raise ApiError("POST", path, NOT_FOUND, {"message": "Not Found"})
        return {"data": {"id": RUN_ID, "status": "queued", "chunk_size": self.chunk_size}}

    def get(self, path, params=None):
        self.gets.append(path)
        state = self.run_states.pop(0) if len(self.run_states) > 1 else self.run_states[0]
        message = "Ersetzt: 1" if state == backup.STATUS_DONE else "Platte voll"
        return {"data": {"id": RUN_ID, "status": state, "message": message}}

    def put_bytes(self, path, data, headers=None):
        self.chunks.append((path, data, headers))
        if self.chunk_errors:
            raise self.chunk_errors.pop(0)

    def delete(self, path):
        self.deletes.append(path)
        if self.error:
            raise self.error

    def login(self, email, password):
        return self

    def logout(self):
        self.logged_out = True


def instant(max_seconds=backup.DEFAULT_MAX_WAIT_SECONDS):
    """Warten ohne echte Pausen: jede Pause rückt die Uhr um eine Sekunde vor."""
    now = [0.0]

    def sleep(seconds):
        now[0] += 1

    return backup.Waiting(max_seconds, 0, sleep=sleep, clock=lambda: now[0])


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
    def test_an_encrypted_backup_is_started_waited_for_downloaded_and_removed_on_the_server(self):
        client = FakeBackupClient(run_states=["queued", "running", "done"])
        target = os.path.join(self.dir, "b.zip")

        self.assertEqual(target, backup.download_backup(client, target, full=True, password=PASSWORD, waiting=instant()))

        path, body, headers = client.posts[0]
        self.assertEqual("/backup/exports?encryption=aes-256", path)
        self.assertEqual({"full": True}, body)
        self.assertNotIn(PASSWORD, path)
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, headers)
        self.assertEqual(3, len(client.gets))
        self.assertEqual([(f"/backup/exports/{RUN_ID}/download", None)], client.downloads)
        self.assertEqual([f"/backup/exports/{RUN_ID}"], client.deletes)
        self.assertEqual(ZIP_BYTES, read_bytes(target))
        self.assertEqual(0o600, stat.S_IMODE(os.stat(target).st_mode))
        self.assertEqual(["b.zip"], os.listdir(self.dir))

    def test_an_older_server_gets_the_direct_download(self):
        client = FakeBackupClient(legacy=True)
        backup.download_backup(client, os.path.join(self.dir, "b.zip"), full=True, password=PASSWORD)
        self.assertEqual([("/backup/full?encryption=aes-256", {backup.PASSWORD_HEADER: PASSWORD})], client.downloads)
        self.assertEqual([], client.deletes)

    def test_an_unencrypted_backup_sends_no_password(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        backup.download_backup(client, os.path.join(self.dir, "b.zip"), waiting=instant())
        self.assertEqual([("/backup/exports", {"full": False}, None)], client.posts)

        legacy = FakeBackupClient(REMOTE_HTTP_URL, legacy=True)
        backup.download_backup(legacy, os.path.join(self.dir, "c.zip"))
        self.assertEqual([("/backup", None)], legacy.downloads)

    def test_an_existing_file_is_kept_unless_overwrite_is_asked_for(self):
        target = os.path.join(self.dir, "b.zip")
        write_bytes(target, b"alt")
        client = FakeBackupClient()
        with self.assertRaisesRegex(BackupError, "gibt es schon"):
            backup.download_backup(client, target, password=PASSWORD)
        self.assertEqual(b"alt", read_bytes(target))
        self.assertEqual([], client.posts, "nichts wird gestartet")

        backup.download_backup(FakeBackupClient(), target, password=PASSWORD, overwrite=True, waiting=instant())
        self.assertEqual(ZIP_BYTES, read_bytes(target))

    def test_a_password_is_never_sent_over_plain_http_to_another_machine(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        with self.assertRaisesRegex(BackupError, "HTTPS"):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"), password=PASSWORD)
        self.assertEqual([], client.downloads)
        self.assertEqual([], client.posts)

    def test_an_api_error_leaves_no_partial_file(self):
        client = FakeBackupClient(error=ApiError("GET", "/backup", 422, {"message": "x"}))
        with self.assertRaises(ApiError):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"), password=PASSWORD, waiting=instant())
        self.assertEqual([], os.listdir(self.dir))

    def test_other_errors_when_starting_are_reported(self):
        busy = ApiError("POST", "/backup/exports", 409, {"message": "läuft"})
        client = FakeBackupClient(post_errors={"/backup/exports": [busy]})
        with self.assertRaises(ApiError):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"))
        self.assertEqual([], client.downloads)

    def test_a_failed_or_slow_backup_is_reported(self):
        failed = FakeBackupClient(run_states=["running", "failed"])
        with self.assertRaisesRegex(BackupError, "fehlgeschlagen: Platte voll"):
            backup.download_backup(failed, os.path.join(self.dir, "b.zip"), waiting=instant())

        slow = FakeBackupClient(run_states=["running"])
        with self.assertRaisesRegex(BackupError, "nach 5 Sekunden nicht fertig"):
            backup.download_backup(slow, os.path.join(self.dir, "c.zip"), waiting=instant(5))
        self.assertEqual(6, len(slow.gets))
        self.assertEqual([], os.listdir(self.dir))

    def test_a_failing_cleanup_on_the_server_is_ignored(self):
        client = FakeBackupClient()
        client.delete = lambda path: (_ for _ in ()).throw(URLError("weg"))
        self.assertTrue(os.path.isfile(backup.download_backup(client, os.path.join(self.dir, "b.zip"), waiting=instant())))

    def test_an_answer_without_run_is_reported(self):
        client = FakeBackupClient()
        client.post = lambda path, body=None, headers=None: {"data": {}}
        with self.assertRaisesRegex(BackupError, "keinen Backup-Lauf"):
            backup.download_backup(client, os.path.join(self.dir, "b.zip"))


class RestoreTest(TempDirTest):
    def setUp(self):
        super().setUp()
        self.archive = os.path.join(self.dir, "a.zip")
        write_bytes(self.archive, b"0123456789")

    def test_the_archive_is_uploaded_in_chunks_with_checksums(self):
        client = FakeBackupClient(run_states=["queued", "done"])

        message = backup.restore_backup(client, self.archive, PASSWORD, mode=backup.MODE_REPLACE, waiting=instant())

        self.assertEqual("Ersetzt: 1", message)
        self.assertEqual(("/backup/uploads", {"size": 10}, None), client.posts[0])
        self.assertEqual([f"/backup/uploads/{RUN_ID}/chunks/{index}" for index in range(3)],
                         [chunk[0] for chunk in client.chunks])
        self.assertEqual([b"0123", b"4567", b"89"], [chunk[1] for chunk in client.chunks])
        self.assertEqual(hashlib.sha256(b"0123").hexdigest(), client.chunks[0][2][backup.CHUNK_HASH_HEADER])
        path, body, headers = client.posts[1]
        self.assertEqual(f"/backup/uploads/{RUN_ID}/complete", path)
        self.assertEqual({"mode": "replace", "confirm_duplicate": False}, body)
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, headers)
        self.assertEqual([], client.deletes)

    def test_a_chunk_is_sent_again_after_a_network_or_server_error(self):
        client = FakeBackupClient(chunk_errors=[URLError("kurz weg"), ApiError("PUT", "/x", 502, "Bad Gateway")])

        backup.restore_backup(client, self.archive, waiting=instant())

        self.assertEqual([0, 0, 0, 1, 2], [int(chunk[0].rsplit("/", 1)[1]) for chunk in client.chunks])

    def test_a_chunk_that_keeps_failing_ends_the_upload_and_removes_it(self):
        client = FakeBackupClient(chunk_errors=[URLError("weg")] * backup.CHUNK_ATTEMPTS)
        with self.assertRaises(URLError):
            backup.restore_backup(client, self.archive, waiting=instant())
        self.assertEqual([f"/backup/uploads/{RUN_ID}"], client.deletes)

        rejected = FakeBackupClient(chunk_errors=[ApiError("PUT", "/x", 422, {"message": "Prüfsumme"}),
                                                  ApiError("PUT", "/x", 500, "")])
        with self.assertRaises(ApiError):
            backup.restore_backup(rejected, self.archive, waiting=instant())
        self.assertEqual(1, len(rejected.chunks), "ein abgelehnter Teil wird nicht wiederholt")

        server = FakeBackupClient(chunk_errors=[ApiError("PUT", "/x", 500, "")] * backup.CHUNK_ATTEMPTS)
        with self.assertRaises(ApiError):
            backup.restore_backup(server, self.archive, waiting=instant())
        self.assertEqual(backup.CHUNK_ATTEMPTS, len(server.chunks))

    def test_a_duplicate_is_only_added_again_after_confirmation(self):
        duplicate = ApiError("POST", "/c", 409, {"message": "Schon hinzugefügt", "reason": "duplicate"})
        asked = []
        client = FakeBackupClient(post_errors={f"/backup/uploads/{RUN_ID}/complete": [duplicate]})

        backup.restore_backup(client, self.archive, ask_duplicate=lambda message: asked.append(message) or True,
                              waiting=instant())

        self.assertEqual(["Schon hinzugefügt"], asked)
        self.assertEqual({"mode": "merge", "confirm_duplicate": True}, client.posts[-1][1])

        declined = FakeBackupClient(post_errors={f"/backup/uploads/{RUN_ID}/complete": [duplicate]})
        with self.assertRaisesRegex(BackupError, "--erneut"):
            backup.restore_backup(declined, self.archive, ask_duplicate=lambda message: False)
        self.assertEqual([f"/backup/uploads/{RUN_ID}"], declined.deletes)

        without_question = FakeBackupClient(post_errors={f"/backup/uploads/{RUN_ID}/complete": [duplicate]})
        with self.assertRaisesRegex(BackupError, "Schon hinzugefügt"):
            backup.restore_backup(without_question, self.archive)

        confirmed = FakeBackupClient()
        backup.restore_backup(confirmed, self.archive, confirm_duplicate=True, waiting=instant())
        self.assertEqual({"mode": "merge", "confirm_duplicate": True}, confirmed.posts[-1][1])

    def test_other_errors_at_completion_are_passed_on(self):
        busy = ApiError("POST", "/c", 409, {"message": "Läuft schon", "reason": "busy"})
        client = FakeBackupClient(post_errors={f"/backup/uploads/{RUN_ID}/complete": [busy]})
        with self.assertRaises(ApiError):
            backup.restore_backup(client, self.archive, ask_duplicate=lambda message: True)

        text = ApiError("POST", "/c", 409, "Conflict")
        plain = FakeBackupClient(post_errors={f"/backup/uploads/{RUN_ID}/complete": [text]})
        with self.assertRaises(ApiError):
            backup.restore_backup(plain, self.archive, ask_duplicate=lambda message: True)

    def test_a_failed_import_is_reported(self):
        client = FakeBackupClient(run_states=["running", "failed"])
        with self.assertRaisesRegex(BackupError, "Platte voll"):
            backup.restore_backup(client, self.archive, waiting=instant())

    def test_errors_when_starting_and_missing_chunk_sizes(self):
        too_large = ApiError("POST", "/backup/uploads", 413, {"message": "zu groß"})
        client = FakeBackupClient(post_errors={"/backup/uploads": [too_large]})
        with self.assertRaises(ApiError):
            backup.restore_backup(client, self.archive)

        no_size = FakeBackupClient(chunk_size=0)
        with self.assertRaisesRegex(BackupError, "Größe"):
            backup.restore_backup(no_size, self.archive)
        self.assertEqual([f"/backup/uploads/{RUN_ID}"], no_size.deletes)

    def test_an_older_server_gets_the_whole_file_but_cannot_replace(self):
        client = FakeBackupClient(legacy=True)
        self.assertEqual("Backup importiert", backup.restore_backup(client, self.archive, PASSWORD))
        self.assertEqual([("/backup", "backup", self.archive, {backup.PASSWORD_HEADER: PASSWORD})], client.uploads)

        odd = FakeBackupClient(REMOTE_HTTP_URL, legacy=True, response="ok")
        self.assertEqual("ok", backup.restore_backup(odd, self.archive))
        self.assertIsNone(odd.uploads[0][3])
        self.assertEqual("", backup.restore_backup(FakeBackupClient(legacy=True, response={}), self.archive))

        with self.assertRaisesRegex(BackupError, "nur hinzufügen"):
            backup.restore_backup(FakeBackupClient(legacy=True), self.archive, mode=backup.MODE_REPLACE)

    def test_a_password_is_never_sent_over_plain_http_to_another_machine(self):
        client = FakeBackupClient(REMOTE_HTTP_URL)
        with self.assertRaisesRegex(BackupError, "HTTPS"):
            backup.restore_backup(client, self.archive, PASSWORD)
        self.assertEqual([], client.uploads)
        self.assertEqual([], client.posts)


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

    def test_put_bytes_sends_raw_data_with_its_headers(self):
        seen = {}

        def opener(req, timeout):
            seen["request"] = req
            return FakeResponse(json.dumps({"data": {"id": RUN_ID}}).encode())

        client = ApiClient(SECURE_URL, "t", opener=opener)
        answer = client.put_bytes("/backup/uploads/x/chunks/0", b"TEIL", {"X-Chunk-Sha256": "ab"})
        self.assertEqual({"data": {"id": RUN_ID}}, answer)

        req = seen["request"]
        self.assertEqual("PUT", req.get_method())
        self.assertEqual(b"TEIL", req.data)
        self.assertEqual("application/octet-stream", req.headers["Content-type"])
        self.assertEqual("ab", req.headers["X-chunk-sha256"])

    def test_post_can_add_headers(self):
        seen = {}

        def opener(req, timeout):
            seen["request"] = req
            return FakeResponse(b"")

        ApiClient(SECURE_URL, "t", opener=opener).post("/backup/exports", {"full": True}, {backup.PASSWORD_HEADER: PASSWORD})

        self.assertEqual(PASSWORD, seen["request"].headers["X-backup-password"])
        self.assertEqual(b'{"full": true}', seen["request"].data)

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
        options.setdefault("waiting_options", NO_PAUSE)
        return export_main(list(argv), self.lines.append, self.environ, self.factory,
                           today=datetime.date(2030, 1, 2), **options)

    def restore(self, *argv, **options):
        options.setdefault("waiting_options", NO_PAUSE)
        return import_main(list(argv), self.lines.append, self.environ, self.factory, **options)

    def test_a_directory_gets_the_dated_file_name(self):
        self.assertEqual(os.path.join(self.dir, "hausverwaltung-backup-2030-01-02.zip"),
                         target_path(self.dir, False, datetime.date(2030, 1, 2)))
        self.assertEqual(os.path.join(self.dir, "hausverwaltung-gesamtbackup-2030-01-02.zip"),
                         target_path(self.dir, True, datetime.date(2030, 1, 2)))
        self.assertEqual("x.zip", target_path("x.zip", True, datetime.date(2030, 1, 2)))

    def test_export_is_encrypted_by_default(self):
        self.assertEqual(0, self.export(self.dir, "--gesamt"))
        self.assertEqual(("/backup/exports?encryption=aes-256", {"full": True}), self.client.posts[0][:2])
        self.assertTrue(os.path.isfile(os.path.join(self.dir, "hausverwaltung-gesamtbackup-2030-01-02.zip")))
        self.assertIn("Backup gespeichert", self.lines[-1])
        self.assertNotIn("unverschlüsselt", self.lines[-1])

    def test_export_without_encryption_needs_the_explicit_option(self):
        del self.environ[backup.ENV_PASSWORD_FILE]
        self.assertEqual(0, self.export(os.path.join(self.dir, "b.zip"), "--ohne-verschluesselung"))
        self.assertEqual([("/backup/exports", {"full": False}, None)], self.client.posts)
        self.assertIn("unverschlüsselt", self.lines[-1])

    def test_export_asks_at_the_terminal_twice(self):
        del self.environ[backup.ENV_PASSWORD_FILE]
        answers = iter([PASSWORD, PASSWORD])
        self.assertEqual(0, self.export(self.dir, prompt=lambda text: next(answers), interactive=True))
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, self.client.posts[0][2])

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

        self.environ = environ
        self.assertEqual(0, self.restore(plain, prompt=prompt, interactive=True))
        self.assertEqual([], asked)
        self.assertIsNone(self.client.posts[-1][2])

        self.assertEqual(0, self.restore(encrypted, prompt=prompt, interactive=True))
        self.assertEqual(1, len(asked))
        self.assertEqual({backup.PASSWORD_HEADER: PASSWORD}, self.client.posts[-1][2])
        self.assertEqual("Ersetzt: 1", self.lines[-1])

    def test_replace_asks_first_unless_yes_is_given(self):
        archive = write_zip(os.path.join(self.dir, "plain.zip"), False)
        answers = []

        self.assertEqual(2, self.restore(archive, "--ersetzen", interactive=True, ask=lambda text: answers.append(text) or "n"))
        self.assertIn("Abgebrochen", self.lines[-1])
        self.assertEqual([], self.client.posts)

        self.assertEqual(2, self.restore(archive, "--ersetzen", interactive=False))
        self.assertIn("--ja", self.lines[-1])

        self.assertEqual(0, self.restore(archive, "--ersetzen", interactive=True, ask=lambda text: "Ja"))
        self.assertEqual({"mode": "replace", "confirm_duplicate": False}, self.client.posts[-1][1])

        self.assertEqual(0, self.restore(archive, "--ersetzen", "--ja", "--erneut", interactive=False))
        self.assertEqual({"mode": "replace", "confirm_duplicate": True}, self.client.posts[-1][1])
        self.assertEqual(1, len(answers))

    def test_a_duplicate_is_asked_about_at_the_terminal(self):
        archive = write_zip(os.path.join(self.dir, "plain.zip"), False)
        duplicate = ApiError("POST", "/c", 409, {"message": "Schon hinzugefügt.", "reason": "duplicate"})
        self.client.post_errors = {f"/backup/uploads/{RUN_ID}/complete": [duplicate]}
        questions = []

        self.assertEqual(0, self.restore(archive, interactive=True, ask=lambda text: questions.append(text) or "j"))

        self.assertEqual(["Schon hinzugefügt. Trotzdem hinzufügen? [j/N] "], questions)
        self.assertEqual({"mode": "merge", "confirm_duplicate": True}, self.client.posts[-1][1])

    def test_the_maximum_wait_must_be_a_positive_number(self):
        for value in ("0", "viel"):
            with self.assertRaises(SystemExit):
                with contextlib.redirect_stderr(io.StringIO()):
                    self.export(self.dir, "--max-zeit", value)

    def test_the_maximum_wait_is_used(self):
        self.client.run_states = ["running"]
        now = [0.0]
        clock = {"poll_seconds": 1, "sleep": lambda seconds: now.__setitem__(0, now[0] + seconds), "clock": lambda: now[0]}
        self.assertEqual(2, self.export(self.dir, "--max-zeit", "2", waiting_options=clock))
        self.assertIn("nach 2 Sekunden", self.lines[-1])

    def test_import_of_a_missing_file_is_reported(self):
        self.assertEqual(2, self.restore(os.path.join(self.dir, "fehlt.zip")))
        self.assertIn("nicht gefunden", self.lines[-1])
        self.assertEqual([], self.client.uploads)


if __name__ == "__main__":
    unittest.main()
