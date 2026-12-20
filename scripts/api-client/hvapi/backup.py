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
"""

import getpass
import os
import shlex
import subprocess
import zipfile
from urllib import parse

from .client import with_query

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


def download_backup(client, target: str, full: bool = False, password: str | None = None,
                    overwrite: bool = False) -> str:
    """Lädt das eigene (oder mit ``full`` das Gesamt-)Backup nach ``target``.

    Mit ``password`` ist es verschlüsselt. Die Datei bekommt die Rechte 0600 und
    erscheint erst vollständig unter ihrem Namen. Liefert den Pfad.
    """
    if os.path.exists(target) and not overwrite:
        raise BackupError(f"Die Datei gibt es schon: {target}")
    headers = None
    params = None
    if password is not None:
        require_secure_url(client.base_url)
        headers = {PASSWORD_HEADER: password}
        params = {"encryption": ENCRYPTION}
    part = f"{target}.{os.getpid()}{PART_SUFFIX}"
    descriptor = os.open(part, os.O_WRONLY | os.O_CREAT | os.O_EXCL, PRIVATE_FILE_MODE)
    try:
        with os.fdopen(descriptor, "wb") as handle:
            client.download(with_query(FULL_EXPORT_PATH if full else EXPORT_PATH, params), handle, headers)
        os.replace(part, target)
    finally:
        if os.path.exists(part):
            os.remove(part)
    return target


def restore_backup(client, archive: str, password: str | None = None) -> str:
    """Spielt ein Backup-ZIP ein; ein verschlüsseltes braucht ``password``. Liefert die Meldung."""
    headers = None
    if password is not None:
        require_secure_url(client.base_url)
        headers = {PASSWORD_HEADER: password}
    response = client.upload_file(IMPORT_PATH, IMPORT_FIELD, archive, headers)
    return response.get("message", "") if isinstance(response, dict) else str(response or "")
