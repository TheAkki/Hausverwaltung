#!/usr/bin/env python3
"""Schnelle, nur lesende Prüfung, ob der aktuelle Stand der Hausverwaltung
releasefähig ist. Ergänzt die Audits (audit-fix.sh) und den CI-Nachbau
(ci-build.sh) aus dem Skill hv-buildumgebung um alles, was die CI nicht prüft.

Prüfungen (Name für --nur):
  git        Branch, nicht eingecheckte Änderungen, Abstand zu origin, letzter Tag
  privat     keine privaten Dateien im Repository (private-assets, meine_daten …)
  changelog  Abschnitt „Unveröffentlicht“ gefüllt, letzter Tag im CHANGELOG
  composer   veraltete PHP-Pakete (composer outdated --locked --direct)
  npm        veraltete npm-Pakete (npm outdated, Stand aus package-lock.json)
  actions    GitHub-Actions auf der neuesten Hauptversion
  laufzeit   PHP, Node, Debian: Dockerfile und CI gleich, Supportende (endoflife.date)
  lizenzen   Lizenzen der ausgelieferten Pakete GPL-2.0-verträglich,
             THIRD-PARTY-NOTICES.md passt zu den Lock-Dateien

Aufruf (im Projektverzeichnis):
  python3 .claude/skills/hv-release/scripts/release_check.py [--offline] [--kein-fetch] [--nur a,b] [--json]

  --offline     nichts aus dem Netz abfragen (composer, npm, actions, laufzeit nur teilweise)
  --kein-fetch  kein "git fetch" vor dem Vergleich mit origin
  --json        Ergebnis als JSON statt als Text

Exit-Code: 0 = kein Fehler (Warnungen möglich), 1 = mindestens ein Fehler, 2 = falscher Aufruf.
"""
import argparse
import datetime
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request
from dataclasses import asdict, dataclass, field

OK = "ok"
HINWEIS = "Hinweis"
WARNUNG = "WARNUNG"
FEHLER = "FEHLER"
SEVERITY_ORDER = {OK: 0, HINWEIS: 1, WARNUNG: 2, FEHLER: 3}

SKILL_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
LICENSE_EXCEPTIONS_FILE = os.path.join(SKILL_DIR, "assets", "lizenz-ausnahmen.json")

RELEASE_BRANCH = "main"
REMOTE = "origin"
TAG_GLOB = "v*"
# Endet ein Eintrag auf "/", ist der ganze Ordner gemeint, sonst genau diese Datei.
PRIVATE_PATHS = (
    "private-assets/",
    "scripts/api-client/meine_daten/",
    ".claude/skills/hv-datenpflege/",
    ".claude/skills/hv-datenpflege-workspace/",
    ".claude/settings.local.json",
    "Entwicklungsprotokoll.md",
    ".env",
    "auth.json",
)

CHANGELOG_FILE = "CHANGELOG.md"
UNRELEASED_HEADING = "## [Unveröffentlicht]"
CHANGELOG_SECTION = re.compile(r"^## \[([^\]]+)\]", re.M)
NOTICES_FILE = "THIRD-PARTY-NOTICES.md"
NOTICE_ROW = re.compile(r"^\|\s*`([^`]+)`\s*\|\s*([^|]+?)\s*\|\s*([^|]+?)\s*\|\s*$", re.M)
NOTICE_LICENSE_SEPARATOR = " oder "
DOCKERFILE = "Dockerfile"
COMPOSER_JSON = "composer.json"
PACKAGE_LOCK = "package-lock.json"
TESTS_WORKFLOW = os.path.join(".github", "workflows", "tests.yml")
WORKFLOW_DIR = os.path.join(".github", "workflows")
WORKFLOW_SUFFIXES = (".yml", ".yaml")

DOCKER_ARG = re.compile(r"^ARG\s+([A-Z_]+)=(\S+)", re.M)
WORKFLOW_ENV = re.compile(r'^\s+([A-Z_]+):\s*"?([^"\n]*?)"?\s*$', re.M)
ACTION_USE = re.compile(r"^\s*(?:-\s*)?uses:\s*([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)(?:/[^@\s]*)?@v(\d+)", re.M)
CONSTRAINT_VERSION = re.compile(r"(\d+)\.(\d+)")

# Produkt bei endoflife.date, ARG im Dockerfile, Variable in tests.yml (None = keine)
RUNTIMES = (
    ("php", "PHP_VERSION", "PHP_VERSION"),
    ("nodejs", "NODE_VERSION", "NODE_VERSION"),
    ("debian", "DEBIAN_RELEASE", None),
)
EOL_API = "https://endoflife.date/api/{product}.json"
GITHUB_RELEASE_API = "https://api.github.com/repos/{repo}/releases/latest"
HTTP_TIMEOUT_SECONDS = 15
COMMAND_TIMEOUT_SECONDS = 300
USER_AGENT = "hv-release-check"
EOL_WARN_DAYS = 180
DETAIL_LIMIT = 40

# Mit GPL-2.0-or-later (und GPL-2.0-only von mPDF) verträglich.
ALLOWED_LICENSES = frozenset({
    "MIT", "MIT-0", "BSD-2-Clause", "BSD-3-Clause", "ISC", "0BSD", "Zlib", "Unlicense", "CC0-1.0",
    "GPL-2.0", "GPL-2.0-only", "GPL-2.0-or-later", "GPL-2.0+",
    "LGPL-2.1", "LGPL-2.1-only", "LGPL-2.1-or-later", "LGPL-2.1+",
})
# Ausschließlich so lizenziert: nicht auslieferbar.
FORBIDDEN_LICENSE_PREFIXES = ("AGPL-", "SSPL-", "BUSL-", "CC-BY-NC", "proprietary", "UNLICENSED")
REVIEW_REASONS = {
    "Apache-2.0": "gilt als unverträglich mit GPL-2.0-only (mPDF)",
    "MPL-2.0": "schwaches Copyleft, Weitergabebedingungen prüfen",
    "LGPL-3.0-only": "unverträglich mit GPL-2.0-only",
    "LGPL-3.0-or-later": "unverträglich mit GPL-2.0-only",
    "GPL-3.0-only": "unverträglich mit GPL-2.0-only",
    "GPL-3.0-or-later": "unverträglich mit GPL-2.0-only",
}


@dataclass
class Finding:
    area: str
    status: str
    text: str
    details: list = field(default_factory=list)


# --- Hilfen -------------------------------------------------------------------

def run(cmd, cwd):
    """Befehl ausführen; (Exit-Code, stdout). Fehlt das Programm: (127, "")."""
    try:
        result = subprocess.run(cmd, cwd=cwd, capture_output=True, text=True, timeout=COMMAND_TIMEOUT_SECONDS)
    except FileNotFoundError:
        return 127, ""
    except subprocess.TimeoutExpired:
        return 124, ""
    return result.returncode, result.stdout


def fetch_json(url):
    """JSON von einer öffentlichen Adresse holen; None bei jedem Fehler."""
    request = urllib.request.Request(url, headers={"User-Agent": USER_AGENT, "Accept": "application/json"})
    try:
        with urllib.request.urlopen(request, timeout=HTTP_TIMEOUT_SECONDS) as response:
            return json.loads(response.read().decode("utf-8"))
    except (urllib.error.URLError, OSError, ValueError):
        return None


def parse_json(text):
    try:
        return json.loads(text)
    except (TypeError, ValueError):
        return None


def read_text(project, relative):
    try:
        with open(os.path.join(project, relative), encoding="utf-8") as handle:
            return handle.read()
    except OSError:
        return None


def version_tuple(version):
    """'v1.2.3-rc.1+build' -> (1, 2, 3); leer, wenn keine Zahl darin steht."""
    core = str(version).strip().lstrip("vV").split("+")[0].split("-")[0]
    return tuple(int(part) for part in re.findall(r"\d+", core)[:3])


def normalize_version(version):
    return str(version).strip().lstrip("vV")


def is_breaking(current, latest):
    """Neue Hauptversion? Bei 0.x zählt schon ein neuer Minor (Semantic Versioning)."""
    old, new = version_tuple(current), version_tuple(latest)
    if not old or not new:
        return False
    if old[0] == 0 and new[0] == 0:
        return new[:2] > old[:2]
    return new[0] > old[0]


# --- git und private Dateien --------------------------------------------------

def git_findings(branch, dirty_lines, ahead_behind, last_tag, commits_since_tag):
    findings = []
    if branch != RELEASE_BRANCH:
        findings.append(Finding("git", WARNUNG, f"Branch ist '{branch}', Releases entstehen auf '{RELEASE_BRANCH}'."))
    else:
        findings.append(Finding("git", OK, f"Branch {RELEASE_BRANCH}."))
    if dirty_lines:
        text = f"{len(dirty_lines)} nicht eingecheckte Änderung(en) – das Release ist der Commit, nicht der Arbeitsstand."
        findings.append(Finding("git", WARNUNG, text, dirty_lines))
    if ahead_behind is None:
        findings.append(Finding("git", HINWEIS, f"Vergleich mit {REMOTE}/{RELEASE_BRANCH} nicht möglich."))
    else:
        ahead, behind = ahead_behind
        if behind:
            findings.append(Finding("git", WARNUNG, f"{behind} Commit(s) auf {REMOTE}/{RELEASE_BRANCH} fehlen lokal."))
        if ahead:
            findings.append(Finding("git", HINWEIS, f"{ahead} Commit(s) noch nicht nach {REMOTE} gepusht."))
        if not ahead and not behind:
            findings.append(Finding("git", OK, f"Gleichstand mit {REMOTE}/{RELEASE_BRANCH}."))
    if last_tag is None:
        findings.append(Finding("git", HINWEIS, "Noch kein Versions-Tag vorhanden."))
    elif commits_since_tag == 0:
        findings.append(Finding("git", HINWEIS, f"HEAD ist bereits als {last_tag} getaggt."))
    else:
        findings.append(Finding("git", OK, f"Letzter Tag {last_tag}, seitdem {commits_since_tag} Commit(s)."))
    return findings


def is_private(path):
    for private in PRIVATE_PATHS:
        if private.endswith("/") and path.startswith(private):
            return True
        if path == private:
            return True
    return False


def private_findings(tracked_files):
    leaked = sorted(path for path in tracked_files if is_private(path))
    if leaked:
        return [Finding("privat", FEHLER, f"{len(leaked)} private Datei(en) im Repository – vor dem Release entfernen.", leaked)]
    return [Finding("privat", OK, "Keine privaten Dateien im Repository.")]


def collect_git(project, fetch):
    _, branch = run(["git", "rev-parse", "--abbrev-ref", "HEAD"], project)
    _, status = run(["git", "status", "--porcelain"], project)
    if fetch:
        run(["git", "fetch", "--quiet", "--tags", REMOTE], project)
    code, counts = run(["git", "rev-list", "--left-right", "--count", f"HEAD...{REMOTE}/{RELEASE_BRANCH}"], project)
    ahead_behind = tuple(int(n) for n in counts.split()) if code == 0 and len(counts.split()) == 2 else None
    code, tag = run(["git", "describe", "--tags", "--abbrev=0", "--match", TAG_GLOB], project)
    last_tag = tag.strip() if code == 0 and tag.strip() else None
    commits_since = None
    if last_tag:
        _, count = run(["git", "rev-list", "--count", f"{last_tag}..HEAD"], project)
        commits_since = int(count.strip()) if count.strip().isdigit() else None
    _, files = run(["git", "ls-files"], project)
    return branch.strip(), status.splitlines(), ahead_behind, last_tag, commits_since, files.splitlines()


# --- CHANGELOG ------------------------------------------------------------------

def unreleased_entries(changelog):
    """Aufzählungspunkte im Abschnitt „Unveröffentlicht“; None, wenn er fehlt."""
    start = changelog.find(UNRELEASED_HEADING)
    if start < 0:
        return None
    body = changelog[start + len(UNRELEASED_HEADING):]
    following = CHANGELOG_SECTION.search(body)
    if following:
        body = body[:following.start()]
    return [line for line in body.splitlines() if line.lstrip().startswith(("- ", "* "))]


def changelog_findings(changelog, last_tag, commits_since_tag):
    if changelog is None:
        return [Finding("changelog", FEHLER, f"{CHANGELOG_FILE} fehlt.")]
    findings = []
    entries = unreleased_entries(changelog)
    if entries is None:
        findings.append(Finding("changelog", WARNUNG, f"Abschnitt '{UNRELEASED_HEADING}' fehlt."))
    elif not entries and commits_since_tag:
        findings.append(Finding("changelog", WARNUNG, f"Seit {last_tag} gibt es Commits, aber '{UNRELEASED_HEADING}' ist leer."))
    else:
        findings.append(Finding("changelog", OK, f"'{UNRELEASED_HEADING}' hat {len(entries)} Eintrag/Einträge – "
                                "vor dem Taggen in die neue Version umbenennen."))
    if last_tag:
        sections = {normalize_version(name) for name in CHANGELOG_SECTION.findall(changelog)}
        if normalize_version(last_tag) not in sections:
            text = f"Der letzte Tag {last_tag} hat keinen eigenen Abschnitt im {CHANGELOG_FILE}."
            findings.append(Finding("changelog", HINWEIS, text))
    return findings


# --- veraltete Pakete -----------------------------------------------------------

def composer_findings(outdated):
    if outdated is None:
        return [Finding("composer", HINWEIS, "composer outdated nicht auswertbar (Netz?).")]
    packages = outdated.get("locked") or outdated.get("installed") or []
    safe, major, abandoned = [], [], []
    for package in packages:
        line = f"{package['name']} {package.get('version')} -> {package.get('latest')}"
        if package.get("latest-status") == "semver-safe-update":
            safe.append(line)
        elif package.get("latest-status") == "update-possible":
            major.append(line)
        if package.get("abandoned"):
            replacement = package["abandoned"] if isinstance(package["abandoned"], str) else "keiner"
            abandoned.append(f"{package['name']} (Ersatz: {replacement})")
    findings = []
    if safe:
        findings.append(Finding("composer", WARNUNG, f"{len(safe)} Update(s) im erlaubten Versionsbereich offen.", safe))
    if major:
        findings.append(Finding("composer", HINWEIS, f"{len(major)} neue Hauptversion(en) – nur nach Rückfrage.", major))
    if abandoned:
        findings.append(Finding("composer", WARNUNG, "Aufgegebene Pakete (brauchen Ersatz).", abandoned))
    if not findings:
        findings.append(Finding("composer", OK, "Direkte PHP-Abhängigkeiten aktuell."))
    return findings


def npm_lock_version(lock, name):
    entry = (lock or {}).get("packages", {}).get(f"node_modules/{name}")
    return entry.get("version") if entry else None


def npm_findings(outdated, lock):
    if outdated is None:
        return [Finding("npm", HINWEIS, "npm outdated nicht auswertbar (Netz?).")]
    safe, major = [], []
    for name in sorted(outdated):
        entry = outdated[name]
        current = npm_lock_version(lock, name) or entry.get("current")
        wanted, latest = entry.get("wanted"), entry.get("latest")
        if not current:
            continue
        if wanted and version_tuple(wanted) > version_tuple(current):
            safe.append(f"{name} {current} -> {wanted}")
        if latest and is_breaking(current, latest):
            major.append(f"{name} {current} -> {latest}")
    findings = []
    if safe:
        findings.append(Finding("npm", WARNUNG, f"{len(safe)} Update(s) im erlaubten Versionsbereich offen.", safe))
    if major:
        findings.append(Finding("npm", HINWEIS, f"{len(major)} neue Hauptversion(en) – nur nach Rückfrage.", major))
    if not findings:
        findings.append(Finding("npm", OK, "npm-Abhängigkeiten aktuell."))
    return findings


# --- GitHub Actions -------------------------------------------------------------

def used_actions(workflow_texts):
    """{'owner/repo': kleinste verwendete Hauptversion} aus allen Workflows."""
    actions = {}
    for text in workflow_texts:
        for repo, major in ACTION_USE.findall(text):
            actions[repo] = min(int(major), actions.get(repo, int(major)))
    return actions


def actions_findings(actions, latest_tags):
    behind, unknown = [], []
    for repo in sorted(actions):
        tag = latest_tags.get(repo)
        latest = version_tuple(tag) if tag else ()
        if not latest:
            unknown.append(repo)
        elif latest[0] > actions[repo]:
            behind.append(f"{repo}@v{actions[repo]} -> {tag}")
    findings = []
    if behind:
        findings.append(Finding("actions", WARNUNG, f"{len(behind)} Action(s) nicht auf der neuesten Hauptversion.", behind))
    if unknown:
        findings.append(Finding("actions", HINWEIS, f"{len(unknown)} Action(s) nicht prüfbar (Netz, Ratenlimit?).", unknown))
    if not findings:
        findings.append(Finding("actions", OK, f"Alle {len(actions)} Actions auf der neuesten Hauptversion."))
    return findings


def collect_actions(project, offline):
    directory = os.path.join(project, WORKFLOW_DIR)
    texts = []
    for name in sorted(os.listdir(directory)) if os.path.isdir(directory) else []:
        if name.endswith(WORKFLOW_SUFFIXES):
            texts.append(read_text(directory, name) or "")
    actions = used_actions(texts)
    latest = {}
    if not offline:
        for repo in actions:
            data = fetch_json(GITHUB_RELEASE_API.format(repo=repo))
            if isinstance(data, dict) and data.get("tag_name"):
                latest[repo] = data["tag_name"]
    return actions, latest


# --- Laufzeitumgebung -----------------------------------------------------------

def find_cycle(cycles, value):
    for cycle in cycles or []:
        if str(cycle.get("cycle")) == value or str(cycle.get("codename", "")).lower() == value.lower():
            return cycle
    return None


def is_lts(cycle, today):
    lts = cycle.get("lts")
    if isinstance(lts, str):
        return datetime.date.fromisoformat(lts) <= today
    return bool(lts)


def newest_cycle(product, cycles, today):
    """Neueste Version; bei Node die neueste, die schon LTS ist."""
    candidates = [c for c in cycles or [] if product != "nodejs" or is_lts(c, today)]
    return str(candidates[0]["cycle"]) if candidates else None


def eol_finding(product, value, cycles, today):
    cycle = find_cycle(cycles, value)
    if cycle is None:
        return Finding("laufzeit", HINWEIS, f"{product} {value}: Supportende nicht ermittelbar.")
    eol = cycle.get("eol")
    newest = newest_cycle(product, cycles, today)
    suffix = f" Neueste: {newest}." if newest and newest != str(cycle.get("cycle")) else ""
    support = cycle.get("support")
    if isinstance(support, str) and datetime.date.fromisoformat(support) < today:
        suffix += " Aktiver Support beendet, nur noch Sicherheitsupdates."
    if eol is True:
        return Finding("laufzeit", FEHLER, f"{product} {value} hat kein Support mehr.{suffix}")
    if not isinstance(eol, str):
        return Finding("laufzeit", OK, f"{product} {value}: kein Supportende angekündigt.{suffix}")
    days = (datetime.date.fromisoformat(eol) - today).days
    if days < 0:
        return Finding("laufzeit", FEHLER, f"{product} {value}: Support endete am {eol}.{suffix}")
    if days <= EOL_WARN_DAYS:
        return Finding("laufzeit", WARNUNG, f"{product} {value}: Support endet am {eol} (in {days} Tagen).{suffix}")
    return Finding("laufzeit", OK, f"{product} {value}: Support bis {eol}.{suffix}")


def php_constraint_minimum(composer_json):
    match = CONSTRAINT_VERSION.search(((composer_json or {}).get("require") or {}).get("php", ""))
    return (int(match.group(1)), int(match.group(2))) if match else None


def runtime_findings(docker_args, workflow_env, php_minimum, cycles_by_product, today):
    findings = []
    for product, docker_name, workflow_name in RUNTIMES:
        value = docker_args.get(docker_name)
        if value is None:
            findings.append(Finding("laufzeit", WARNUNG, f"ARG {docker_name} fehlt im {DOCKERFILE}."))
            continue
        if workflow_name and workflow_env.get(workflow_name) not in (None, value):
            findings.append(Finding("laufzeit", WARNUNG, f"{DOCKERFILE} liefert {product} {value} aus, die CI testet "
                                    f"{workflow_env[workflow_name]} ({TESTS_WORKFLOW})."))
        if product == "php" and php_minimum and version_tuple(value)[:2] < php_minimum:
            findings.append(Finding("laufzeit", FEHLER, f"{DOCKERFILE} nutzt PHP {value}, {COMPOSER_JSON} verlangt mindestens "
                                    f"{php_minimum[0]}.{php_minimum[1]}."))
        if product in cycles_by_product:
            findings.append(eol_finding(product, value, cycles_by_product[product], today))
    return findings


def collect_runtime(project, offline):
    docker_args = dict(DOCKER_ARG.findall(read_text(project, DOCKERFILE) or ""))
    workflow_env = dict(WORKFLOW_ENV.findall(read_text(project, TESTS_WORKFLOW) or ""))
    php_minimum = php_constraint_minimum(parse_json(read_text(project, COMPOSER_JSON)))
    cycles = {}
    if not offline:
        for product, _, _ in RUNTIMES:
            data = fetch_json(EOL_API.format(product=product))
            if isinstance(data, list):
                cycles[product] = data
    return docker_args, workflow_env, php_minimum, cycles


# --- Lizenzen ------------------------------------------------------------------

def load_exceptions(path=LICENSE_EXCEPTIONS_FILE):
    """{paket: lizenz} aus der Ausnahmeliste; gilt nur, solange die Lizenz gleich bleibt."""
    data = parse_json(read_text(os.path.dirname(path), os.path.basename(path)))
    if not isinstance(data, list):
        return {}
    return {entry["paket"]: entry["lizenz"] for entry in data
            if isinstance(entry, dict) and entry.get("paket") and entry.get("lizenz") and entry.get("begruendung")}


def license_status(name, licenses, exceptions):
    """(Status, Begründung) für ein Paket; mehrere Lizenzen bedeuten „nach Wahl“."""
    if not licenses:
        return WARNUNG, "keine Lizenz angegeben"
    if exceptions.get(name) == NOTICE_LICENSE_SEPARATOR.join(licenses):
        return OK, "Ausnahme"
    if any(lic in ALLOWED_LICENSES for lic in licenses):
        return OK, ""
    if all(lic.startswith(FORBIDDEN_LICENSE_PREFIXES) for lic in licenses):
        return FEHLER, "nicht mit der GPL weitergebbar"
    reasons = [REVIEW_REASONS[lic] for lic in licenses if lic in REVIEW_REASONS]
    return WARNUNG, reasons[0] if reasons else "unbekannte Lizenz, prüfen"


def parse_notices(text):
    return {name: (version, license_) for name, version, license_ in NOTICE_ROW.findall(text or "")}


def license_findings(composer_licenses, notices, lock, exceptions):
    if composer_licenses is None:
        return [Finding("lizenzen", HINWEIS, "composer licenses nicht auswertbar.")]
    problems = {FEHLER: [], WARNUNG: []}
    drift = []
    dependencies = composer_licenses.get("dependencies") or {}
    for name in sorted(dependencies):
        licenses = dependencies[name].get("license") or []
        version = normalize_version(dependencies[name].get("version", ""))
        status, reason = license_status(name, licenses, exceptions)
        if status != OK:
            problems[status].append(f"{name} {version}: {', '.join(licenses) or '?'} – {reason}")
        drift.extend(notice_drift(name, version, NOTICE_LICENSE_SEPARATOR.join(licenses), notices))
    for name, (version, license_) in sorted(notices.items()):
        if name in dependencies:
            continue
        lock_version = npm_lock_version(lock, name)
        if lock_version is None:
            drift.append(f"{name}: steht in {NOTICES_FILE}, wird aber nicht mehr ausgeliefert")
        else:
            status, reason = license_status(name, [license_], exceptions)
            if status != OK:
                problems[status].append(f"{name} {lock_version}: {license_} – {reason}")
            if normalize_version(version) != lock_version:
                drift.append(f"{name}: {NOTICES_FILE} {version}, {PACKAGE_LOCK} {lock_version}")
    kinds = {FEHLER: "unverträglicher", WARNUNG: "zu prüfender"}
    findings = [Finding("lizenzen", status, f"{len(items)} Paket(e) mit {kinds[status]} Lizenz.", items)
                for status, items in problems.items() if items]
    if drift:
        findings.append(Finding("lizenzen", WARNUNG, f"{NOTICES_FILE} passt nicht zu den Lock-Dateien ({len(drift)}).", drift))
    if not findings:
        findings.append(Finding("lizenzen", OK, f"Lizenzen verträglich, {NOTICES_FILE} aktuell."))
    return findings


def notice_drift(name, version, license_, notices):
    if name not in notices:
        return [f"{name} {version}: fehlt in {NOTICES_FILE}"]
    noted_version, noted_license = notices[name]
    drift = []
    if normalize_version(noted_version) != version:
        drift.append(f"{name}: {NOTICES_FILE} {noted_version}, composer.lock {version}")
    if noted_license != license_:
        drift.append(f"{name}: Lizenz {NOTICES_FILE} '{noted_license}', composer.lock '{license_}'")
    return drift


# --- Ablauf --------------------------------------------------------------------

CHECKS = ("git", "privat", "changelog", "composer", "npm", "actions", "laufzeit", "lizenzen")


def run_checks(project, selected, offline, fetch, today):
    findings = []
    git_data = None
    if {"git", "privat", "changelog"} & selected:
        git_data = collect_git(project, fetch and not offline)
        branch, dirty, ahead_behind, last_tag, since, tracked = git_data
    if "git" in selected:
        findings += git_findings(branch, dirty, ahead_behind, last_tag, since)
    if "privat" in selected:
        findings += private_findings(tracked)
    if "changelog" in selected:
        findings += changelog_findings(read_text(project, CHANGELOG_FILE), last_tag, since)
    lock = parse_json(read_text(project, PACKAGE_LOCK))
    if "composer" in selected:
        if offline:
            findings.append(Finding("composer", HINWEIS, "offline – nicht geprüft."))
        else:
            _, out = run(["composer", "outdated", "--locked", "--direct", "--format=json", "--no-interaction"], project)
            findings += composer_findings(parse_json(out))
    if "npm" in selected:
        if offline:
            findings.append(Finding("npm", HINWEIS, "offline – nicht geprüft."))
        else:
            _, out = run(["npm", "outdated", "--json"], project)
            findings += npm_findings(parse_json(out) if out.strip() else {}, lock)
    if "actions" in selected:
        actions, latest = collect_actions(project, offline)
        findings += actions_findings(actions, latest)
    if "laufzeit" in selected:
        findings += runtime_findings(*collect_runtime(project, offline), today)
    if "lizenzen" in selected:
        _, out = run(["composer", "licenses", "--no-dev", "--format=json", "--no-interaction"], project)
        findings += license_findings(parse_json(out), parse_notices(read_text(project, NOTICES_FILE)), lock, load_exceptions())
    return findings


def format_report(findings):
    lines = []
    for finding in findings:
        lines.append(f"[{finding.status:>7}] {finding.area:<9} {finding.text}")
        shown = finding.details[:DETAIL_LIMIT]
        lines += [f"{'':20}{detail}" for detail in shown]
        if len(finding.details) > len(shown):
            lines.append(f"{'':20}… und {len(finding.details) - len(shown)} weitere")
    worst = max((SEVERITY_ORDER[f.status] for f in findings), default=0)
    counts = {status: sum(1 for f in findings if f.status == status) for status in (FEHLER, WARNUNG, HINWEIS)}
    verdict = "NICHT releasefähig" if worst == SEVERITY_ORDER[FEHLER] else (
        "releasefähig mit Warnungen" if worst == SEVERITY_ORDER[WARNUNG] else "releasefähig")
    lines.append("")
    lines.append(f"Ergebnis: {verdict} ({counts[FEHLER]} Fehler, {counts[WARNUNG]} Warnungen, {counts[HINWEIS]} Hinweise)")
    return "\n".join(lines)


def parse_args(argv):
    parser = argparse.ArgumentParser(description="Releasefähigkeit der Hausverwaltung prüfen (nur lesend).")
    parser.add_argument("--offline", action="store_true", help="nichts aus dem Netz abfragen")
    parser.add_argument("--kein-fetch", action="store_true", help="kein git fetch vor dem Vergleich mit origin")
    parser.add_argument("--nur", default="", help=f"nur diese Prüfungen, durch Komma getrennt: {','.join(CHECKS)}")
    parser.add_argument("--json", action="store_true", help="Ergebnis als JSON")
    args = parser.parse_args(argv)
    selected = {name.strip() for name in args.nur.split(",") if name.strip()} or set(CHECKS)
    unknown = selected - set(CHECKS)
    if unknown:
        parser.error(f"unbekannte Prüfung(en): {', '.join(sorted(unknown))}")
    return args, selected


def main(argv=None, today=None):
    args, selected = parse_args(sys.argv[1:] if argv is None else argv)
    code, top = run(["git", "rev-parse", "--show-toplevel"], os.getcwd())
    if code != 0:
        print("Kein git-Repository.", file=sys.stderr)
        return 2
    findings = run_checks(top.strip(), selected, args.offline, not args.kein_fetch, today or datetime.date.today())
    if args.json:
        print(json.dumps([asdict(f) for f in findings], ensure_ascii=False, indent=2))
    else:
        print(format_report(findings))
    return 1 if any(f.status == FEHLER for f in findings) else 0


if __name__ == "__main__":
    sys.exit(main())
