#!/usr/bin/env python3
"""Backup über die REST-API herunterladen, verschlüsselt mit AES-256.

    HV_API_TOKEN=<Token mit Export> HV_BACKUP_PASSWORD_FILE=~/.config/hv/backup-passwort \
        python3 backup_erstellen.py /pfad/zu/backups --gesamt

Woher das Backup-Passwort kommt, steht in README.md ("Backup").
"""

import sys

from hvapi.backup_cli import export_main

if __name__ == "__main__":
    sys.exit(export_main(sys.argv[1:]))
