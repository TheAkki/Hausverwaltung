#!/usr/bin/env python3
"""Backup-ZIP über die REST-API einspielen; ein verschlüsseltes fragt nach dem Passwort.

    HV_API_TOKEN=<Token mit Schreiben> python3 backup_einspielen.py hausverwaltung-backup-JJJJ-MM-TT.zip

Woher das Backup-Passwort kommt, steht in README.md ("Backup").
"""

import sys

from hvapi.backup_cli import import_main

if __name__ == "__main__":
    sys.exit(import_main(sys.argv[1:]))
