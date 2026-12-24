#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""One-way quality ratchets for PHP, TypeScript, Vue, Python and shell.

Shared by the nextcloud-* apps and the freepbx-* and opnsense-* modules.

The engine follows Frappe Development Manager's tools/ratchet.py (Frappe App Testing Standard → Ratchets); the metric
table is drawn from Stack Standards → PHP, Python, TypeScript and JavaScript, and Vue, with the floor in Code
Quality and Testing → Gates and ratchets. This file and tools/test_ratchet.py are byte-identical in every
nextcloud-*, freepbx-* and opnsense-* repo.

A metric is judged when its tool's output is in the measure dir, so a repo with no TypeScript (or no Python) measures
none of those metrics. A metric already in the baseline must be measured on every run: a tool that stopped running
fails the gate rather than dropping its metric.

Each metric is measured on every gate run and compared with the tracked `.ratchet-baseline.json`. A metric may
improve and may never regress. The gate never writes the baseline: an improvement, or a metric with no baseline yet,
fails the run at its end with the whole baseline to commit, printed between RATCHET_BASELINE_BEGIN and
RATCHET_BASELINE_END. A regression fails at once, in the tier that measured it. A metric at its best value (0, or
100%) is locked there.

    ratchet.py check <phase> <measure dir> <baseline> <verdict file>   judge one phase's metrics, append the verdicts
    ratchet.py final <verdict file> <baseline>                          after the last phase: fail on a stale baseline
    ratchet.py scan <root> <out file> [<fork lines>]                    the source-scan metrics, from tracked files
    ratchet.py forklines <root> <base> <out file>                       a soft fork's own lines: its diff from base
    ratchet.py files <fork lines> <suffix> <all|added>                  the fork's files with that suffix, one a line

Fork mode, for a soft fork of an upstream project (off unless tools/ci.sh sets UPSTREAM_BASE; ported from Frappe
Development Manager's ratchet.py): `forklines` writes the lines the fork added or changed since upstream's merge base,
from `git diff -U0 <base>..HEAD`, and ci.sh saves them as fork-lines.json in the measure dir. With that file there,
each finding counts only on a fork line (every line of a file the fork added, the added or changed lines of an upstream
file it modified), coverage counts only the fork's statements, and `scan` reads only those lines (and, for its file
metrics, only the files the fork added). Upstream's untouched code is never measured. Which files each tool runs on
stays with ci.sh, which uses `files` for that: a metric with no per-line output (Psalm's and type-coverage's
percentages, the test counts, stale builds) is measured on whatever ci.sh gave its tool.

The measure dir holds each tool's raw output and exit status as <name>.out and <name>.rc (tools/ci.sh writes them);
this script parses them, so the parsing is unit-tested and every tool's exit status is checked against its count.
"""

from __future__ import annotations

import io
import json
import re
import subprocess
import sys
from dataclasses import dataclass
from pathlib import Path
from typing import TYPE_CHECKING, Literal, Never, TypeIs
from xml.parsers import expat

if TYPE_CHECKING:
    from collections.abc import Callable, Iterable

Direction = Literal["decrease", "increase"]
Phase = Literal["fast", "slow"]
Number = int | float

CLEAN = frozenset({0})
FOUND_ONE = frozenset({1})
FOUND_TWO = frozenset({2})
FOUND_TSC = frozenset({1, 2})
FOUND_VULTURE = frozenset({3})
FAILURE_OUTPUT_CHARS = 500
PERCENT_PLACES = 2
PERFECT_PERCENT = 100.0

EXIT_REGRESSION = 3
EXIT_STALE = 4
EXIT_TOOL = 5
EXIT_USAGE = 2

BEGIN = "RATCHET_BASELINE_BEGIN"
END = "RATCHET_BASELINE_END"


class ToolError(RuntimeError):
    """A checker did not run to completion, so its count measures nothing."""


class HardFailureError(RuntimeError):
    """A finding no baseline may hold: a failing test, an ESLint error."""


def fail(tool: str, reason: str) -> Never:
    """Stop the gate: `tool` gave no measurement, because of `reason`."""
    message = f"{tool}: {reason}"
    raise ToolError(message)


def fail_hard(tool: str, reason: str) -> Never:
    """Stop the gate: `tool` found something no baseline may hold."""
    message = f"{tool}: {reason}"
    raise HardFailureError(message)


@dataclass(frozen=True)
class ToolRun:
    """One tool's raw output and exit status."""

    output: str
    status: int


def read_run(directory: Path, name: str) -> ToolRun:
    """Read the output and status that tools/ci.sh saved for one tool."""
    output_file = directory / f"{name}.out"
    status_file = directory / f"{name}.rc"
    if not output_file.is_file() or not status_file.is_file():
        fail(name, f"no saved output in {directory}")
    return ToolRun(output_file.read_text(encoding="utf-8", errors="replace"), int(status_file.read_text().strip()))


def counted(tool: str, run: ToolRun, count: int, found: frozenset[int]) -> int:
    """`count` findings, if the exit status agrees: a clean status with none, or a found status with some."""
    if (run.status in CLEAN and count == 0) or (run.status in found and count > 0):
        return count
    fail(tool, f"exited {run.status} with {count} findings: {run.output.strip()[-FAILURE_OUTPUT_CHARS:]}")


def is_object(value: object) -> TypeIs[dict[str, object]]:
    """Whether a parsed JSON value is an object."""
    return isinstance(value, dict)


def is_array(value: object) -> TypeIs[list[object]]:
    """Whether a parsed JSON value is an array."""
    return isinstance(value, list)


def as_json(tool: str, text: str) -> object:
    """Parse a tool's JSON output."""
    try:
        return json.loads(text)
    except json.JSONDecodeError as error:
        fail(tool, f"output is not JSON ({error}): {text.strip()[:FAILURE_OUTPUT_CHARS]}")


def as_object(tool: str, value: object) -> dict[str, object]:
    """Require a JSON object."""
    if not is_object(value):
        fail(tool, "expected a JSON object")
    return value


def as_array(tool: str, value: object) -> list[object]:
    """Require a JSON array."""
    if not is_array(value):
        fail(tool, "expected a JSON array")
    return value


def as_int(tool: str, value: object) -> int:
    """Require an integer; a JSON boolean is not one."""
    if isinstance(value, bool) or not isinstance(value, int):
        fail(tool, f"expected an integer, got {value!r}")
    return value


def percent(numerator: int, denominator: int) -> float:
    """Return a percentage; coverage of nothing is complete, so a repo with no code yet is locked at 100%."""
    if denominator == 0:
        return PERFECT_PERCENT
    return round(PERFECT_PERCENT * numerator / denominator, PERCENT_PLACES)


# ---- fork mode: a soft fork measures only its own lines ----------------------------------------------------------
FORK_LINES = "fork-lines.json"
FORK_TOOL = "fork lines"
HUNK = re.compile(r"^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@")


@dataclass(frozen=True)
class Fork:
    """A soft fork's own lines: repo-relative path to its added or changed line numbers, or None for a file it added."""

    root: str
    lines: dict[str, frozenset[int] | None]

    def relative(self, path: str) -> str | None:
        """Name a report's path as the fork does: repo-relative, under the root, or under another checkout of it."""
        prefix = self.root.rstrip("/") + "/"
        plain = path[len(prefix) :] if path.startswith(prefix) else path.removeprefix("./")
        if plain in self.lines:
            return plain
        # A tool in a container reports its own checkout's path (/app/lib/A.php): a path that ends in a fork file's is
        # that file.
        return next((known for known in self.lines if plain.endswith(f"/{known}")), None)

    def touches(self, path: str) -> bool:
        """Whether the fork added or changed the file at `path`."""
        return self.relative(path) is not None

    def owns(self, path: str, line: int | None) -> bool:
        """Whether a finding at `path` and 1-based `line` is on a fork line; one with no line, if the fork added it."""
        relative = self.relative(path)
        if relative is None:
            return False
        owned = self.lines[relative]
        return owned is None or (line is not None and line in owned)

    def added(self) -> list[str]:
        """List the files the fork added."""
        return sorted(path for path, owned in self.lines.items() if owned is None)


def parse_diff(text: str) -> dict[str, list[int] | None]:
    """Read `git diff -U0 --no-renames --diff-filter=AM`: path to the new side's added lines, or None for a new file."""
    lines: dict[str, list[int] | None] = {}
    path: str | None = None
    new = False
    for line in text.splitlines():
        if line.startswith("diff --git "):
            path, new = None, False
        elif line.startswith("new file mode"):
            new = True
        elif line.startswith("+++ b/"):
            path = line.removeprefix("+++ b/")
            lines[path] = None if new else []
        elif path is not None and (owned := lines[path]) is not None and (hunk := HUNK.match(line)):
            start = int(hunk.group(1))
            count = 1 if hunk.group(2) is None else int(hunk.group(2))
            owned.extend(range(start, start + count))
    return lines


def fork_lines(root: Path, base: str, out_file: Path) -> int:
    """Write the fork's own lines since `base`, upstream's merge base."""
    command = ["git", "-c", "safe.directory=*", "-C", str(root), "diff", "-U0", "--no-renames", "--no-color"]
    try:
        diff = subprocess.run(
            [*command, "--diff-filter=AM", f"{base}..HEAD"], capture_output=True, check=True, text=True, timeout=120
        ).stdout
    except subprocess.CalledProcessError as error:
        fail(FORK_TOOL, f"no diff from {base}: {str(error.stderr).strip()[:FAILURE_OUTPUT_CHARS]}")
    body = {"root": str(root), "base": base, "lines": parse_diff(diff)}
    out_file.write_text(json.dumps(body) + "\n", encoding="utf-8")
    return 0


def read_fork(path: Path) -> Fork:
    """Read the fork lines that `forklines` wrote."""
    data = as_object(FORK_TOOL, as_json(FORK_TOOL, path.read_text(encoding="utf-8")))
    root = data.get("root")
    if not isinstance(root, str):
        fail(FORK_TOOL, "no root")
    owned: dict[str, frozenset[int] | None] = {}
    for name, value in as_object(FORK_TOOL, data.get("lines")).items():
        numbers = None if value is None else as_array(FORK_TOOL, value)
        owned[name] = None if numbers is None else frozenset(as_int(FORK_TOOL, number) for number in numbers)
    return Fork(root, owned)


def load_fork(measure_dir: Path) -> Fork | None:
    """Return the measure dir's fork lines, or None for a repo measured whole."""
    path = measure_dir / FORK_LINES
    return read_fork(path) if path.is_file() else None


def fork_files(fork: Fork, suffix: str, which: Literal["all", "added"]) -> list[str]:
    """List the fork's files ending in `suffix`, all it added or changed or only those it added, for ci.sh's tools."""
    paths = fork.added() if which == "added" else sorted(fork.lines)
    return [path for path in paths if path.endswith(suffix) and not path.startswith(SKIPPED_DIRS)]


def line_of(value: object) -> int | None:
    """Read a line number from a report; anything else is no line."""
    return value if isinstance(value, int) and not isinstance(value, bool) else None


def owned_count(fork: Fork, found: Iterable[tuple[str, int | None]]) -> int:
    """Count the findings, as (path, line), that are on the fork's own lines."""
    return sum(1 for path, line in found if fork.owns(path, line))


# ---- PHP ---------------------------------------------------------------------------------------------------------
DEAD_CODE_IDENTIFIER = "shipmonk.dead"


def _phpstan_messages(run: ToolRun) -> list[tuple[str, dict[str, object]]]:
    data = as_object("phpstan", as_json("phpstan", run.output))
    totals = as_object("phpstan", data.get("totals"))
    general = as_array("phpstan", data.get("errors", []))
    if general:
        fail("phpstan", f"general errors: {general[:3]}")
    messages: list[tuple[str, dict[str, object]]] = []
    for path, entry in as_object("phpstan", data.get("files", {})).items():
        messages.extend(
            (path, as_object("phpstan", m)) for m in as_array("phpstan", as_object("phpstan", entry).get("messages"))
        )
    if len(messages) != as_int("phpstan", totals.get("file_errors")):
        fail("phpstan", "message count disagrees with totals.file_errors")
    counted("phpstan", run, len(messages), FOUND_ONE)
    return messages


def _phpstan_count(run: ToolRun, fork: Fork | None, *, dead: bool) -> int:
    return sum(
        1
        for path, message in _phpstan_messages(run)
        if _is_dead_code(message) == dead and (fork is None or fork.owns(path, line_of(message.get("line"))))
    )


def _is_dead_code(message: dict[str, object]) -> bool:
    identifier = message.get("identifier")
    return isinstance(identifier, str) and identifier.startswith(DEAD_CODE_IDENTIFIER)


def phpstan_errors(run: ToolRun, fork: Fork | None = None) -> int:
    """PHPStan at level max, `--error-format=json`, dead-code findings excluded (they are their own metric)."""
    return _phpstan_count(run, fork, dead=False)


def php_dead_code(run: ToolRun, fork: Fork | None = None) -> int:
    """Count shipmonk/dead-code-detector findings, from the same PHPStan run."""
    return _phpstan_count(run, fork, dead=True)


PSALM_COVERAGE = re.compile(r"infer types for (\d+(?:\.\d+)?)% of the codebase")


def psalm_type_coverage(run: ToolRun) -> float:
    """Read Psalm's inferred-type coverage; it exits 2 when it also reports issues, which PHPStan owns here."""
    if run.status not in {0, 2}:
        fail("psalm", f"exited {run.status}: {run.output.strip()[-FAILURE_OUTPUT_CHARS:]}")
    match = PSALM_COVERAGE.search(run.output)
    if match is None:
        if "No files analyzed" in run.output:
            return PERFECT_PERCENT
        # PHP with no inferable expression (a skeleton of empty methods) has nothing mixed. With issues as well, Psalm
        # could not see the classes the code builds on, so it measured nothing.
        if "unable to infer types in the codebase" in run.output:
            if run.status == 0:
                return PERFECT_PERCENT
            fail("psalm", f"inferred no types: {run.output.strip()[-FAILURE_OUTPUT_CHARS:]}")
        fail("psalm", "no type coverage line in its output")
    return round(float(match.group(1)), PERCENT_PLACES)


def _xml_elements(tool: str, text: str) -> list[tuple[str, dict[str, str]]]:
    """Every element of a report as (path from the root, attributes). A document that declares entities is refused."""
    elements: list[tuple[str, dict[str, str]]] = []
    path: list[str] = []

    def start(name: str, attributes: dict[str, str]) -> None:
        path.append(name)
        elements.append(("/".join(path), attributes))

    def end(_name: str) -> None:
        path.pop()

    def entity(*_declaration: object) -> None:
        fail(tool, "report declares an XML entity")

    parser = expat.ParserCreate()
    parser.StartElementHandler = start
    parser.EndElementHandler = end
    parser.EntityDeclHandler = entity
    try:
        parser.ParseFile(io.BytesIO(text.encode()))
    except expat.ExpatError as error:
        fail(tool, f"report is not XML ({error})")
    return elements


def _junit_totals(tool: str, run: ToolRun) -> tuple[int, int]:
    """Read (tests, failures + errors) from a JUnit XML report."""
    suites = [a for path, a in _xml_elements(tool, run.output) if path in {"testsuite", "testsuites/testsuite"}]
    tests = sum(int(s.get("tests", "0")) for s in suites)
    broken = sum(int(s.get("failures", "0")) + int(s.get("errors", "0")) for s in suites)
    return tests, broken


def junit_test_count(tool: str) -> Callable[[ToolRun], int]:
    """Count the tests in a JUnit report; a failing test fails hard."""

    def measure(run: ToolRun) -> int:
        tests, broken = _junit_totals(tool, run)
        if broken:
            fail_hard(tool, f"{broken} failing tests")
        return tests

    return measure


def clover_line_coverage(run: ToolRun, fork: Fork | None = None) -> float:
    """PHPUnit `--coverage-clover`: covered statements over statements, from the project's metrics element.

    In fork mode, the statements on the fork's own lines, from each file's line elements.
    """
    elements = _xml_elements("phpunit coverage", run.output)
    metrics = [a for path, a in elements if path == "coverage/project/metrics"]
    if len(metrics) != 1:
        fail("phpunit coverage", "no project metrics")
    if fork is None:
        return percent(int(metrics[0].get("coveredstatements", "0")), int(metrics[0].get("statements", "0")))
    covered = total = 0
    current = ""
    for path, attributes in elements:
        if path.endswith("/file"):
            current = attributes.get("name", "")
        elif (
            path.endswith("/file/line")
            and attributes.get("type") == "stmt"
            and fork.owns(current, int(attributes.get("num", "0")))
        ):
            total += 1
            covered += int(int(attributes.get("count", "0")) > 0)
    return percent(covered, total)


# ---- TypeScript and Vue ------------------------------------------------------------------------------------------
TSC_ERROR = re.compile(r"error TS\d+:")
# `src/a.ts(3,5): error TS2322:` and, pretty, `src/a.vue:3:5 - error TS2322:`.
TSC_AT = re.compile(r"^(\S+?)(?:\((\d+),\d+\)|:(\d+):\d+)\s*[-:]\s*error TS\d+:", re.MULTILINE)


def tsc_errors(run: ToolRun, fork: Fork | None = None) -> int:
    """Count vue-tsc --noEmit errors: exit 0 clean, 1 or 2 with errors; any other exit is a crash."""
    count = counted("vue-tsc", run, len(TSC_ERROR.findall(run.output)), FOUND_TSC)
    if fork is None:
        return count
    return owned_count(fork, ((m.group(1), int(m.group(2) or m.group(3))) for m in TSC_AT.finditer(run.output)))


TYPE_COVERAGE = re.compile(r"\((\d+) / (\d+)\)\s+(\d+(?:\.\d+)?)%")


def type_coverage(run: ToolRun) -> float:
    """Read `(covered / total) percent%` from type-coverage --strict."""
    if run.status not in CLEAN:
        fail("type-coverage", f"exited {run.status}: {run.output.strip()[-FAILURE_OUTPUT_CHARS:]}")
    match = TYPE_COVERAGE.search(run.output)
    if match is None:
        fail("type-coverage", "no summary line")
    return percent(int(match.group(1)), int(match.group(2)))


ESLINT_WARNING = 1
ESLINT_ERROR = 2


def eslint_warnings(run: ToolRun, fork: Fork | None = None) -> int:
    """ESLint `-f json`: warnings are ratcheted, errors are never allowed (in fork mode, on the fork's lines)."""
    results = [as_object("eslint", result) for result in as_array("eslint", as_json("eslint", run.output))]
    errors = sum(as_int("eslint", entry.get("errorCount")) for entry in results)
    if run.status not in CLEAN and not errors:
        fail("eslint", f"exited {run.status} with no errors")
    if fork is None:
        warnings = sum(as_int("eslint", entry.get("warningCount")) for entry in results)
    else:
        messages = [
            (str(entry.get("filePath", "")), as_object("eslint", message))
            for entry in results
            for message in as_array("eslint", entry.get("messages", []))
        ]
        severities = [m.get("severity") for path, m in messages if fork.owns(path, line_of(m.get("line")))]
        errors, warnings = severities.count(ESLINT_ERROR), severities.count(ESLINT_WARNING)
    if errors:
        fail_hard("eslint", f"{errors} errors")
    return warnings


def biome_diagnostics(run: ToolRun, fork: Fork | None = None) -> int:
    """Count every diagnostic of biome lint --reporter=json.

    Biome exits 1 only for error-severity findings, so a run with warnings alone exits 0 and its status can't be
    checked against the count beyond those two values.
    """
    if run.status not in CLEAN | FOUND_ONE:
        fail("biome", f"exited {run.status}: {run.output.strip()[-FAILURE_OUTPUT_CHARS:]}")
    data = as_object("biome", as_json("biome", run.output))
    diagnostics = as_array("biome", data.get("diagnostics", []))
    if fork is None:
        return len(diagnostics)
    return owned_count(fork, (_biome_at(fork, as_object("biome", d)) for d in diagnostics))


def _biome_at(fork: Fork, diagnostic: dict[str, object]) -> tuple[str, int | None]:
    """Locate a Biome diagnostic: its span is a byte range, so its line is counted in the fork's own copy."""
    location = diagnostic.get("location")
    if not is_object(location):
        return "", None
    path = location.get("path")
    file = path.get("file") if is_object(path) else None
    if not isinstance(file, str):
        return "", None
    relative = fork.relative(file)
    span = location.get("span")
    start = line_of(span[0]) if is_array(span) and span else None
    if relative is None or start is None:
        return file, None
    return file, (Path(fork.root) / relative).read_bytes()[:start].count(b"\n") + 1


def stylelint_warnings(run: ToolRun, fork: Fork | None = None) -> int:
    """Count every warning of stylelint -f json, which exits 2 for error-severity findings."""
    results = [as_object("stylelint", r) for r in as_array("stylelint", as_json("stylelint", run.output))]
    warnings = [
        (str(r.get("source", "")), line_of(as_object("stylelint", w).get("line")))
        for r in results
        for w in as_array("stylelint", r.get("warnings", []))
    ]
    if run.status not in CLEAN | FOUND_TWO:
        fail("stylelint", f"exited {run.status}")
    return len(warnings) if fork is None else owned_count(fork, warnings)


def knip_findings(run: ToolRun, fork: Fork | None = None) -> int:
    """Count knip --reporter json findings: unused files and every listed issue (dependencies, exports, types)."""
    data = as_object("knip", as_json("knip", run.output))
    found: list[tuple[str, int | None]] = [(str(path), None) for path in as_array("knip", data.get("files", []))]
    for issue in as_array("knip", data.get("issues", [])):
        entry = as_object("knip", issue)
        file = str(entry.get("file", ""))
        for key, value in entry.items():
            if key != "file" and is_array(value):
                found.extend((file, line_of(item.get("line")) if is_object(item) else None) for item in value)
    count = counted("knip", run, len(found), FOUND_ONE)
    return count if fork is None else owned_count(fork, found)


def depcruise_violations(run: ToolRun, fork: Fork | None = None) -> int:
    """Count dependency-cruiser --output-type json violations (cycles, orphans, forbidden edges).

    A violation has no line: in fork mode it counts when it starts in a file the fork added or changed.
    """
    data = as_object("depcruise", as_json("depcruise", run.output))
    violations = as_array("depcruise", as_object("depcruise", data.get("summary")).get("violations"))
    if run.status != 0 and not violations:
        fail("depcruise", f"exited {run.status} with no violations")
    if fork is None:
        return len(violations)
    return sum(1 for v in violations if fork.touches(str(as_object("depcruise", v).get("from", ""))))


VITEST_COVERAGE = "vitest coverage"


def vitest_line_coverage(run: ToolRun, fork: Fork | None = None) -> float:
    """@vitest/coverage-v8 json-summary: total.lines covered over total.

    In fork mode ci.sh saves coverage-final.json instead (json-summary has no lines): the statements that start on a
    fork line, covered over all of them.
    """
    data = as_object(VITEST_COVERAGE, as_json(VITEST_COVERAGE, run.output))
    if fork is None:
        lines = as_object(VITEST_COVERAGE, as_object(VITEST_COVERAGE, data.get("total")).get("lines"))
        return percent(as_int(VITEST_COVERAGE, lines.get("covered")), as_int(VITEST_COVERAGE, lines.get("total")))
    covered = total = 0
    for path, entry in data.items():
        report = as_object(VITEST_COVERAGE, entry)
        hits = as_object(VITEST_COVERAGE, report.get("s"))
        for key, statement in as_object(VITEST_COVERAGE, report.get("statementMap")).items():
            start = as_object(VITEST_COVERAGE, as_object(VITEST_COVERAGE, statement).get("start"))
            if fork.owns(path, line_of(start.get("line"))):
                total += 1
                covered += int(as_int(VITEST_COVERAGE, hits.get(key)) > 0)
    return percent(covered, total)


# ---- Python ------------------------------------------------------------------------------------------------------
def _is_python_test(path: str) -> bool:
    parts = Path(path).parts
    return "tests" in parts or Path(path).name.startswith("test_")


def pyright_errors(*, tests: bool) -> Callable[[ToolRun, Fork | None], int]:
    """Count basedpyright --outputjson errors in test modules, or in every other module."""

    def measure(run: ToolRun, fork: Fork | None) -> int:
        data = as_object("basedpyright", as_json("basedpyright", run.output))
        diagnostics = as_array("basedpyright", data.get("generalDiagnostics"))
        errors = [
            (str(item.get("file", "")), _pyright_line(item))
            for item in (as_object("basedpyright", d) for d in diagnostics)
            if item.get("severity") == "error"
        ]
        counted("basedpyright", run, len(errors), FOUND_ONE)
        return sum(
            1 for path, line in errors if _is_python_test(path) == tests and (fork is None or fork.owns(path, line))
        )

    return measure


def _pyright_line(item: dict[str, object]) -> int | None:
    """Read a basedpyright diagnostic's 1-based line; its range counts from 0."""
    span = item.get("range")
    start = span.get("start") if is_object(span) else None
    line = line_of(start.get("line")) if is_object(start) else None
    return None if line is None else line + 1


def ruff_findings(run: ToolRun, fork: Fork | None = None) -> int:
    """Count ruff check --output-format json entries, one per finding."""
    entries = [as_object("ruff", e) for e in as_array("ruff", as_json("ruff", run.output))]
    count = counted("ruff", run, len(entries), FOUND_ONE)
    if fork is None:
        return count
    places = ((str(e.get("filename", "")), e.get("location")) for e in entries)
    return owned_count(fork, ((path, line_of(at.get("row")) if is_object(at) else None) for path, at in places))


VULTURE_AT = re.compile(r"^(.+?):(\d+):")


def vulture_findings(run: ToolRun, fork: Fork | None = None) -> int:
    """Count vulture --min-confidence 80 findings, one a line; it exits 3 when it found any."""
    lines = [line for line in run.output.splitlines() if line.strip()]
    count = counted("vulture", run, len(lines), FOUND_VULTURE)
    if fork is None:
        return count
    places = (VULTURE_AT.match(line) for line in lines)
    return owned_count(fork, ((m.group(1), int(m.group(2))) if m else ("", None) for m in places))


PYTHON_COVERAGE = "python coverage"


def python_line_coverage(run: ToolRun, fork: Fork | None = None) -> float:
    """Divide covered_lines by num_statements from the totals of pytest-cov `--cov-report=json`.

    In fork mode, the executed and missing lines of each file that are the fork's own.
    """
    data = as_object(PYTHON_COVERAGE, as_json(PYTHON_COVERAGE, run.output))
    if fork is None:
        totals = as_object(PYTHON_COVERAGE, data.get("totals"))
        return percent(
            as_int(PYTHON_COVERAGE, totals.get("covered_lines")), as_int(PYTHON_COVERAGE, totals.get("num_statements"))
        )
    covered = missed = 0
    for path, entry in as_object(PYTHON_COVERAGE, data.get("files")).items():
        report = as_object(PYTHON_COVERAGE, entry)
        executed = as_array(PYTHON_COVERAGE, report.get("executed_lines"))
        missing = as_array(PYTHON_COVERAGE, report.get("missing_lines"))
        covered += owned_count(fork, ((path, line_of(n)) for n in executed))
        missed += owned_count(fork, ((path, line_of(n)) for n in missing))
    return percent(covered, covered + missed)


# ---- shell -------------------------------------------------------------------------------------------------------
def shellcheck_findings(run: ToolRun, fork: Fork | None = None) -> int:
    """Count shellcheck -f json1 comments; a repo with no scripts saves an empty output and status 0."""
    if not run.output.strip():
        return counted("shellcheck", run, 0, FOUND_ONE)
    data = as_object("shellcheck", as_json("shellcheck", run.output))
    comments = [as_object("shellcheck", c) for c in as_array("shellcheck", data.get("comments"))]
    count = counted("shellcheck", run, len(comments), FOUND_ONE)
    if fork is None:
        return count
    return owned_count(fork, ((str(c.get("file", "")), line_of(c.get("line"))) for c in comments))


JS_BUILD = "js-build"


def stale_built_scripts(run: ToolRun) -> int:
    """Count the built scripts `git diff --exit-code --name-only` lists after a rebuild; it exits 1 with any."""
    return counted(JS_BUILD, run, sum(1 for line in run.output.splitlines() if line.strip()), FOUND_ONE)


# ---- source scans ------------------------------------------------------------------------------------------------
SCAN = "scan"
SKIPPED_DIRS = ("vendor/", "node_modules/", "js/", "dist/", "l10n/", ".git/")
PHP_SUPPRESSION = re.compile(
    r"@phpstan-ignore|@psalm-suppress|@codeCoverageIgnore|phpcs:ignore|phpcs:disable|@noinspection"
)
PHP_SILENCE = re.compile(r"(?<![\w'\"@])@\s*\\?[A-Za-z_][\w\\]*\s*\(")
PY_SUPPRESSION = re.compile(r"#\s*type:\s*ignore|#\s*pyright:\s*ignore|#\s*noqa|#\s*pragma:\s*no\s*cover")
SH_SUPPRESSION = re.compile(r"#\s*shellcheck\s+disable")
TS_SUPPRESSION = re.compile(
    r"eslint-disable|@ts-ignore|@ts-expect-error|@ts-nocheck|biome-ignore|stylelint-disable|(?:istanbul|c8|v8) ignore"
)
TODO = re.compile(r"\b(?:TODO|FIXME|XXX)\b")
TODO_DRY = re.compile(r"\bTODO\(dry\)")
TODO_LINK = re.compile(r"#\d+|https?://")
IMPORTANT = re.compile(r"!important")
RAW_COLOUR = re.compile(r"#[0-9a-fA-F]{3,8}\b|\b(?:rgb|rgba|hsl|hsla)\(")
CUSTOM_PROPERTY = re.compile(r"^\s*--[\w-]+\s*:")
STYLE_OPEN = re.compile(r"<style\b")
STYLE_CLOSE = re.compile(r"</style>")
SCRIPT_SUFFIXES = (".js", ".jsx", ".mjs", ".cjs")
STYLE_SUFFIXES = (".css", ".scss", ".less")
CODE_SUFFIXES = (".php", ".ts", ".vue", *STYLE_SUFFIXES, ".py", ".sh", ".volt", *SCRIPT_SUFFIXES)
# The engine and its tests hold every marker as data, so they are the only code the scan leaves out.
ENGINE_FILES = ("tools/ratchet.py", "tools/test_ratchet.py")
# Hand-written scripts: a Nextcloud app's and an OPNsense plugin's src/, a FreePBX module's assets/ and, for the user
# portal, ucp/assets/ (js/ is built).
SCRIPT_ROOTS = ("src/", "assets/", "ucp/assets/")
# A FreePBX module and an OPNsense plugin are installed as their repositories stand, so their built scripts are
# committed. Each one's source is at a fixed path: assets/js/<name>.js from src/admin/<name>.ts,
# ucp/assets/js/<name>.js from src/ucp/<name>.ts, and an OPNsense dashboard widget,
# src/opnsense/www/js/widgets/<name>.js, from widgets/<name>.ts.
BUILT_SCRIPT = re.compile(r"(assets/js|ucp/assets/js|src/opnsense/www/js/widgets)/([^/]+)\.js")
BUILT_FROM = {"assets/js": "src/admin", "ucp/assets/js": "src/ucp", "src/opnsense/www/js/widgets": "widgets"}
# Where a source file needs a test of its own: src/, and the TypeScript of OPNsense widgets.
TESTED_ROOTS = ("src/", "widgets/")
BUILT_SCRIPTS = "built_scripts"
# Where every PHP file must have an <X>Test: a Nextcloud app's lib/, an OPNsense plugin's MVC tree.
PHP_CLASS_ROOTS = ("lib/", "src/opnsense/mvc/app/")
# Where a PHP file that declares a class X must have an XTest: a FreePBX module's root, providers/, adaptor/
# and ucp/.
PHP_DECLARED_ROOTS = ("providers/", "adaptor/", "ucp/")
PHP_DECLARATION = re.compile(r"^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|trait|enum)\s+(\w+)", re.MULTILINE)
SCAN_METRICS = (
    "suppressions",
    "unlinked_todos",
    "dry_todos",
    "css_important",
    "raw_colours",
    "js_source_files",
    "untested_php_classes",
    "untested_vue_components",
    "untested_ts_modules",
    "untested_python_modules",
)


def tracked_files(root: Path) -> list[str]:
    """List the repository's own tracked files."""
    listing = subprocess.run(["git", "-C", str(root), "ls-files"], check=True, capture_output=True, text=True)
    return [p for p in listing.stdout.splitlines() if p and not p.startswith(SKIPPED_DIRS)]


def _is_comment(line: str) -> bool:
    return line.lstrip().startswith(("*", "/", "#"))


def _style_lines(path: str, lines: list[str]) -> list[tuple[int, str]]:
    numbered = list(enumerate(lines, 1))
    if path.endswith(STYLE_SUFFIXES):
        return numbered
    if not path.endswith(".vue"):
        return []
    inside = False
    kept: list[tuple[int, str]] = []
    for number, line in numbered:
        if STYLE_OPEN.search(line):
            inside = True
            continue
        if STYLE_CLOSE.search(line):
            inside = False
        elif inside:
            kept.append((number, line))
    return kept


def _is_test(path: str) -> bool:
    return path.startswith(("tests/", "src/__tests__/")) or ".test." in path or ".spec." in path


def _suppressions(path: str, line: str) -> int:
    """Count the checks a line switches off: at most one marker, plus PHP's error-silencing operator."""
    marker = (
        PHP_SUPPRESSION.search(line)
        or TS_SUPPRESSION.search(line)
        or (path.endswith(".py") and PY_SUPPRESSION.search(line))
        or (path.endswith(".sh") and SH_SUPPRESSION.search(line))
    )
    silenced = path.endswith(".php") and not _is_comment(line) and PHP_SILENCE.search(line)
    return int(bool(marker)) + int(bool(silenced))


# Suffix, the stem its test file must have, and the metric a file without one counts towards.
TEST_RULES = (
    (".vue", "{}", "untested_vue_components"),
    (".ts", "{}", "untested_ts_modules"),
    (".py", "test_{}", "untested_python_modules"),
)


def _untested_declaration(path: str, text: str, test_stems: set[str]) -> bool:
    """Whether a FreePBX module's PHP file declares a class that has no test."""
    if not path.endswith(".php") or ("/" in path and not path.startswith(PHP_DECLARED_ROOTS)):
        return False
    return any(f"{name}Test" not in test_stems for name in PHP_DECLARATION.findall(text))


def _untested(path: str, text: str, test_stems: set[str]) -> str | None:
    """Name the metric a source file with no test of its own counts towards, if any."""
    name, stem = Path(path).name, Path(path).stem
    if path.startswith(PHP_CLASS_ROOTS) and name.endswith(".php"):
        return None if f"{stem}Test" in test_stems else "untested_php_classes"
    if _untested_declaration(path, text, test_stems):
        return "untested_php_classes"
    if not path.startswith(TESTED_ROOTS) or name.endswith(".d.ts") or name == "__init__.py":
        return None
    for suffix, pattern, metric in TEST_RULES:
        if name.endswith(suffix) and pattern.format(stem) not in test_stems:
            return metric
    return None


def built_scripts(paths: list[str]) -> set[str]:
    """Return the committed scripts whose TypeScript source is tracked too: build output, not code of ours."""
    tracked = set(paths)
    matches = (BUILT_SCRIPT.fullmatch(path) for path in paths)
    return {m.group() for m in matches if m and f"{BUILT_FROM[m.group(1)]}/{m.group(2)}.ts" in tracked}


def _count_lines(path: str, lines: list[str], fork: Fork | None, counts: dict[str, int]) -> None:
    """Add one file's line findings to `counts`; in fork mode, only those on the fork's own lines."""
    for number, line in enumerate(lines, 1):
        if fork is not None and not fork.owns(path, number):
            continue
        counts["suppressions"] += _suppressions(path, line)
        if TODO_DRY.search(line):
            counts["dry_todos"] += 1
        elif TODO.search(line) and not TODO_LINK.search(line):
            counts["unlinked_todos"] += 1
    for number, line in _style_lines(path, lines):
        if fork is not None and not fork.owns(path, number):
            continue
        counts["css_important"] += len(IMPORTANT.findall(line))
        if not CUSTOM_PROPERTY.match(line):
            counts["raw_colours"] += len(RAW_COLOUR.findall(line))


def scan(root: Path, paths: list[str], fork: Fork | None = None) -> dict[str, int]:
    """Count the source-scan metrics over `paths`, relative to `root`, and the built scripts they leave out.

    In fork mode the line metrics count only the fork's own lines, and the file metrics only the files it added.
    """
    built = built_scripts(paths)
    counts: dict[str, int] = {BUILT_SCRIPTS: len(built)}
    counts.update((name, 0) for name in SCAN_METRICS)
    test_stems = {Path(p).name.split(".")[0] for p in paths if _is_test(p)}
    for path in paths:
        if not path.endswith(CODE_SUFFIXES) or path in ENGINE_FILES or path in built:
            continue
        if fork is not None and not fork.touches(path):
            continue
        text = (root / path).read_text(encoding="utf-8", errors="replace")
        _count_lines(path, text.splitlines(), fork, counts)
        if fork is not None and not fork.owns(path, None):
            continue
        if path.startswith(SCRIPT_ROOTS) and path.endswith(SCRIPT_SUFFIXES):
            counts["js_source_files"] += 1
        untested = None if _is_test(path) else _untested(path, text, test_stems)
        if untested is not None:
            counts[untested] += 1
    return counts


def scan_metric(name: str) -> Callable[[ToolRun], int]:
    """Read one counter from the source scan's output."""

    def measure(run: ToolRun) -> int:
        if run.status not in CLEAN:
            fail(SCAN, f"exited {run.status}")
        return as_int(SCAN, as_object(SCAN, as_json(SCAN, run.output)).get(name))

    return measure


# ---- the metric table --------------------------------------------------------------------------------------------
def whole(measure: Callable[[ToolRun], Number]) -> Callable[[ToolRun, Fork | None], Number]:
    """Measure a tool's output as it stands in fork mode too: it has no lines, so ci.sh scopes what the tool reads."""

    def measured(run: ToolRun, _fork: Fork | None) -> Number:
        return measure(run)

    return measured


@dataclass(frozen=True)
class Metric:
    """One ratcheted number: the tool it comes from, when it runs and which way it may move."""

    name: str
    tool: str
    phase: Phase
    direction: Direction
    measure: Callable[[ToolRun, Fork | None], Number]
    description: str


METRICS: tuple[Metric, ...] = (
    Metric("phpstan_errors", "phpstan", "fast", "decrease", phpstan_errors, "PHPStan level max errors (PHP §4)"),
    Metric(
        "php_dead_code", "phpstan", "fast", "decrease", php_dead_code, "unused PHP classes, methods, constants (PHP §3)"
    ),
    Metric(
        "psalm_type_coverage",
        "psalm",
        "fast",
        "increase",
        whole(psalm_type_coverage),
        "Psalm inferred-type coverage % (PHP §4)",
    ),
    Metric("tsc_errors", "vue-tsc", "fast", "decrease", tsc_errors, "vue-tsc --noEmit errors (TS §3)"),
    Metric(
        "type_coverage", "type-coverage", "fast", "increase", whole(type_coverage), "type-coverage --strict % (TS §3)"
    ),
    Metric(
        "eslint_warnings",
        "eslint",
        "fast",
        "decrease",
        eslint_warnings,
        "ESLint warnings; errors fail hard (TS §3, §5)",
    ),
    Metric("biome_diagnostics", "biome", "fast", "decrease", biome_diagnostics, "Biome lint diagnostics (TS §4)"),
    Metric("stylelint_warnings", "stylelint", "fast", "decrease", stylelint_warnings, "stylelint warnings (TS §3)"),
    Metric(
        "knip_findings", "knip", "fast", "decrease", knip_findings, "unused files, exports and dependencies (TS §3)"
    ),
    Metric(
        "depcruise_violations",
        "depcruise",
        "fast",
        "decrease",
        depcruise_violations,
        "dependency-graph violations (TS §3)",
    ),
    Metric(
        "python_type_errors",
        "basedpyright",
        "fast",
        "decrease",
        pyright_errors(tests=False),
        "basedpyright --strict errors outside tests (Python)",
    ),
    Metric(
        "python_test_type_errors",
        "basedpyright",
        "fast",
        "decrease",
        pyright_errors(tests=True),
        "basedpyright --strict errors in tests (Python)",
    ),
    Metric("ruff_findings", "ruff", "fast", "decrease", ruff_findings, "ruff check findings (Python)"),
    Metric(
        "python_dead_code",
        "vulture",
        "fast",
        "decrease",
        vulture_findings,
        "vulture findings at confidence 80 (Python)",
    ),
    Metric(
        "shellcheck_findings",
        "shellcheck",
        "fast",
        "decrease",
        shellcheck_findings,
        "shellcheck findings in tracked scripts",
    ),
    Metric(
        "stale_built_scripts",
        JS_BUILD,
        "fast",
        "decrease",
        whole(stale_built_scripts),
        "committed builds that differ from a rebuild of their source (TS §3)",
    ),
    *(
        Metric(n, SCAN, "fast", "decrease", whole(scan_metric(n)), f"source scan: {n.replace('_', ' ')}")
        for n in SCAN_METRICS
    ),
    Metric(
        "php_tests",
        "phpunit-junit",
        "slow",
        "increase",
        whole(junit_test_count("phpunit")),
        "PHPUnit test count; a failure fails hard (PHP §10)",
    ),
    Metric(
        "php_line_coverage",
        "phpunit-clover",
        "slow",
        "increase",
        clover_line_coverage,
        "PHPUnit line coverage % (PHP §10)",
    ),
    Metric(
        "js_tests",
        "vitest-junit",
        "slow",
        "increase",
        whole(junit_test_count("vitest")),
        "Vitest test count; a failure fails hard (Vue §5)",
    ),
    Metric(
        "js_line_coverage",
        "vitest-coverage",
        "slow",
        "increase",
        vitest_line_coverage,
        "Vitest line coverage % (Vue §5)",
    ),
    Metric(
        "python_tests",
        "pytest-junit",
        "slow",
        "increase",
        whole(junit_test_count("pytest")),
        "pytest test count; a failure fails hard (Python)",
    ),
    Metric(
        "python_line_coverage",
        "pytest-coverage",
        "slow",
        "increase",
        python_line_coverage,
        "pytest line coverage % (Python)",
    ),
)


# ---- judging -----------------------------------------------------------------------------------------------------
Verdict = Literal["hold", "improved", "seed", "regressed"]


def best(metric: Metric) -> Number:
    """Return the value at which a metric is locked."""
    return 0 if metric.direction == "decrease" else PERFECT_PERCENT


def judge(metric: Metric, value: Number, baseline: Number | None) -> Verdict:
    """Compare a measured value with its baseline."""
    if baseline is None:
        return "seed"
    if value == baseline:
        return "hold"
    worse = value > baseline if metric.direction == "decrease" else value < baseline
    return "regressed" if worse else "improved"


def load_baseline(path: Path) -> dict[str, Number]:
    """Read the tracked baseline; a repo without one has no baselines yet."""
    if not path.is_file():
        return {}
    data = as_object("baseline", as_json("baseline", path.read_text(encoding="utf-8")))
    baseline: dict[str, Number] = {}
    for key, value in data.items():
        if isinstance(value, bool) or not isinstance(value, int | float):
            fail("baseline", f"{key} is not a number")
        baseline[key] = value
    return baseline


def require_js_build(measure_dir: Path) -> None:
    """Fail when the scan left built scripts out and nothing rebuilt them: a hand-edited one would go unseen."""
    if not (measure_dir / f"{SCAN}.rc").is_file() or (measure_dir / f"{JS_BUILD}.rc").is_file():
        return
    built = scan_metric(BUILT_SCRIPTS)(read_run(measure_dir, SCAN))
    if built:
        fail(JS_BUILD, f"did not run, but {built} committed scripts are built from TypeScript")


def check(phase: Phase, measure_dir: Path, baseline_file: Path, verdict_file: Path) -> int:
    """Judge one phase's metrics and append the verdicts."""
    require_js_build(measure_dir)
    baseline = load_baseline(baseline_file)
    fork = load_fork(measure_dir)
    if fork is not None:
        print(f"ratchet {phase}: fork mode, the fork's own lines in {len(fork.lines)} files")
    regressions: list[str] = []
    with verdict_file.open("a", encoding="utf-8") as verdicts:
        for metric in (m for m in METRICS if m.phase == phase):
            if not (measure_dir / f"{metric.tool}.rc").is_file():
                if metric.name in baseline:
                    fail(metric.name, f"in the baseline, but {metric.tool} did not run")
                print(f"ratchet {phase} {metric.name}: not measured here ({metric.tool} not run)")
                continue
            value = metric.measure(read_run(measure_dir, metric.tool), fork)
            verdict = judge(metric, value, baseline.get(metric.name))
            print(f"ratchet {phase} {metric.name}: {value} (baseline {baseline.get(metric.name)}) {verdict}")
            verdicts.write(json.dumps({"metric": metric.name, "value": value, "verdict": verdict}) + "\n")
            if verdict == "regressed":
                regressions.append(metric.name)
    if regressions:
        print(f"ratchet: REGRESSED {', '.join(regressions)}", file=sys.stderr)
        return EXIT_REGRESSION
    return 0


def final(verdict_file: Path, baseline_file: Path) -> int:
    """Fail when the committed baseline is not the measured one."""
    baseline = load_baseline(baseline_file)
    known = {m.name for m in METRICS}
    rows = [
        as_object("verdicts", json.loads(line))
        for line in verdict_file.read_text(encoding="utf-8").splitlines()
        if line
    ]
    updated = {k: v for k, v in baseline.items() if k in known}
    stale = any(k not in known for k in baseline)
    for row in rows:
        if row.get("verdict") in {"seed", "improved"}:
            value = row.get("value")
            if isinstance(value, int | float) and not isinstance(value, bool):
                updated[str(row.get("metric"))] = value
                stale = True
    if not stale:
        print("ratchet: baseline current")
        return 0
    print("ratchet: baseline is stale; commit this .ratchet-baseline.json, then re-run the gate")
    print(BEGIN)
    print(json.dumps(dict(sorted(updated.items())), indent=2))
    print(END)
    return EXIT_STALE


def helper(argv: list[str]) -> int:
    """Run one of the subcommands ci.sh uses to measure: scan, forklines and files."""
    match argv:
        case ["scan", root, out_file]:
            Path(out_file).write_text(json.dumps(scan(Path(root), tracked_files(Path(root)))), encoding="utf-8")
            return 0
        case ["scan", root, out_file, fork_file]:
            counts = scan(Path(root), tracked_files(Path(root)), read_fork(Path(fork_file)))
            Path(out_file).write_text(json.dumps(counts), encoding="utf-8")
            return 0
        case ["forklines", root, base, out_file]:
            return fork_lines(Path(root), base, Path(out_file))
        case ["files", fork_file, suffix, ("all" | "added") as which]:
            for path in fork_files(read_fork(Path(fork_file)), suffix, which):
                print(path)
            return 0
        case _:
            print(__doc__, file=sys.stderr)
            return EXIT_USAGE


def main(argv: list[str]) -> int:
    """Run one subcommand."""
    try:
        match argv:
            case ["check", ("fast" | "slow") as phase, measure_dir, baseline, verdicts]:
                return check(phase, Path(measure_dir), Path(baseline), Path(verdicts))
            case ["final", verdicts, baseline]:
                return final(Path(verdicts), Path(baseline))
            case _:
                return helper(argv)
    except HardFailureError as failure:
        print(f"ratchet: FAILED {failure}", file=sys.stderr)
        return EXIT_REGRESSION
    except ToolError as failure:
        print(f"ratchet: TOOL FAILED {failure}", file=sys.stderr)
        return EXIT_TOOL


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
