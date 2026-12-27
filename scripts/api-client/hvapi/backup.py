"""Backup über die REST-API herunterladen und einspielen, verschlüsselt mit AES-256.

Das Passwort kommt nie aus der Kommandozeile (sie steht in ``ps`` und in der
Shell-History) und nie aus der Adresse (sie landet in Protokollen), sondern in dieser
Reihenfolge aus:

1. ``HV_BACKUP_PASSWORD_FILE``: Datei, die nur ihrem Besitzer gehört (chmod 600);
2. ``$CREDENTIALS_DIRECTORY/hv-backup-password`` (systemd ``LoadCredential=``);
3. ``HV_BACKUP_PASSWORD_COMMAND``: Befehl, der das Passwort ausgibt, z. B.
   ``pass show hausverwaltung/backup`` – ohne Shell ausgeführt;
4. Eingabe am Terminal (verdeckt).

Zur API geht es im Header ``X-Backup-Password`` und nur über HTTPS oder an diesen
Rechner (localhost).

Große Backups (Konzept.md "### Große Backups und Wiederherstellen"): Der Export läuft
auf dem Server im Hintergrund; der Client wartet, lädt das fertige ZIP herunter und
löscht es danach auf dem Server. Ein Import lädt das ZIP in Teilen mit Prüfsumme hoch
(ohne es in den Speicher zu lesen) und wartet auf das Ergebnis. Ein älterer Server ohne
diese Endpunkte (404/405) bekommt wie früher eine einzige Anfrage.
"""

import getpass
import hashlib
import os
import shlex
import subprocess
import time
import zipfile
from urllib import parse
from urllib.error import URLError

from .client import ApiError, with_query

ENCRYPTION = "aes-256"
PASSWORD_HEADER = "X-Backup-Password"
EXPORT_PATH = "/backup"
FULL_EXPORT_PATH = "/backup/full"
IMPORT_PATH = "/backup"
IMPORT_FIELD = "backup"

ENV_PASSWORD_FILE = "HV_BACKUP_PASSWORD_FILE"
ENV_PASSWORD_COMMAND = "HV_BACKUP_PASSWORD_COMMAND"
ENV_CREDENTIALS_DIRECTORY = "CREDENTIALS_DIRECTORY"
CREDENTIAL_NAME = "hv-backup-password"

# Rechte, die außer dem Besitzer niemand haben darf (Gruppe und andere).
FOREIGN_PERMISSIONS = 0o077
PRIVATE_FILE_MODE = 0o600
COMMAND_TIMEOUT = 60
LOOPBACK_HOSTS = ("localhost", "127.0.0.1", "::1")
SECURE_SCHEME = "https"
# Bit 0 der Flags eines ZIP-Eintrags: verschlüsselt.
ZIP_ENCRYPTED_FLAG = 0x1
PART_SUFFIX = ".part"

# Hintergrund-Läufe (resources/api/openapi.yaml, Abschnitt Backup)
EXPORTS_PATH = "/backup/exports"
EXPORT_PATH_OF_RUN = "/backup/exports/{id}"
DOWNLOAD_PATH = "/backup/exports/{id}/download"
RUN_PATH = "/backup/runs/{id}"
UPLOADS_PATH = "/backup/uploads"
UPLOAD_PATH_OF_RUN = "/backup/uploads/{id}"
CHUNK_PATH = "/backup/uploads/{id}/chunks/{index}"
COMPLETE_PATH = "/backup/uploads/{id}/complete"
CHUNK_HASH_HEADER = "X-Chunk-Sha256"
# Antworten eines Servers, der keine Hintergrund-Läufe kennt
LEGACY_STATUSES = (404, 405)
STATUS_DONE = "done"
STATUS_FAILED = "failed"
MODE_MERGE = "merge"
MODE_REPLACE = "replace"
REASON_DUPLICATE = "duplicate"
STATUS_CONFLICT = 409
FIRST_SERVER_ERROR = 500
# Wie oft ein Teil höchstens gesendet wird (Netzfehler, Fehler des Servers)
CHUNK_ATTEMPTS = 3
DEFAULT_POLL_SECONDS = 3
# Wie BACKUP_MAX_RUNTIME der Anwendung
DEFAULT_MAX_WAIT_SECONDS = 21600


class BackupError(Exception):
    """Unbrauchbares Passwort, unsichere Verbindung oder unlesbare Datei."""


def read_password(environ, confirm: bool = False, prompt=getpass.getpass, run=subprocess.run,
                  interactive=None) -> str:
    """Backup-Passwort aus der ersten verfügbaren Quelle (siehe Modulbeschreibung).

    ``confirm`` lässt eine Eingabe am Terminal wiederholen (beim Export).
    """
    if environ.get(ENV_PASSWORD_FILE):
        return password_from_file(environ[ENV_PASSWORD_FILE])
    credential = os.path.join(environ.get(ENV_CREDENTIALS_DIRECTORY, ""), CREDENTIAL_NAME)
    if environ.get(ENV_CREDENTIALS_DIRECTORY) and os.path.isfile(credential):
        # systemd schützt das Credential selbst (gehört root, Lesezugriff per ACL).
        return password_from_file(credential, check_permissions=False)
    if environ.get(ENV_PASSWORD_COMMAND):
        return password_from_command(environ[ENV_PASSWORD_COMMAND], run)
    is_terminal = interactive if interactive is not None else os.isatty(0)
    if not is_terminal:
        raise BackupError(f"Kein Backup-Passwort: {ENV_PASSWORD_FILE} oder {ENV_PASSWORD_COMMAND} setzen.")
    return password_from_prompt(prompt, confirm)


def password_from_file(path: str, check_permissions: bool = True) -> str:
    """Passwort aus einer Datei, die nur ihrem Besitzer gehört und nur ihm zugänglich ist."""
    try:
        status = os.stat(path)
        if check_permissions:
            check_private(path, status)
        with open(path, encoding="utf-8") as handle:
            return non_empty(strip_line_end(handle.read()), path)
    except OSError as read_error:
        raise BackupError(f"Passwortdatei nicht lesbar: {path} ({read_error.strerror})") from read_error


def check_private(path: str, status: os.stat_result) -> None:
    if status.st_mode & FOREIGN_PERMISSIONS:
        raise BackupError(f"Passwortdatei ist für andere zugänglich, bitte: chmod 600 {path}")
    if hasattr(os, "getuid") and status.st_uid != os.getuid():
        raise BackupError(f"Passwortdatei gehört einem anderen Benutzer: {path}")


def password_from_command(command: str, run=subprocess.run) -> str:
    """Passwort aus der Ausgabe eines Befehls (ohne Shell, die Ausgabe wird nie angezeigt)."""
    arguments = shlex.split(command)
    if not arguments:
        raise BackupError(f"{ENV_PASSWORD_COMMAND} ist leer.")
    try:
        result = run(arguments, capture_output=True, text=True, timeout=COMMAND_TIMEOUT, check=False)
    except (OSError, subprocess.TimeoutExpired) as run_error:
        raise BackupError(f"Passwort-Befehl {arguments[0]} nicht ausführbar: {run_error}") from run_error
    if result.returncode != 0:
        raise BackupError(f"Passwort-Befehl {arguments[0]} endete mit Code {result.returncode}.")
    return non_empty(strip_line_end(result.stdout), arguments[0])


def password_from_prompt(prompt, confirm: bool) -> str:
    password = prompt("Backup-Passwort: ")
    if confirm and prompt("Backup-Passwort wiederholen: ") != password:
        raise BackupError("Die beiden Passwörter stimmen nicht überein.")
    return non_empty(password, "Eingabe")


def strip_line_end(text: str) -> str:
    """Entfernt genau einen Zeilenumbruch am Ende (echo, Editor), sonst nichts."""
    for ending in ("\r\n", "\n"):
        if text.endswith(ending):
            return text[: -len(ending)]
    return text


def non_empty(password: str, source: str) -> str:
    if not password:
        raise BackupError(f"Das Backup-Passwort aus {source} ist leer.")
    return password


def require_secure_url(base_url: str) -> None:
    """Ein Passwort geht nur über HTTPS oder an diesen Rechner."""
    parts = parse.urlsplit(base_url)
    if parts.scheme == SECURE_SCHEME or (parts.hostname or "") in LOOPBACK_HOSTS:
        return
    raise BackupError(f"Das Backup-Passwort wird nur über HTTPS gesendet, nicht an {parts.scheme}://{parts.hostname}.")


def is_encrypted_archive(path: str) -> bool:
    """Ob ein Eintrag des ZIPs verschlüsselt ist."""
    try:
        with zipfile.ZipFile(path) as archive:
            return any(info.flag_bits & ZIP_ENCRYPTED_FLAG for info in archive.infolist())
    except (OSError, zipfile.BadZipFile) as zip_error:
        raise BackupError(f"Keine lesbare ZIP-Datei: {path}") from zip_error


class Waiting:
    """Wie lange und wie oft auf einen Lauf gewartet wird (austauschbar für Tests)."""

    def __init__(self, max_seconds: int = DEFAULT_MAX_WAIT_SECONDS, poll_seconds: float = DEFAULT_POLL_SECONDS,
                 sleep=time.sleep, clock=time.monotonic):
        self.max_seconds = max_seconds
        self.poll_seconds = poll_seconds
        self.sleep = sleep
        self.clock = clock


def password_headers(client, password: str | None) -> dict | None:
    """Header mit dem Passwort – nur über HTTPS oder an diesen Rechner."""
    if password is None:
        return None
    require_secure_url(client.base_url)
    return {PASSWORD_HEADER: password}


def run_data(response) -> dict:
    data = response.get("data") if isinstance(response, dict) else None
    if not isinstance(data, dict) or not data.get("id"):
        raise BackupError("Die API nennt keinen Backup-Lauf.")
    return data


def wait_for_run(client, run_id: str, waiting: Waiting | None = None) -> dict:
    """Fragt den Stand ab, bis der Lauf fertig ist; ein Fehler oder Zeitablauf bricht ab."""
    waiting = waiting or Waiting()
    deadline = waiting.clock() + waiting.max_seconds
    while True:
        run = run_data(client.get(RUN_PATH.format(id=run_id)))
        if run.get("status") == STATUS_DONE:
            return run
        if run.get("status") == STATUS_FAILED:
            raise BackupError(f"Backup fehlgeschlagen: {run.get('message') or 'ohne Meldung'}")
        if waiting.clock() >= deadline:
            raise BackupError(f"Zeitüberschreitung: Das Backup ist nach {waiting.max_seconds} Sekunden nicht fertig "
                              "(läuft der Backup-Worker?).")
        waiting.sleep(waiting.poll_seconds)


def private_file(target: str, overwrite: bool, write) -> str:
    """Schreibt mit ``write(handle)`` nach ``target`` (Rechte 0600); die Datei erscheint
    erst vollständig unter ihrem Namen."""
    if os.path.exists(target) and not overwrite:
        raise BackupError(f"Die Datei gibt es schon: {target}")
    part = f"{target}.{os.getpid()}{PART_SUFFIX}"
    descriptor = os.open(part, os.O_WRONLY | os.O_CREAT | os.O_EXCL, PRIVATE_FILE_MODE)
    try:
        with os.fdopen(descriptor, "wb") as handle:
            write(handle)
        os.replace(part, target)
    finally:
        if os.path.exists(part):
            os.remove(part)
    return target


def start_export(client, full: bool, password: str | None) -> dict | None:
    """Startet den Export auf dem Server; None, wenn der Server das nicht kennt."""
    params = {"encryption": ENCRYPTION} if password is not None else None
    try:
        response = client.post(with_query(EXPORTS_PATH, params), {"full": full}, password_headers(client, password))
    except ApiError as api_error:
        if api_error.status in LEGACY_STATUSES:
            return None
        raise
    return run_data(response)


def download_backup(client, target: str, full: bool = False, password: str | None = None,
                    overwrite: bool = False, waiting: Waiting | None = None) -> str:
    """Lädt das eigene (oder mit ``full`` das Gesamt-)Backup nach ``target``.

    Mit ``password`` ist es verschlüsselt. Die Datei bekommt die Rechte 0600 und
    erscheint erst vollständig unter ihrem Namen. Liefert den Pfad.
    """
    if os.path.exists(target) and not overwrite:
        raise BackupError(f"Die Datei gibt es schon: {target}")
    headers = password_headers(client, password)
    run = start_export(client, full, password)
    if run is None:
        params = {"encryption": ENCRYPTION} if password is not None else None
        path = with_query(FULL_EXPORT_PATH if full else EXPORT_PATH, params)
        return private_file(target, overwrite, lambda handle: client.download(path, handle, headers))
    wait_for_run(client, run["id"], waiting)
    private_file(target, overwrite, lambda handle: client.download(DOWNLOAD_PATH.format(id=run["id"]), handle))
    discard(client, EXPORT_PATH_OF_RUN.format(id=run["id"]))
    return target


def discard(client, path: str) -> None:
    """Entfernt einen Lauf auf dem Server; ein Fehler dabei ändert am Ergebnis nichts
    (die Anwendung räumt nach ihrer Frist selbst auf)."""
    try:
        client.delete(path)
    except (ApiError, URLError):
        pass


def send_chunk(client, run_id: str, index: int, chunk: bytes) -> None:
    """Sendet einen Teil; nach einem Netz- oder Serverfehler noch einmal (der Server nimmt
    den zuletzt angenommenen Teil auch doppelt an)."""
    headers = {CHUNK_HASH_HEADER: hashlib.sha256(chunk).hexdigest()}
    for attempt in range(1, CHUNK_ATTEMPTS + 1):
        try:
            client.put_bytes(CHUNK_PATH.format(id=run_id, index=index), chunk, headers)
            return
        except ApiError as api_error:
            if api_error.status < FIRST_SERVER_ERROR or attempt == CHUNK_ATTEMPTS:
                raise
        except URLError:
            if attempt == CHUNK_ATTEMPTS:
                raise


def upload_chunks(client, archive: str, run: dict) -> None:
    chunk_size = int(run.get("chunk_size") or 0)
    if chunk_size <= 0:
        raise BackupError("Die API nennt keine Größe für die Upload-Teile.")
    with open(archive, "rb") as handle:
        index = 0
        while chunk := handle.read(chunk_size):
            send_chunk(client, run["id"], index, chunk)
            index += 1


def complete_upload(client, run_id: str, mode: str, headers: dict | None, confirm_duplicate: bool, ask_duplicate) -> dict:
    """Schließt den Upload ab; ein zweites Hinzufügen desselben Backups nur mit Bestätigung."""
    path = COMPLETE_PATH.format(id=run_id)
    try:
        return run_data(client.post(path, {"mode": mode, "confirm_duplicate": confirm_duplicate}, headers))
    except ApiError as api_error:
        reason = api_error.body.get("reason") if isinstance(api_error.body, dict) else None
        if api_error.status != STATUS_CONFLICT or reason != REASON_DUPLICATE or confirm_duplicate:
            raise
        if ask_duplicate is None or not ask_duplicate(api_error.summary()):
            raise BackupError(f"{api_error.summary()} (--erneut fügt es trotzdem hinzu)") from api_error
    return run_data(client.post(path, {"mode": mode, "confirm_duplicate": True}, headers))


def restore_backup(client, archive: str, password: str | None = None, mode: str = MODE_MERGE,
                   confirm_duplicate: bool = False, ask_duplicate=None, waiting: Waiting | None = None) -> str:
    """Spielt ein Backup-ZIP ein (``mode`` merge = hinzufügen, replace = ersetzen); ein
    verschlüsseltes braucht ``password``. Liefert die Meldung des Servers."""
    headers = password_headers(client, password)
    try:
        run = run_data(client.post(UPLOADS_PATH, {"size": os.path.getsize(archive)}))
    except ApiError as api_error:
        if api_error.status not in LEGACY_STATUSES:
            raise
        if mode != MODE_MERGE:
            raise BackupError("Dieser Server kann ein Backup nur hinzufügen, nicht ersetzen.") from api_error
        response = client.upload_file(IMPORT_PATH, IMPORT_FIELD, archive, headers)
        return response.get("message", "") if isinstance(response, dict) else str(response or "")
    try:
        upload_chunks(client, archive, run)
        complete_upload(client, run["id"], mode, headers, confirm_duplicate, ask_duplicate)
    except BaseException:
        discard(client, UPLOAD_PATH_OF_RUN.format(id=run["id"]))
        raise
    return wait_for_run(client, run["id"], waiting).get("message") or ""
