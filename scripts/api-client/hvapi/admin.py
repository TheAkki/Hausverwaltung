"""Einrichten durch den Administrator: Benutzerkonten, API-Tokens, Gruppen und Mitglieder.

Nur der Administrator der Anwendung (ADMIN_EMAIL) darf Benutzer anlegen und Gruppen
für andere Benutzer einrichten. Alle Schritte sind wiederholbar: Vorhandenes wird
erkannt (Benutzer an der E-Mail, Gruppen am Namen und Eigentümer).
"""

import secrets

from .report import CREATED, EXISTING, UPDATED
from .session import Record, Session

ROLE_ADMIN = "admin"
ROLE_USER = "user"
# Nur lesen (Konzept.md "### Benutzergruppen"): sieht alles, exportiert und erstellt
# Abrechnungen, ändert aber nichts – auch nicht mit einem Token, der "write" hat.
ROLE_VIEWER = "viewer"
ROLES = (ROLE_ADMIN, ROLE_USER, ROLE_VIEWER)
PASSWORD_BYTES = 12
DEFAULT_TOKEN_NAME = "Import"
TOKEN_KIND = "API-Token"
# Berechtigungen eines Tokens (Konzept.md "### Berechtigungen"); ein Import braucht Lesen und Schreiben.
TOKEN_ABILITIES = ("read", "write", "export")
DEFAULT_TOKEN_ABILITIES = ("read", "write")


class Admin:
    def __init__(self, session: Session, start_password: str = "", out=print):
        self.session = session
        self.start_password = start_password
        self.out = out

    def user(self, name: str, email: str) -> Record:
        """Benutzerkonto; legt dabei automatisch die Gruppe "Gruppe von <Name>" an."""
        email = email.strip().lower()
        return self.session.ensure(
            "Benutzer", email, [],
            find=lambda: next(iter(self.session.list("/users", {"email": email})), None),
            create=lambda: self._create_user(name, email),
        )

    def _create_user(self, name: str, email: str) -> dict:
        password = self.start_password or secrets.token_urlsafe(PASSWORD_BYTES)
        created = self.session.client.post("/users", {
            "name": name, "email": email, "password": password, "password_confirmation": password,
        })
        if not self.start_password:
            self.out(f"Startpasswort für {email}: {password}")
        return created

    def token(self, user: Record, name: str = DEFAULT_TOKEN_NAME, force: bool = False,
              abilities=DEFAULT_TOKEN_ABILITIES) -> str | None:
        """API-Token für ``user``, z. B. damit sein Import ohne Startpasswort läuft. Der
        Token wird einmal ausgegeben und nirgends gespeichert.

        ``abilities`` sind seine Berechtigungen aus "read", "write", "export" (Standard:
        Lesen und Schreiben); der Server vergibt nie mehr, als der Token des
        Administrators selbst hat. Ohne ``force`` nur für einen Benutzer, der in diesem
        Lauf angelegt wurde – so erzeugt ein wiederholter Lauf keine weiteren Tokens.
        Liefert den Token oder None."""
        name = (name or "").strip()
        if not name:
            raise ValueError("Der Token braucht einen Namen.")
        abilities = list(dict.fromkeys(abilities or ()))
        unknown = [ability for ability in abilities if ability not in TOKEN_ABILITIES]
        if unknown:
            raise ValueError(f"Unbekannte Berechtigung {unknown!r}; erlaubt sind {', '.join(TOKEN_ABILITIES)}.")
        if user.existed and not force:
            self.session.report.record(EXISTING, TOKEN_KIND, f"{user.label}: {name} (nur für neue Benutzer, sonst force=True)")
            return None
        issued = {}
        label = f"{user.label}: {name} ({', '.join(abilities) or 'ohne Berechtigung'})"
        self.session.apply(TOKEN_KIND, label, [user], lambda: self._issue_token(user, name, abilities, issued))
        return issued.get("token")

    def _issue_token(self, user: Record, name: str, abilities: list, issued: dict) -> str:
        created = self.session.client.post(f"/users/{user.id}/tokens", {"name": name})
        if abilities:
            # Erst setzen, dann ausgeben: Scheitert das, bleibt der Token ohne Rechte unbenutzt.
            self.session.client.put(f"/users/{user.id}/tokens/{created['id']}", {"abilities": abilities})
        issued["token"] = created["token"]
        self.out(f"API-Token für {user.label} ({name}): {issued['token']}")
        return CREATED

    def group(self, name: str, owner: Record, members=(), description: str | None = None) -> Record:
        """Gruppe von ``owner`` (Eigentümer und Admin) mit weiteren Mitgliedern.

        ``members`` ist eine Liste von (Benutzer, Rolle) mit Rolle "admin", "user" oder
        "viewer" (nur lesen).
        Die persönliche Gruppe "Gruppe von <Name>" existiert bereits und wird nur ergänzt.
        """
        group = self.session.ensure(
            "Gruppe", name, [owner],
            find=lambda: self._find_group(name, owner),
            create=lambda: self.session.client.post("/groups", {"name": name, "description": description, "owner_id": owner.id}),
        )
        for user, role in members:
            self.member(group, user, role)
        return group

    def _find_group(self, name: str, owner: Record) -> dict | None:
        groups = self.session.get(f"/users/{owner.id}").get("groups") or []
        return next((g for g in groups if g.get("name") == name and g.get("owner_id") == owner.id), None)

    def member(self, group: Record, user: Record, role: str = ROLE_USER) -> bool:
        if role not in ROLES:
            raise ValueError(f"Unbekannte Rolle {role!r}; erlaubt sind {', '.join(ROLES)}.")
        return self.session.apply(
            "Mitglied", f"{group.label}: {user.label} ({role})", [group, user],
            lambda: self._set_member(group, user, role),
        )

    def _set_member(self, group: Record, user: Record, role: str) -> str:
        members = self.session.get(f"/groups/{group.id}").get("users") or []
        current = {u["id"]: (u.get("pivot") or {}).get("role") for u in members}
        outcome = EXISTING
        if user.id not in current:
            self.session.client.post(f"/groups/{group.id}/members", {"email": user.label, "role": role})
            current[user.id], outcome = role, CREATED
        if current[user.id] != role:
            self.session.client.patch(f"/groups/{group.id}/members/{user.id}", {"role": role})
            outcome = UPDATED if outcome == EXISTING else outcome
        return outcome
