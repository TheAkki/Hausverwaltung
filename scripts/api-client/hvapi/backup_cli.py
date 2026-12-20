"""Kommandozeile für ``backup_erstellen.py`` und ``backup_einspielen.py``.

Zugang wie beim Import (``HV_API_URL``, ``HV_API_TOKEN`` oder ``HV_API_EMAIL`` und
``HV_API_PASSWORD``), das Backup-Passwort aus den Quellen in :mod:`hvapi.backup`.
"""

import argparse
import datetime
import os
from urllib.error import URLError

from .backup import BackupError, download_backup, is_encrypted_archive, read_password, restore_backup
from .cli import DEFAULT_URL, ENV_URL, EXIT_ERROR, EXIT_OK, SetupError, connect
from .client import ApiClient, ApiError

FILE_NAME = "hausverwaltung-backup-{date}.zip"
FULL_FILE_NAME = "hausverwaltung-gesamtbackup-{date}.zip"


def export_arguments(argv):
    parser = argparse.ArgumentParser(description="Backup über die API herunterladen (verschlüsselt mit AES-256)")
    parser.add_argument("ziel", nargs="?", default=".", help="Datei oder Verzeichnis (Standard: aktuelles Verzeichnis)")
    parser.add_argument("--gesamt", action="store_true", help="Gesamt-Backup aller Benutzer (nur Administrator)")
    parser.add_argument("--ohne-verschluesselung", action="store_true", help="unverschlüsselt speichern (nicht empfohlen)")
    parser.add_argument("--ueberschreiben", action="store_true", help="eine vorhandene Datei ersetzen")
    parser.add_argument("--url", help=f"Adresse der API (sonst {ENV_URL} oder {DEFAULT_URL})")
    return parser.parse_args(argv)


def import_arguments(argv):
    parser = argparse.ArgumentParser(description="Backup-ZIP über die API einspielen")
    parser.add_argument("datei", help="Backup-ZIP")
    parser.add_argument("--url", help=f"Adresse der API (sonst {ENV_URL} oder {DEFAULT_URL})")
    return parser.parse_args(argv)


def target_path(target: str, full: bool, today: datetime.date) -> str:
    """Ein Verzeichnis bekommt den üblichen Dateinamen mit Datum."""
    if not os.path.isdir(target):
        return target
    name = (FULL_FILE_NAME if full else FILE_NAME).format(date=today.isoformat())
    return os.path.join(target, name)


def run_with_client(args, environ, client_factory, out, action) -> int:
    """Meldet an, führt ``action(client)`` aus, meldet wieder ab und übersetzt Fehler."""
    try:
        client, logged_in = connect(args.url or environ.get(ENV_URL) or DEFAULT_URL, environ, client_factory)
        try:
            action(client)
        finally:
            if logged_in:
                client.logout()
    except (SetupError, BackupError) as setup_error:
        out(f"Fehler: {setup_error}")
        return EXIT_ERROR
    except ApiError as api_error:
        out(f"Fehler der API: {api_error}")
        return EXIT_ERROR
    except URLError as url_error:
        out(f"Keine Verbindung zur API: {url_error.reason}")
        return EXIT_ERROR
    return EXIT_OK


def export_main(argv=None, out=print, environ=None, client_factory=ApiClient, prompt=None,
                interactive=None, today=None) -> int:
    environ = os.environ if environ is None else environ
    args = export_arguments(argv)
    today = today or datetime.date.today()
    password_options = {"prompt": prompt} if prompt else {}

    def action(client):
        password = None
        if not args.ohne_verschluesselung:
            password = read_password(environ, confirm=True, interactive=interactive, **password_options)
        path = download_backup(client, target_path(args.ziel, args.gesamt, today), args.gesamt, password, args.ueberschreiben)
        out(f"Backup gespeichert: {path}" + ("" if password else " (unverschlüsselt)"))

    return run_with_client(args, environ, client_factory, out, action)


def import_main(argv=None, out=print, environ=None, client_factory=ApiClient, prompt=None, interactive=None) -> int:
    environ = os.environ if environ is None else environ
    args = import_arguments(argv)
    password_options = {"prompt": prompt} if prompt else {}

    def action(client):
        if not os.path.isfile(args.datei):
            raise BackupError(f"Datei nicht gefunden: {args.datei}")
        password = None
        if is_encrypted_archive(args.datei):
            password = read_password(environ, interactive=interactive, **password_options)
        out(restore_backup(client, args.datei, password))

    return run_with_client(args, environ, client_factory, out, action)
