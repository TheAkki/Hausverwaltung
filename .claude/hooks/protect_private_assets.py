#!/usr/bin/env python3
"""PreToolUse-Hook: verhindert, dass Claude in private-assets/ schreibt (AGENTS.md).

Geprüft werden
- Edit/Write/NotebookEdit über den Zielpfad (auch über symbolische Links),
- Bash-Befehle heuristisch: Umleitungen, cp/mv/rsync/rm/…, sed/perl -i,
  tar/unzip/dd/curl/wget, find -delete/-exec, git clean -x, Inline-Code von
  Interpretern (python -c, Heredocs) und ``cd`` in den Ordner.

Lesende Befehle bleiben erlaubt (cat, grep, rsync *aus* private-assets, …).
Der Hook schützt vor Versehen, nicht vor Absicht: ein Skript in einer Datei,
das selbst nach private-assets schreibt, erkennt er nicht.

Eingabe: Hook-JSON auf stdin. Ausgabe bei Verstoß: JSON mit
``permissionDecision: deny``; sonst nichts (Exit 0 = erlaubt).
"""

import json
import os
import re
import shlex
import sys

PROTECTED_DIR_NAME = "private-assets"
PROJECT_DIR_ENV = "CLAUDE_PROJECT_DIR"
HOOK_EVENT = "PreToolUse"

FILE_TOOL_PATH_KEYS = {
    "Edit": "file_path",
    "MultiEdit": "file_path",
    "Write": "file_path",
    "NotebookEdit": "notebook_path",
}

SUBSHELL_OPEN = "("
SUBSHELL_CLOSE = ")"
SEGMENT_SEPARATORS = {";", "&&", "||", "|", "|&", "&", SUBSHELL_OPEN, SUBSHELL_CLOSE}
OPERATOR_CHARS = set("();<>|&")
OPERATOR_RE = re.compile(r"&>>|<<<|&&|\|\||\|&|>>|&>|>&|>\||<>|[;|&()<>]")
PROCESS_SUBSTITUTION_RE = re.compile(r"[<>]\(")
# Shell-Schlüsselwörter: vor dem eigentlichen Befehl überspringen bzw. ganzes Segment ignorieren
KEYWORD_PREFIXES = {"do", "then", "else", "elif", "if", "while", "until", "!", "{"}
KEYWORD_SEGMENTS = {"for", "select", "case", "esac", "done", "fi", "}", "function", "in"}
REDIRECT_OPERATORS = {">", ">>", ">|", "&>", "&>>", "<>"}
FD_DUPLICATE = ">&"
HEREDOC_PLACEHOLDER = "__HV_HEREDOC_{}__"
HEREDOC_RE = re.compile(r"<<-?[ \t]*(['\"]?)([A-Za-z_][A-Za-z0-9_]*)\1")
FD_PREFIX_RE = re.compile(r"(?<![\w$])\d+(?=>)")
ASSIGNMENT_RE = re.compile(r"^([A-Za-z_][A-Za-z0-9_]*)=(.*)$", re.S)
VARIABLE_RE = re.compile(r"\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?")

WRAPPERS = {"sudo", "env", "nohup", "command", "exec", "time", "nice",
            "ionice", "stdbuf", "xargs", "builtin"}
WRAPPERS_WITH_ONE_ARG = {"timeout"}
# Optionen von Wrappern (nice -n 5, sudo -u x, xargs -I {}, env -u NAME), deren Wert ein eigenes Wort ist
WRAPPER_VALUE_OPTIONS = {"-n", "-c", "-u", "-g", "-I", "-P", "-d", "-L", "-s", "-a", "-E"}
DEST_LAST = {"cp", "rsync", "install", "ln", "scp"}
ALL_ARGS = {"mv", "rm", "rmdir", "unlink", "touch", "mkdir", "chmod", "chown",
            "chgrp", "truncate", "shred", "tee", "patch", "mkfifo", "mknod",
            "setfacl", "chattr", "trash", "sqlite3"}
IN_PLACE_EDITORS = {"sed", "perl", "awk", "gawk", "ruby"}
SHELLS = {"bash", "sh", "zsh", "dash"}
INTERPRETER_RE = re.compile(r"^(python[0-9.]*|php[0-9.]*|node|perl|ruby)$")
READ_ONLY = {
    "ls", "cat", "head", "tail", "grep", "egrep", "fgrep", "rg", "ugrep",
    "wc", "stat", "file", "du", "diff", "cmp", "sort", "uniq", "cut", "tr",
    "od", "hexdump", "xxd", "md5sum", "sha1sum", "sha256sum", "echo",
    "printf", "date", "true", "false", "test", "[", "pwd", "cd", "pushd",
    "popd", "less", "more", "realpath", "readlink", "basename", "dirname",
    "which", "type", "column", "paste", "jq", "yq", "awk", "gawk", "sed",
    "find", "tree", "comm", "nl", "fold", "strings", "pdftotext", "pdfinfo",
    "identify", "exiftool", "export", "set", "sleep", "tac", "rev", "read",
}
CODE_WRITE_RE = re.compile(
    r"open\([^)]*,\s*(mode\s*=\s*)?['\"][^'\"]*[wax+]"
    r"|write_text|write_bytes|\.touch\(|\.mkdir\(|\.rename\(|\.save\("
    r"|shutil\.(copy|move|rmtree|copyfile|copy2|copytree)"
    r"|os\.(remove|unlink|rename|replace|rmdir|makedirs|mkdir|truncate)"
    r"|to_csv|to_excel|file_put_contents|fopen\([^)]*['\"][wax+c]"
    r"|\bunlink\(|\brename\(|\bcopy\(|writeFile|appendFile|createWriteStream"
)
INTERPRETER_CODE_OPTIONS = {"-c", "-e", "-r", "--eval", "-p", "-E"}
TAR_CLUSTER_RE = re.compile(r"^-?[A-Za-z]+$")
TAR_WRITE_OPTIONS = {"--create", "--append", "--update", "--concatenate"}

DENY_TEMPLATE = (
    "Blockiert: {detail}. In \"{name}\" darf nichts geändert werden "
    "(AGENTS.md). Ergebnisse in den Scratchpad schreiben und dem Benutzer "
    "sagen, was er selbst übernehmen soll – nicht umgehen. Wird wirklich nur "
    "gelesen, den Code als Skriptdatei im Scratchpad ablegen und Pfade als "
    "Argumente übergeben."
)


class Context:
    """Schutzordner, aktuelles Verzeichnis und bekannte Shell-Variablen."""

    def __init__(self, protected, cwd, variables=None):
        self.protected = os.path.realpath(protected)
        self.cwd = cwd
        self.variables = dict(variables or {})

    def expand(self, token):
        def value(match):
            name = match.group(1)
            if name in self.variables:
                return self.variables[name]
            return os.environ.get(name, match.group(0))
        return os.path.expanduser(VARIABLE_RE.sub(value, token))

    def resolve(self, token):
        path = self.expand(token)
        if not os.path.isabs(path):
            path = os.path.join(self.cwd, path)
        return os.path.realpath(os.path.normpath(path))

    def is_protected(self, token):
        if token in ("", "-"):
            return False
        expanded = self.expand(token)
        if "$" in expanded and PROTECTED_DIR_NAME in expanded:
            return True
        resolved = self.resolve(token)
        return resolved == self.protected or resolved.startswith(
            self.protected + os.sep)

    def cwd_is_protected(self):
        return self.is_protected(self.cwd)


def deny_message(detail):
    return DENY_TEMPLATE.format(detail=detail, name=PROTECTED_DIR_NAME)


def check_file_tool(tool_name, tool_input, ctx):
    key = FILE_TOOL_PATH_KEYS.get(tool_name)
    path = tool_input.get(key) if key else None
    if isinstance(path, str) and ctx.is_protected(path):
        return deny_message(f"{tool_name} auf {path}")
    return None


def extract_heredocs(command):
    """Ersetzt Heredocs durch Platzhalter; liefert (Befehl, {Platzhalter: Text})."""
    bodies = {}
    lines = command.split("\n")
    out = []
    index = 0
    while index < len(lines):
        line = lines[index]
        pending = []

        def replace(match):
            placeholder = HEREDOC_PLACEHOLDER.format(len(bodies) + len(pending))
            pending.append((placeholder, match.group(2),
                            match.group(0).startswith("<<-")))
            return " " + placeholder + " "

        out.append(HEREDOC_RE.sub(replace, line))
        index += 1
        for placeholder, delimiter, strip_tabs in pending:
            body = []
            while index < len(lines):
                candidate = lines[index].lstrip("\t") if strip_tabs else lines[index]
                index += 1
                if candidate == delimiter:
                    break
                body.append(lines[index - 1])
            bodies[placeholder] = "\n".join(body)
    return "\n".join(out), bodies


def split_operators(token):
    """Zerlegt zusammenhängende Operatorzeichen ('))', '<(', ');') in einzelne Operatoren."""
    if not token or any(char not in OPERATOR_CHARS for char in token):
        return [token]
    token = PROCESS_SUBSTITUTION_RE.sub(SUBSHELL_OPEN, token)
    return OPERATOR_RE.findall(token)


def tokenize(command):
    command = command.replace("\\\n", " ")
    command = FD_PREFIX_RE.sub(" ", command)
    command = command.replace("\n", " ; ")
    lexer = shlex.shlex(command, posix=True, punctuation_chars=True)
    lexer.whitespace_split = True
    return [part for token in lexer for part in split_operators(token) if part != "$"]


def split_segments(tokens):
    """Liefert Segmente (Wortlisten) und Subshell-Marken '(' / ')' in Befehlsreihenfolge."""
    items, current = [], []
    for token in tokens:
        if token in SEGMENT_SEPARATORS:
            if current:
                items.append(current)
            current = []
            if token in (SUBSHELL_OPEN, SUBSHELL_CLOSE):
                items.append(token)
        else:
            current.append(token)
    if current:
        items.append(current)
    return items


def strip_redirects(segment, ctx):
    """Liefert (Wörter ohne Umleitungen, Verstoß oder None)."""
    words, violation = [], None
    tokens = iter(segment)
    for token in tokens:
        if token in REDIRECT_OPERATORS or token == FD_DUPLICATE:
            target = next(tokens, "")
            if token == FD_DUPLICATE and target.isdigit():
                continue
            if violation is None and ctx.is_protected(target):
                violation = f"Umleitung nach {target}"
        elif token in ("<", "<<<"):
            next(tokens, "")
        else:
            words.append(token)
    return words, violation


def program_and_args(words):
    index = 0
    while index < len(words) and ASSIGNMENT_RE.match(words[index]):
        index += 1
    while index < len(words):
        name = os.path.basename(words[index])
        if name in WRAPPERS:
            index += 1
            while index < len(words) and (words[index].startswith("-")
                                          or ASSIGNMENT_RE.match(words[index])):
                index += 2 if words[index] in WRAPPER_VALUE_OPTIONS else 1
        elif name in WRAPPERS_WITH_ONE_ARG:
            index += 1
            while index < len(words) and words[index].startswith("-"):
                index += 1
            index += 1
        else:
            return name, words[index + 1:]
    return None, []


def positional(args):
    result, only_args = [], False
    for arg in args:
        if only_args or not arg.startswith("-") or arg == "-":
            result.append(arg)
        elif arg == "--":
            only_args = True
    return result


def first_protected(paths, ctx):
    return next((path for path in paths if ctx.is_protected(path)), None)


def option_value(args, short, long):
    for index, arg in enumerate(args):
        if arg == short or arg == long:
            return args[index + 1] if index + 1 < len(args) else None
        if long and arg.startswith(long + "="):
            return arg.split("=", 1)[1]
    return None


def check_dest_last(program, args, ctx):
    target = option_value(args, "-t", "--target-directory")
    paths = positional(args)
    if target is None and paths:
        target = paths[-1]
    if target is not None and ctx.is_protected(target):
        return f"{program} nach {target}"
    return None


def check_all_args(program, args, ctx):
    hit = first_protected(positional(args), ctx)
    return f"{program} auf {hit}" if hit else None


def short_cluster_has(arg, letter):
    return arg.startswith("-") and not arg.startswith("--") and letter in arg[1:]


def check_in_place(program, args, ctx):
    if program == "sed":
        in_place = any(short_cluster_has(a, "i") or a.startswith("--in-place")
                       for a in args)
        files, skip, has_script_option = [], False, False
        for arg in args:
            if skip:
                skip = False
            elif arg in ("-e", "-f", "--expression", "--file"):
                skip, has_script_option = True, True
            elif not arg.startswith("-"):
                files.append(arg)
        if not has_script_option:
            files = files[1:]
    elif program in ("perl", "ruby"):
        in_place = any(short_cluster_has(a, "i") for a in args)
        files, skip = [], False
        for arg in args:
            if skip:
                skip = False
            elif short_cluster_has(arg, "e"):
                skip = True
            elif not arg.startswith("-"):
                files.append(arg)
    else:
        in_place = option_value(args, "-i", None) == "inplace"
        files = positional([a for a in args if a != "inplace"])[1:]
    if not in_place:
        return None
    hit = first_protected(files, ctx)
    return f"{program} -i auf {hit}" if hit else None


def check_archive(program, args, ctx):
    if program == "tar":
        clusters = [a.lstrip("-") for i, a in enumerate(args)
                    if TAR_CLUSTER_RE.match(a) and (a.startswith("-") or i == 0)]
        mode = "".join(clusters)
        extracting = "x" in mode or "--extract" in args or "--get" in args
        if extracting:
            directory = option_value(args, "-C", "--directory") or ctx.cwd
            if ctx.is_protected(directory):
                return f"tar entpackt nach {directory}"
        if any(letter in mode for letter in "cruA") or any(a in TAR_WRITE_OPTIONS for a in args):
            archive = option_value(args, None, "--file")
            for index, arg in enumerate(args):
                if arg.lstrip("-") in clusters and "f" in arg.lstrip("-"):
                    archive = args[index + 1] if index + 1 < len(args) else ""
            if archive and ctx.is_protected(archive):
                return f"tar schreibt {archive}"
        return None
    listing = {"-l", "-t", "-v", "-p", "-Z", "-z"}
    if any(a in listing for a in args):
        return None
    directory = option_value(args, "-d", None) or ctx.cwd
    return f"unzip nach {directory}" if ctx.is_protected(directory) else None


def check_downloads(program, args, ctx):
    if program == "curl":
        target = option_value(args, "-o", "--output")
    elif program == "wget":
        target = (option_value(args, "-O", "--output-document")
                  or option_value(args, "-P", "--directory-prefix"))
    elif program == "dd":
        target = next((a[3:] for a in args if a.startswith("of=")), None)
    else:
        target = option_value(args, "--outdir", None)
    if target and ctx.is_protected(target):
        return f"{program} schreibt nach {target}"
    return None


def check_find(args, ctx):
    roots = []
    for arg in args:
        if arg.startswith("-") or arg in ("(", "!"):
            break
        roots.append(arg)
    if not any(ctx.is_protected(root) for root in roots or ["."]):
        return None
    if any(a in ("-delete", "-fprint", "-fprintf", "-fls") for a in args):
        return "find ändert Dateien in " + PROTECTED_DIR_NAME
    for index, arg in enumerate(args):
        if arg in ("-exec", "-execdir", "-ok", "-okdir") and index + 1 < len(args):
            if os.path.basename(args[index + 1]) not in READ_ONLY:
                return f"find {arg} {args[index + 1]} in {PROTECTED_DIR_NAME}"
    return None


def check_git(args):
    if "clean" in args and any(short_cluster_has(a, "x") or short_cluster_has(a, "X")
                               for a in args):
        return "git clean -x löscht ignorierte Dateien wie " + PROTECTED_DIR_NAME
    if "stash" in args and ("--all" in args or "-a" in args):
        return "git stash --all entfernt ignorierte Dateien wie " + PROTECTED_DIR_NAME
    return None


def interpreter_code(args, heredocs):
    code, argv, index = [], [], 0
    while index < len(args):
        arg = args[index]
        if arg in heredocs:
            code.append(heredocs[arg])
        elif arg in INTERPRETER_CODE_OPTIONS and index + 1 < len(args):
            code.append(args[index + 1])
            index += 1
        elif not arg.startswith("-"):
            argv.append(arg)
        index += 1
    return "\n".join(code), argv


def check_interpreter(program, args, ctx, heredocs):
    code, argv = interpreter_code(args, heredocs)
    involved = (ctx.cwd_is_protected() or PROTECTED_DIR_NAME in code
                or first_protected(argv, ctx) is not None)
    if code and involved and CODE_WRITE_RE.search(code):
        return f"{program}-Code mit Schreibzugriff und Bezug zu {PROTECTED_DIR_NAME}"
    if not code and ctx.cwd_is_protected():
        return f"{program}-Skript läuft in {PROTECTED_DIR_NAME}"
    return None


def check_shell(args, ctx, heredocs):
    for index, arg in enumerate(args):
        if arg in heredocs:
            return check_command(heredocs[arg], ctx)
        if short_cluster_has(arg, "c") and index + 1 < len(args):
            return check_command(args[index + 1], ctx)
    return None


def handle_cd(args, ctx):
    target = positional(args)
    destination = target[0] if target else os.path.expanduser("~")
    ctx.cwd = ctx.resolve(destination)


def record_assignments(words, ctx):
    for word in words:
        match = ASSIGNMENT_RE.match(word)
        if not match:
            return
        ctx.variables[match.group(1)] = ctx.expand(match.group(2))


def check_program(program, args, ctx, heredocs):
    if program in DEST_LAST:
        return check_dest_last(program, args, ctx)
    if program in ALL_ARGS:
        return check_all_args(program, args, ctx)
    if program in IN_PLACE_EDITORS:
        verdict = check_in_place(program, args, ctx)
        if verdict or program in ("sed", "awk", "gawk"):
            return verdict
    if program in ("tar", "unzip"):
        return check_archive(program, args, ctx)
    if program in ("curl", "wget", "dd", "soffice", "libreoffice"):
        verdict = check_downloads(program, args, ctx)
        if verdict or not ctx.cwd_is_protected():
            return verdict
    if program == "find":
        return check_find(args, ctx)
    if program == "git":
        return check_git(args)
    if program in SHELLS:
        return check_shell(args, ctx, heredocs)
    if INTERPRETER_RE.match(program):
        return check_interpreter(program, args, ctx, heredocs)
    if ctx.cwd_is_protected() and program not in READ_ONLY:
        return f"{program} läuft in {PROTECTED_DIR_NAME}"
    return None


def check_segment(segment, ctx, heredocs):
    words, violation = strip_redirects(segment, ctx)
    if violation:
        return violation
    words = [ctx.expand(w) if not w.startswith("__HV_") else w for w in words]
    while words and words[0] in KEYWORD_PREFIXES:
        words = words[1:]
    if words and words[0] in KEYWORD_SEGMENTS:
        return None
    record_assignments(words, ctx)
    if words and words[0] == "export":
        record_assignments(words[1:], ctx)
    program, args = program_and_args(words)
    if program is None:
        return None
    if program in ("cd", "pushd"):
        handle_cd(args, ctx)
        return None
    return check_program(program, args, ctx, heredocs)


def check_command(command, ctx):
    command, heredocs = extract_heredocs(command)
    scopes = []
    for item in split_segments(tokenize(command)):
        if item == SUBSHELL_OPEN:
            scopes.append((ctx.cwd, dict(ctx.variables)))
        elif item == SUBSHELL_CLOSE:
            if scopes:
                ctx.cwd, ctx.variables = scopes.pop()
        else:
            verdict = check_segment(item, ctx, heredocs)
            if verdict:
                return verdict
    return None


def check_bash(command, ctx):
    try:
        verdict = check_command(command, ctx)
    except ValueError:
        if PROTECTED_DIR_NAME in command:
            return deny_message("Befehl konnte nicht sicher geprüft werden")
        return None
    return deny_message(verdict) if verdict else None


def decide(payload):
    project = os.environ.get(PROJECT_DIR_ENV) or payload.get("cwd") or os.getcwd()
    ctx = Context(os.path.join(project, PROTECTED_DIR_NAME),
                  payload.get("cwd") or project)
    tool_name = payload.get("tool_name", "")
    tool_input = payload.get("tool_input") or {}
    if tool_name == "Bash":
        return check_bash(str(tool_input.get("command", "")), ctx)
    return check_file_tool(tool_name, tool_input, ctx)


def main():
    try:
        payload = json.load(sys.stdin)
    except ValueError:
        return 0
    reason = decide(payload)
    if reason:
        json.dump({"hookSpecificOutput": {
            "hookEventName": HOOK_EVENT,
            "permissionDecision": "deny",
            "permissionDecisionReason": reason,
        }}, sys.stdout, ensure_ascii=False)
    return 0


if __name__ == "__main__":
    sys.exit(main())
