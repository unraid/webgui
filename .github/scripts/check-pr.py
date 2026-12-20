#!/usr/bin/env python3
"""Analyze PR files without loading WebGUI code or starting an appliance."""

import argparse
from collections import Counter
from difflib import SequenceMatcher
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys


TOOLS = Path(__file__).resolve().parents[2] / "tools"
PAGE_CHECK = TOOLS / "page-language/parse.php"
PHPSTAN_DIR = TOOLS / "phpstan"
CHECKS = ("PHP syntax", "Page validation", "JavaScript syntax", "ShellCheck")
PHPSTAN_CHECK = "PHPStan"
RUNTIME_ROOTS = {"emhttp", "etc", "sbin", "share", "src"}
SHEBANG = re.compile(rb"^#!\s*(?:\S*/)?(?:env\s+(?:-S\s+)?)?(php|bash|sh|dash|ksh)\b")


def changed_files(base):
    diff = subprocess.check_output([
        "git", "diff", "--no-ext-diff", "--name-status", "-z", "--find-renames",
        "--diff-filter=AMRT", base, "--",
    ])
    fields = iter(os.fsdecode(diff).split("\0")[:-1])
    for status in fields:
        path = next(fields)
        if status.startswith("R"):
            yield Path(next(fields)), path
        else:
            yield Path(path), None if status == "A" else path


def script_language(source):
    match = SHEBANG.match(source.partition(b"\n")[0])
    return match[1].decode() if match else None


def shell_diagnostics(source):
    command = ["shellcheck", "--norc", "--format=json", "--severity=warning"]
    if not script_language(source):
        command.append("--shell=bash")  # For .sh files without a shebang.
    result = subprocess.run([*command, "-"], input=source, capture_output=True)
    if result.returncode not in (0, 1):
        raise RuntimeError(result.stderr.decode(errors="replace").strip() or "ShellCheck could not run")
    lines = source.split(b"\n")
    for item in json.loads(result.stdout):
        line = item["line"]
        signature = (item["code"], item["message"], lines[line - 1].strip() if 0 < line <= len(lines) else b"")
        yield signature, (item["level"], line, f'SC{item["code"]} {item["message"]}')


def shell_regressions(source, previous, base):
    baseline = Counter()
    if previous:
        old_source = subprocess.check_output(["git", "cat-file", "blob", f"{base}:{previous}"])
        if Path(previous).suffix == ".sh" or script_language(old_source) in ("bash", "sh", "dash", "ksh"):
            baseline.update(signature for signature, _ in shell_diagnostics(old_source))
    for signature, diagnostic in shell_diagnostics(source):
        if baseline[signature]:
            baseline[signature] -= 1
        else:
            yield diagnostic


def syntax_errors(check, path):
    if check == "PHP syntax":
        # Unraid defines its own _() translation function. Some PHP builds
        # provide gettext's alias even when no php.ini is loaded.
        command = ["php", "-n", "-d", "short_open_tag=1", "-d", "disable_functions=_", "-l", str(path.absolute())]
        line_pattern = r" on line (\d+)"
    else:
        command = ["node", "--check", "--", str(path)]
        line_pattern = r":(\d+)(?::\d+)?$"
    result = subprocess.run(command, capture_output=True, text=True, errors="replace")
    if result.returncode:
        output = (result.stderr or result.stdout).strip()
        line = re.search(line_pattern, output, re.MULTILINE)
        message = next((row.strip() for row in output.splitlines() if "error:" in row.lower()), output)
        yield "error", int(line[1]) if line else 1, message or f"Analyzer exited with status {result.returncode}"


def page_errors(source):
    result = subprocess.run(["php", str(PAGE_CHECK)], input=source, capture_output=True)
    if result.returncode:
        raise RuntimeError(result.stderr.decode(errors="replace").strip() or "Page checker could not run")
    for item in json.loads(result.stdout)["diagnostics"]:
        line = source.count(b"\n", 0, item["start"]) + 1
        yield item["severity"], line, item["message"]


def added_line_ranges(path, previous, base):
    if previous is None:
        return None
    old = subprocess.check_output(["git", "cat-file", "blob", f"{base}:{previous}"])
    new = path.read_bytes()
    return [
        range(start + 1, end + 1)
        for operation, _, _, start, end in SequenceMatcher(None, old.split(b"\n"), new.split(b"\n")).get_opcodes()
        if operation in ("insert", "replace")
    ]


def phpstan_warnings(files, base):
    if not files:
        return [], 0
    root = Path.cwd()
    result = subprocess.run([
        "php", "-d", "short_open_tag=1", str(PHPSTAN_DIR / "vendor/bin/phpstan"),
        "analyse", "--configuration", str(PHPSTAN_DIR / "phpstan.neon"),
        "--no-progress", "--no-ansi", "--error-format=json", "--memory-limit=1G", "--",
        *(str(path.absolute()) for path in files),
    ], capture_output=True, text=True, errors="replace")
    try:
        output = json.loads(result.stdout)
    except json.JSONDecodeError as error:
        raise RuntimeError(result.stderr.strip() or "PHPStan did not return JSON") from error
    if result.returncode not in (0, 1) or output["errors"]:
        raise RuntimeError("; ".join(output["errors"]) or f"PHPStan exited with status {result.returncode}")
    warnings = []
    for filename, findings in (output["files"] or {}).items():
        path = Path(filename).relative_to(root)
        ranges = added_line_ranges(path, files[path], base)
        for issue in findings["messages"]:
            line = issue.get("line")
            if line is not None and (ranges is None or any(line in lines for lines in ranges)):
                identifier = issue.get("identifier")
                message = f'[{identifier}] {issue["message"]}' if identifier else issue["message"]
                warnings.append((path, line, message))
    return warnings, output["totals"]["file_errors"]


def report(level, path, line, check, message):
    def escape(value):
        return value.replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")

    if os.environ.get("GITHUB_ACTIONS") == "true":
        file = escape(path.as_posix()).replace(":", "%3A").replace(",", "%2C")
        print(f"::{level} file={file},line={line},title={check}::{escape(message)}")
    else:
        print(f"{path}:{line}: {level}: {check}: {message}")


def run(base, phpstan=False):
    scanned = Counter()
    findings = Counter()
    php_files = {}
    for path, previous in changed_files(base):
        if path.is_symlink() or not path.is_file():
            continue
        with path.open("rb") as file:
            language = script_language(file.readline(256))
        is_page = path.suffix in (".page", ".page-")
        checks = []
        if is_page:
            checks.append(("Page validation", page_errors(path.read_bytes())))
        if path.suffix == ".php" or language == "php":
            checks.append(("PHP syntax", syntax_errors("PHP syntax", path)))
        if path.suffix in (".js", ".mjs", ".cjs"):
            checks.append(("JavaScript syntax", syntax_errors("JavaScript syntax", path)))
        if path.suffix == ".sh" or language in ("bash", "sh", "dash", "ksh"):
            checks.append(("ShellCheck", shell_regressions(path.read_bytes(), previous, base)))
        if (
            phpstan and path.parts[0] in RUNTIME_ROOTS
            and (is_page or path.suffix == ".php" or language == "php")
            and path.resolve() == path.absolute()
        ):
            php_files[path] = previous

        for check, diagnostics in checks:
            scanned[check] += 1
            try:
                for level, line, message in diagnostics:
                    findings[check, level] += 1
                    report(level, path, line, check, message)
            except (OSError, RuntimeError, ValueError, subprocess.CalledProcessError) as error:
                findings[check, "error"] += 1
                report("error", path, 1, check, str(error))

    checks = CHECKS
    phpstan_summary = None
    if phpstan:
        checks += (PHPSTAN_CHECK,)
        scanned[PHPSTAN_CHECK] = len(php_files)
        try:
            warnings, total = phpstan_warnings(php_files, base)
            findings[PHPSTAN_CHECK, "warning"] = len(warnings)
            for path, line, message in warnings:
                report("warning", path, line, PHPSTAN_CHECK, message)
            phpstan_summary = (
                f"PHPStan diagnostics in analyzed files: {total} total, "
                f"{len(warnings)} annotated on edited lines, {total - len(warnings)} outside edited lines."
                if php_files else "PHPStan skipped because no runtime PHP files changed."
            )
        except (OSError, RuntimeError, ValueError, KeyError, subprocess.CalledProcessError) as error:
            findings[PHPSTAN_CHECK, "error"] += 1
            message = str(error).replace("\r", " ").replace("\n", " ")
            print(f"PHPStan could not complete: {message}", file=sys.stderr)

    rows = ["| Check | Files | Errors | Warnings |", "| --- | ---: | ---: | ---: |"]
    for check in checks:
        rows.append(f'| {check} | {scanned[check]} | {findings[check, "error"]} | {findings[check, "warning"]} |')
    summary = "\n".join(rows)
    if phpstan_summary:
        summary += f"\n\n{phpstan_summary}"
    print(summary)
    if summary_path := os.environ.get("GITHUB_STEP_SUMMARY"):
        with open(summary_path, "a", encoding="utf-8") as output:
            output.write(f"## WebGUI static analysis\n\n{summary}\n")
    return int(any(findings[check, "error"] for check in checks))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base", required=True, help="PR target commit or branch")
    parser.add_argument("--phpstan", action="store_true", help="Report PHPStan findings on added or edited runtime PHP lines")
    args = parser.parse_args()
    for tool in ("php", "node", "shellcheck"):
        if shutil.which(tool) is None:
            parser.error(f"required analyzer {tool} is missing from PATH")
    base = subprocess.check_output(["git", "rev-parse", "--verify", "--end-of-options", f"{args.base}^{{commit}}"], text=True).strip()
    merge_base = subprocess.check_output(["git", "merge-base", base, "HEAD"], text=True).strip()
    return run(merge_base, phpstan=args.phpstan)


if __name__ == "__main__":
    sys.exit(main())
