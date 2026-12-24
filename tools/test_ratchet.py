#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Unit tests for tools/ratchet.py: every parser, the judge, and the baseline round trip.

Run first in the fast tier (`python3 -I tools/test_ratchet.py`), so a broken parser can never pass a gate. That run
has only the standard library, so the tests are plain functions with plain asserts: pytest collects them in the slow
tier, and `main` runs them without it.
"""

from __future__ import annotations

import json
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import TYPE_CHECKING

sys.path.insert(0, str(Path(__file__).resolve().parent))

import ratchet as r

if TYPE_CHECKING:
    from collections.abc import Callable

FAILING_FILES = 3
DECREASE = next(m for m in r.METRICS if m.name == "phpstan_errors")
INCREASE = next(m for m in r.METRICS if m.name == "php_line_coverage")


def run(output: str, status: int = 0) -> r.ToolRun:
    """Build one tool's saved run."""
    return r.ToolRun(output, status)


def run_json(body: object, status: int = 0) -> r.ToolRun:
    """Build the saved run of a tool that prints JSON."""
    return run(json.dumps(body), status)


def phpstan(messages: list[dict[str, object]], status: int | None = None) -> r.ToolRun:
    """Build a PHPStan run holding `messages`, with the exit status PHPStan gives unless one is named."""
    totals: dict[str, object] = {"errors": 0, "file_errors": len(messages)}
    files: dict[str, object] = {"lib/A.php": {"messages": messages}}
    body: dict[str, object] = {"totals": totals, "files": files, "errors": []}
    return run_json(body, (1 if messages else 0) if status is None else status)


def refused(error: type[Exception], call: Callable[[], object]) -> bool:
    """Whether `call` raises `error`."""
    try:
        call()
    except error:
        return True
    return False


def tool_error(call: Callable[[], object]) -> bool:
    """Whether `call` reports that a tool gave no measurement."""
    return refused(r.ToolError, call)


def scanned(files: dict[str, str], fork: r.Fork | None = None) -> dict[str, int]:
    """Scan `files`, written to a throwaway tree; with `fork`, in fork mode."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        for path, text in files.items():
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text(text, encoding="utf-8")
        return r.scan(root, list(files), fork)


def git(root: Path, *arguments: str) -> str:
    """Run git in `root` as a throwaway identity, and return what it printed."""
    command = ["git", "-c", "user.name=Demo", "-c", "user.email=demo@example.com", "-C", str(root), *arguments]
    return subprocess.run(command, check=True, capture_output=True, text=True).stdout.strip()


# A fork of an upstream app: it added lib/New.php, src/new.ts and tools/x.py, and changed line 3 of the others.
FORK = r.Fork(
    "/w/repo",
    {
        "lib/New.php": None,
        "lib/A.php": frozenset({3}),
        "src/a.ts": frozenset({3}),
        "src/b.vue": None,
        "src/new.ts": None,
        "src/old.ts": frozenset({3}),
        "css/a.css": frozenset({3}),
        "tools/x.py": frozenset({3, 4}),
        "s.sh": frozenset({3}),
        "vendor/x/V.php": None,
    },
)


def save(measure: Path, name: str, output: str, status: int = 0) -> None:
    """Save a tool's output and status the way tools/ci.sh does."""
    measure.mkdir(exist_ok=True)
    (measure / f"{name}.out").write_text(output, encoding="utf-8")
    (measure / f"{name}.rc").write_text(str(status), encoding="utf-8")


# ---- PHP ---------------------------------------------------------------------------------------------------------
def test_phpstan_splits_dead_code() -> None:
    """Dead code is its own metric, not an error."""
    tool = phpstan([{"identifier": "argument.type"}, {"identifier": "shipmonk.deadMethod"}, {"message": "x"}])
    assert (r.phpstan_errors(tool), r.php_dead_code(tool)) == (2, 1)
    assert r.phpstan_errors(phpstan([])) == 0


def test_phpstan_must_agree_with_itself() -> None:
    """A status or a total that contradicts the messages is a failed run."""
    assert tool_error(lambda: r.phpstan_errors(phpstan([], status=1)))
    assert tool_error(lambda: r.phpstan_errors(phpstan([{"identifier": "a"}], status=0)))
    totals: dict[str, object] = {"file_errors": FAILING_FILES}
    files: dict[str, object] = {"a": {"messages": [{"message": "x"}]}}
    short: dict[str, object] = {"totals": totals, "files": files, "errors": []}
    assert tool_error(lambda: r.phpstan_errors(run_json(short, 1)))
    general: dict[str, object] = {"totals": {"file_errors": 0}, "files": {}, "errors": ["pattern was not matched"]}
    assert tool_error(lambda: r.phpstan_errors(run_json(general, 1)))


def test_psalm_coverage() -> None:
    """Psalm's coverage line is read, and a tree with nothing to infer is complete."""
    assert r.psalm_type_coverage(run("Psalm was able to infer types for 98.1234% of the codebase", 2)) == 98.12
    assert r.psalm_type_coverage(run("No files analyzed")) == r.PERFECT_PERCENT
    assert r.psalm_type_coverage(run("Psalm was unable to infer types in the codebase")) == r.PERFECT_PERCENT


def test_psalm_without_a_measurement() -> None:
    """A crash, and errors that hide the coverage, are failed runs."""
    blind = run("4 errors. Psalm was unable to infer types in the codebase", 2)
    assert tool_error(lambda: r.psalm_type_coverage(blind))
    assert tool_error(lambda: r.psalm_type_coverage(run("crash", 255)))
    assert tool_error(lambda: r.psalm_type_coverage(run("nothing useful")))


def test_clover() -> None:
    """Clover's project totals give the coverage, and class-level metrics are ignored."""
    project = '<metrics statements="200" coveredstatements="150"/>'
    nested = f'<coverage><project><file><metrics statements="9"/></file>{project}</project></coverage>'
    assert r.clover_line_coverage(run(nested)) == 75.0
    empty = '<coverage><project><metrics statements="0" coveredstatements="0"/></project></coverage>'
    assert r.clover_line_coverage(run(empty)) == r.PERFECT_PERCENT


def test_clover_that_cannot_be_read() -> None:
    """Broken XML and a report with no totals are failed runs."""
    assert tool_error(lambda: r.clover_line_coverage(run("<bad")))
    assert tool_error(lambda: r.clover_line_coverage(run("<coverage/>")))


def test_junit() -> None:
    """Top-level suites are summed, nested ones are not counted twice, and a failure is hard."""
    nested = '<testsuite tests="4"><testsuite tests="4"/></testsuite>'
    count = r.junit_test_count("phpunit")
    assert count(run(f'<testsuites>{nested}<testsuite tests="3"/></testsuites>')) == 7
    assert count(run('<testsuite tests="2"/>')) == 2


def test_junit_failures() -> None:
    """A failing test is a hard failure, and output that is no report is a failed run."""
    count = r.junit_test_count("phpunit")
    failing = '<testsuites><testsuite tests="2" failures="1"/></testsuites>'
    assert refused(r.HardFailureError, lambda: count(run(failing)))
    assert tool_error(lambda: count(run("Fatal error")))
    entity = '<!DOCTYPE t [<!ENTITY a "b">]><testsuite tests="1"/>'
    assert tool_error(lambda: count(run(entity)))


# ---- TypeScript and Vue ------------------------------------------------------------------------------------------
def test_tsc() -> None:
    """Compiler errors are counted, and a crash is not a clean run."""
    assert r.tsc_errors(run("src/a.ts(1,1): error TS2322: x\nsrc/b.vue(2,2): error TS7006: y\n", 2)) == 2
    assert r.tsc_errors(run("")) == 0
    assert tool_error(lambda: r.tsc_errors(run("", 134)))


def test_type_coverage() -> None:
    """The summary line gives the percentage, and a run without one is a failed run."""
    assert r.type_coverage(run("(990 / 1000) 99.00%")) == 99.0
    assert tool_error(lambda: r.type_coverage(run("(1 / 2) 50%", 1)))
    assert tool_error(lambda: r.type_coverage(run("no summary")))


def test_eslint() -> None:
    """Warnings are ratcheted and errors fail hard."""
    clean = [{"errorCount": 0, "warningCount": 2}, {"errorCount": 0, "warningCount": 1}]
    assert r.eslint_warnings(run_json(clean)) == 3
    assert refused(r.HardFailureError, lambda: r.eslint_warnings(run_json([{"errorCount": 1, "warningCount": 0}], 1)))


def test_eslint_status() -> None:
    """A failing status with nothing reported is a failed run."""
    assert tool_error(lambda: r.eslint_warnings(run("[]", 1)))


def test_biome() -> None:
    """Every diagnostic counts, and a status Biome never uses is a failed run."""
    assert r.biome_diagnostics(run('{"diagnostics": [{}, {}]}', 1)) == 2
    assert r.biome_diagnostics(run('{"diagnostics": [{}]}')) == 1
    assert tool_error(lambda: r.biome_diagnostics(run("{}", 2)))


def test_stylelint() -> None:
    """Every warning counts, and a configuration error is a failed run."""
    assert r.stylelint_warnings(run('[{"warnings": [{}, {}]}, {"warnings": []}]', 2)) == 2
    assert tool_error(lambda: r.stylelint_warnings(run("[]", 78)))


def test_knip() -> None:
    """Unused files, exports and dependencies all count."""
    issue: dict[str, object] = {"file": "src/a.ts", "exports": [{}, {}], "types": [], "dependencies": [{}]}
    assert r.knip_findings(run_json({"files": ["src/x.ts"], "issues": [issue]}, 1)) == 4
    assert r.knip_findings(run_json({"files": [], "issues": []})) == 0


def test_depcruise() -> None:
    """Every violation counts, and a failing status with none is a failed run."""
    assert r.depcruise_violations(run('{"summary": {"violations": [{}]}}', 1)) == 1
    assert tool_error(lambda: r.depcruise_violations(run_json({"summary": {"violations": []}}, 1)))


def test_vitest_coverage() -> None:
    """The total gives the line coverage."""
    assert r.vitest_line_coverage(run_json({"total": {"lines": {"covered": 9, "total": 10}}})) == 90.0


# ---- Python and shell --------------------------------------------------------------------------------------------
def test_pyright_splits_tests() -> None:
    """Errors in tests and in source are separate metrics, and warnings are neither."""
    diagnostics = [
        {"file": "/w/src/opnsense/scripts/a.py", "severity": "error"},
        {"file": "/w/tests/test_a.py", "severity": "error"},
        {"file": "/w/tools/ratchet.py", "severity": "warning"},
    ]
    tool = run_json({"generalDiagnostics": diagnostics}, 1)
    assert r.pyright_errors(tests=False)(tool, None) == 1
    assert r.pyright_errors(tests=True)(tool, None) == 1
    assert r.pyright_errors(tests=False)(run_json({"generalDiagnostics": []}), None) == 0
    assert tool_error(lambda: r.pyright_errors(tests=False)(run_json({"generalDiagnostics": []}, 1), None))


def test_ruff() -> None:
    """Every finding counts, and a status that contradicts them is a failed run."""
    assert r.ruff_findings(run("[{}, {}]", 1)) == 2
    assert r.ruff_findings(run("[]")) == 0
    assert tool_error(lambda: r.ruff_findings(run("[]", 2)))


def test_vulture() -> None:
    """Every finding counts, and a failing status with none is a failed run."""
    assert r.vulture_findings(run("a.py:1: unused import 'x' (90% confidence)\n", 3)) == 1
    assert r.vulture_findings(run("")) == 0
    assert tool_error(lambda: r.vulture_findings(run("", 1)))


def test_python_coverage() -> None:
    """The totals give the line coverage, and a tree with no statements is complete."""
    assert r.python_line_coverage(run_json({"totals": {"covered_lines": 3, "num_statements": 4}})) == 75.0
    assert r.python_line_coverage(run_json({"totals": {"covered_lines": 0, "num_statements": 0}})) == 100.0


def test_shellcheck() -> None:
    """No scripts is clean, and no output with a failing status is not."""
    assert r.shellcheck_findings(run('{"comments": [{}, {}]}', 1)) == 2
    assert r.shellcheck_findings(run_json({"comments": []})) == 0
    assert r.shellcheck_findings(run("")) == 0
    assert tool_error(lambda: r.shellcheck_findings(run("", 1)))


def test_stale_built_scripts() -> None:
    """Every script git lists is stale, and a list that disagrees with git's exit status is not a measurement."""
    assert r.stale_built_scripts(run("assets/js/queue.js\nucp/assets/js/global.js\n", 1)) == 2
    assert r.stale_built_scripts(run("")) == 0
    assert tool_error(lambda: r.stale_built_scripts(run("", 128)))


# ---- source scans ------------------------------------------------------------------------------------------------
def test_scan_suppressions_and_todos() -> None:
    """Markers, silenced calls and unlinked TODOs are counted, and prose in comments is not."""
    php = (
        "<?php\n// @phpstan-ignore-next-line\n$x = @file_get_contents('a');\n/** @param int $a */\n"
        "// TODO tidy\n// TODO #12 linked\n// TODO(dry) share\n"
    )
    counts = scanned(
        {
            "lib/A.php": php,
            "tests/ATest.php": "<?php\n",
            "src/b.ts": "// eslint-disable-next-line\nexport const b = 1\n",
            "src/__tests__/b.test.ts": "",
            "README.md": "TODO not code\n",
            "tools/ratchet.py": "# TODO the engine holds markers as data\n",
            "tools/x.py": "y = 1  # noqa\n",
        }
    )
    assert (counts["suppressions"], counts["unlinked_todos"], counts["dry_todos"]) == (4, 1, 1)
    assert (counts["untested_php_classes"], counts["untested_ts_modules"]) == (0, 0)


def test_scan_css() -> None:
    """Raw colours count outside custom properties only, in stylesheets and in a component's style block."""
    style = ":root {\n  --brand: #fff;\n}\n.a { color: #000 !important; background: rgb(0,0,0); }\n"
    vue = f"<template><p/></template>\n<style scoped>\n{style}</style>\n"
    counts = scanned({"src/A.vue": vue, "css/b.css": ".b { color: #abc; }\n"})
    assert (counts["css_important"], counts["raw_colours"], counts["untested_vue_components"]) == (1, 3, 1)


def test_scan_test_symmetry() -> None:
    """A class or module without a test counts, and a declaration file does not."""
    counts = scanned({"lib/Svc/Thing.php": "<?php\n", "src/legacy.js": "", "src/types.d.ts": "", "src/use.ts": ""})
    assert (counts["untested_php_classes"], counts["js_source_files"], counts["untested_ts_modules"]) == (1, 1, 1)


def test_scan_freepbx_tree() -> None:
    """A FreePBX module keeps classes at its root, in providers/, adaptor/ and ucp/, and its scripts in two assets/."""
    counts = scanned(
        {
            "Queue.class.php": "<?php\nclass Queue extends FreePBX_Helpers\n{\n}\n",
            "Backup.php": "<?php\nclass Backup\n{\n}\n",
            "page.queue.php": "<?php\n// the class is elsewhere\necho 1;\n",
            "views/form.php": "<?php\nclass Elsewhere\n{\n}\n",
            "providers/provider-Acme.php": "<?php\nfinal class Acme extends providerBase\n{\n}\n",
            "adaptor/Queue.class.php": "<?php\nabstract class QueueAdaptor\n{\n}\n",
            "ucp/Portal.class.php": "<?php\nfinal class Portal extends Modules\n{\n}\n",
            "ucp/views/widget.php": "<?php\necho 1;\n",
            "assets/js/queue.js": "",
            "ucp/assets/js/global.js": "",
            "assets/less/queue.less": ".a { color: #fff; }\n",
            "tests/QueueTest.php": "<?php\n",
        }
    )
    assert (counts["untested_php_classes"], counts["js_source_files"], counts["raw_colours"]) == (4, 2, 1)


def test_scan_built_scripts() -> None:
    """A committed script with its TypeScript source at the fixed path is build output; any other still counts."""
    counts = scanned(
        {
            "assets/js/queue.js": "// TODO tidy\n",
            "src/admin/queue.ts": "// TODO tidy\n",
            "ucp/assets/js/global.js": "",
            "src/ucp/global.ts": "",
            "tests/global.test.ts": "",
            "assets/js/legacy.js": "",
            "src/ucp/legacy.ts": "",
            "assets/js/lib/queue.js": "",
            "src/opnsense/www/js/widgets/Lines.js": "",
            "widgets/Lines.ts": "",
            "src/opnsense/www/js/widgets/Hand.js": "",
        }
    )
    assert (counts["built_scripts"], counts["js_source_files"], counts["unlinked_todos"]) == (3, 3, 1)
    assert counts["untested_ts_modules"] == 3


def test_built_scripts_need_a_rebuild() -> None:
    """Leaving built scripts out of the count is only allowed when the gate rebuilt them."""
    with tempfile.TemporaryDirectory() as tmp:
        measure = Path(tmp)
        r.require_js_build(measure)
        save(measure, "scan", json.dumps({"built_scripts": 0}))
        r.require_js_build(measure)
        save(measure, "scan", json.dumps({"built_scripts": 1}))
        assert tool_error(lambda: r.require_js_build(measure))
        save(measure, "js-build", "")
        r.require_js_build(measure)


def test_scan_opnsense_tree() -> None:
    """An OPNsense plugin's Python, shell, MVC and Volt files are all covered."""
    scripts = "src/opnsense/scripts/Plugin"
    counts = scanned(
        {
            f"{scripts}/fetch.py": "x = 1  # type: ignore\n# TODO tidy\n",
            f"{scripts}/apply.py": "",
            f"{scripts}/__init__.py": "",
            "tests/test_apply.py": "",
            f"{scripts}/setup.sh": "# shellcheck disable=SC2086\n",
            "src/opnsense/mvc/app/models/OPNsense/Plugin/General.php": "<?php\n",
            "src/opnsense/mvc/app/views/OPNsense/Plugin/general.volt": "{# TODO(dry) shared form #}\n",
        }
    )
    assert (counts["suppressions"], counts["unlinked_todos"], counts["dry_todos"]) == (2, 1, 1)
    assert (counts["untested_python_modules"], counts["untested_php_classes"]) == (1, 1)


def test_tracked_files_skip_vendor() -> None:
    """Third-party trees are not ours to measure."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        subprocess.run(["git", "init", "-q", str(root)], check=True)
        for path in ("lib/A.php", "vendor/x/B.php"):
            (root / path).parent.mkdir(parents=True, exist_ok=True)
            (root / path).write_text("<?php\n", encoding="utf-8")
        subprocess.run(["git", "-C", str(root), "add", "-A"], check=True)
        assert r.tracked_files(root) == ["lib/A.php"]


# ---- fork mode ---------------------------------------------------------------------------------------------------
def test_parse_diff() -> None:
    """An added file is all the fork's; a changed one, only its added lines; a deletion adds none."""
    diff = (
        "diff --git a/lib/New.php b/lib/New.php\nnew file mode 100644\n--- /dev/null\n+++ b/lib/New.php\n"
        "@@ -0,0 +1,3 @@\n+<?php\n"
        "diff --git a/lib/A.php b/lib/A.php\n--- a/lib/A.php\n+++ b/lib/A.php\n"
        "@@ -3 +3 @@\n-old\n+new\n@@ -9,0 +10,2 @@\n+a\n+b\n@@ -20,2 +21,0 @@\n-gone\n-gone\n"
        "diff --git a/lib/Gone.php b/lib/Gone.php\n--- a/lib/Gone.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-x\n"
    )
    assert r.parse_diff(diff) == {"lib/New.php": None, "lib/A.php": [3, 10, 11]}


def test_fork_owns_its_lines() -> None:
    """A finding is the fork's on its own lines, by any name a tool gives the file, and only then."""
    assert FORK.owns("lib/New.php", None)
    assert FORK.owns("./lib/New.php", 40)
    assert FORK.owns("/w/repo/lib/A.php", 3)
    assert FORK.owns("/app/lib/A.php", 3)
    assert not FORK.owns("lib/A.php", 4)
    assert not FORK.owns("lib/A.php", None)
    assert not FORK.owns("lib/Upstream.php", 3)
    assert (FORK.touches("/app/src/old.ts"), FORK.touches("src/upstream.ts")) == (True, False)
    assert r.fork_files(FORK, ".php", "added") == ["lib/New.php"]
    assert r.fork_files(FORK, ".php", "all") == ["lib/A.php", "lib/New.php"]


def test_fork_lines_from_git() -> None:
    """`forklines` reads the commits since the base, and a base git doesn't know is a failed run."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp) / "repo"
        root.mkdir()
        git(root, "init", "-q")
        (root / "lib").mkdir()
        (root / "lib/A.php").write_text("<?php\na\nb\n", encoding="utf-8")
        git(root, "add", "lib/A.php")
        git(root, "commit", "-q", "-m", "upstream")
        base = git(root, "rev-parse", "HEAD")
        (root / "lib/A.php").write_text("<?php\na\nmine\n", encoding="utf-8")
        (root / "lib/New.php").write_text("<?php\n", encoding="utf-8")
        git(root, "add", "lib/A.php", "lib/New.php")
        git(root, "commit", "-q", "-m", "fork")
        measure = Path(tmp) / "measure"
        measure.mkdir()
        assert r.load_fork(measure) is None
        assert r.fork_lines(root, base, measure / r.FORK_LINES) == 0
        fork = r.load_fork(measure)
        assert fork is not None
        assert fork.lines == {"lib/A.php": frozenset({3}), "lib/New.php": None}
        assert tool_error(lambda: r.fork_lines(root, "no-such-base", measure / "x.json"))


def test_fork_lines_that_cannot_be_read() -> None:
    """Fork lines without a root, or with a line that is no number, are refused."""
    with tempfile.TemporaryDirectory() as tmp:
        path = Path(tmp) / r.FORK_LINES
        path.write_text(json.dumps({"lines": {}}), encoding="utf-8")
        assert tool_error(lambda: r.read_fork(path))
        path.write_text(json.dumps({"root": "/w", "lines": {"a.php": ["3"]}}), encoding="utf-8")
        assert tool_error(lambda: r.read_fork(path))


def test_fork_php_findings() -> None:
    """PHPStan's findings and Clover's statements count on the fork's own lines only."""
    tool = phpstan([{"line": 3}, {"line": 9}, {"line": 3, "identifier": "shipmonk.deadMethod"}])
    assert (r.phpstan_errors(tool, FORK), r.php_dead_code(tool, FORK)) == (1, 1)
    clover = (
        '<coverage><project><file name="/app/lib/A.php"><line num="3" type="stmt" count="1"/>'
        '<line num="4" type="stmt" count="0"/><line num="3" type="method" count="0"/></file>'
        '<package><file name="/app/lib/New.php"><line num="1" type="stmt" count="0"/></file></package>'
        '<metrics statements="3" coveredstatements="1"/></project></coverage>'
    )
    assert r.clover_line_coverage(run(clover), FORK) == 50.0
    assert r.clover_line_coverage(run(clover)) == 33.33


def test_fork_script_findings() -> None:
    """tsc, ESLint, stylelint, knip and dependency-cruiser count what lies on the fork's lines."""
    tsc = "src/a.ts(3,1): error TS2322: x\nsrc/b.vue:4:2 - error TS7006: y\nsrc/up.ts(1,1): error TS1: z\n"
    assert r.tsc_errors(run(tsc, 2), FORK) == 2
    messages = [{"severity": 2, "line": 9}, {"severity": 1, "line": 3}]
    eslint = [{"filePath": "/w/repo/src/a.ts", "errorCount": 1, "warningCount": 1, "messages": messages}]
    assert r.eslint_warnings(run_json(eslint, 1), FORK) == 1
    mine = [{"filePath": "src/new.ts", "errorCount": 1, "warningCount": 0, "messages": [{"severity": 2, "line": 1}]}]
    assert refused(r.HardFailureError, lambda: r.eslint_warnings(run_json(mine, 1), FORK))
    stylelint = [{"source": "/w/repo/css/a.css", "warnings": [{"line": 3}, {"line": 5}]}]
    assert r.stylelint_warnings(run_json(stylelint, 2), FORK) == 1
    issue: dict[str, object] = {"file": "src/old.ts", "exports": [{"line": 3}, {"line": 7}], "types": ["x"]}
    assert r.knip_findings(run_json({"files": ["src/new.ts", "src/up.ts"], "issues": [issue]}, 1), FORK) == 2
    violations = [{"from": "src/old.ts"}, {"from": "src/up.ts"}]
    assert r.depcruise_violations(run_json({"summary": {"violations": violations}}, 1), FORK) == 1
    old = {"statementMap": {"0": {"start": {"line": 3}}, "1": {"start": {"line": 9}}}, "s": {"0": 1, "1": 0}}
    new = {"statementMap": {"0": {"start": {"line": 1}}}, "s": {"0": 0}}
    assert r.vitest_line_coverage(run_json({"/app/src/old.ts": old, "src/new.ts": new}), FORK) == 50.0


def test_fork_biome_finds_the_line_of_its_span() -> None:
    """Biome gives a byte range: its line is read in the fork's copy, and one it can't place is upstream's."""
    with tempfile.TemporaryDirectory() as tmp:
        (Path(tmp) / "src").mkdir()
        (Path(tmp) / "src/a.ts").write_text("a\nb\nc\n", encoding="utf-8")
        fork = r.Fork(tmp, {"src/a.ts": frozenset({3}), "src/new.ts": None})
        diagnostics = [
            {"location": {"path": {"file": "src/a.ts"}, "span": [4, 5]}},
            {"location": {"path": {"file": "src/a.ts"}, "span": [0, 1]}},
            {"location": {"path": {"file": "src/new.ts"}}},
            {"location": {"path": {"file": "src/up.ts"}, "span": [0, 1]}},
            {"location": {"path": "src/a.ts"}},
            {},
        ]
        assert r.biome_diagnostics(run_json({"diagnostics": diagnostics}, 1), fork) == 2


def test_fork_python_and_shell_findings() -> None:
    """Count only the fork's lines for basedpyright (from 0), ruff, vulture, coverage and shellcheck."""
    diagnostics = [
        {"file": "/w/repo/tools/x.py", "severity": "error", "range": {"start": {"line": 2}}},
        {"file": "/w/repo/tools/x.py", "severity": "error", "range": {"start": {"line": 9}}},
        {"file": "/w/repo/tools/x.py", "severity": "error"},
    ]
    assert r.pyright_errors(tests=False)(run_json({"generalDiagnostics": diagnostics}, 1), FORK) == 1
    ruff = [{"filename": "/w/repo/tools/x.py", "location": {"row": 4}}, {"filename": "tools/x.py"}]
    assert r.ruff_findings(run_json(ruff, 1), FORK) == 1
    assert r.vulture_findings(run("tools/x.py:3: unused import 'y' (90% confidence)\nno place\n", 3), FORK) == 1
    coverage = {"files": {"tools/x.py": {"executed_lines": [3, 8], "missing_lines": [4]}}}
    assert r.python_line_coverage(run_json(coverage), FORK) == 50.0
    assert r.shellcheck_findings(run_json({"comments": [{"file": "s.sh", "line": 3}, {"file": "s.sh"}]}, 1), FORK) == 1


def test_scan_in_fork_mode() -> None:
    """The scan reads only the fork's lines, and holds only the files the fork added to its file metrics."""
    fork = r.Fork("", {"src/new.ts": None, "lib/Old.php": frozenset({2}), "src/Old.vue": frozenset({3})})
    counts = scanned(
        {
            "src/new.ts": "// TODO mine\n",
            "lib/Old.php": "<?php\n// TODO mine\n// TODO upstream's\n",
            "src/Old.vue": "<template/>\n<style>\n.a { color: #fff; }\n.b { color: #000; }\n</style>\n",
            "lib/Upstream.php": "<?php\n// TODO upstream's\n",
        },
        fork,
    )
    assert (counts["unlinked_todos"], counts["raw_colours"], counts["untested_ts_modules"]) == (2, 1, 1)
    assert (counts["untested_php_classes"], counts["untested_vue_components"]) == (0, 0)


def test_check_in_fork_mode() -> None:
    """With fork lines in the measure dir, an upstream finding doesn't count and a measure without lines stands."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        measure, baseline, verdicts = root / "measure", root / "baseline.json", root / "verdicts.jsonl"
        save(measure, "phpstan", phpstan([{"line": 9}]).output, 1)
        save(measure, "psalm", "Psalm was able to infer types for 97.5% of the codebase")
        body = {"root": "/w/repo", "lines": {"lib/A.php": [3]}}
        (measure / r.FORK_LINES).write_text(json.dumps(body), encoding="utf-8")
        known = {"phpstan_errors": 0, "php_dead_code": 0, "psalm_type_coverage": 97.5}
        baseline.write_text(json.dumps(known), encoding="utf-8")
        assert r.check("fast", measure, baseline, verdicts) == 0
        assert r.final(verdicts, baseline) == 0


def test_fork_command_line() -> None:
    """`forklines`, `files` and a fork-mode `scan` return what tools/ci.sh relies on."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp) / "repo"
        root.mkdir()
        git(root, "init", "-q")
        git(root, "commit", "-q", "--allow-empty", "-m", "upstream")
        base = git(root, "rev-parse", "HEAD")
        (root / "lib").mkdir()
        (root / "lib/New.php").write_text("<?php\n// TODO mine\n", encoding="utf-8")
        git(root, "add", "lib/New.php")
        git(root, "commit", "-q", "-m", "fork")
        lines, counts = Path(tmp) / r.FORK_LINES, Path(tmp) / "scan.json"
        assert r.main(["forklines", str(root), base, str(lines)]) == 0
        assert r.main(["files", str(lines), ".php", "added"]) == 0
        assert r.main(["scan", str(root), str(counts), str(lines)]) == 0
        assert json.loads(counts.read_text(encoding="utf-8"))["unlinked_todos"] == 1
        assert r.main(["forklines", str(root), "no-such-base", str(lines)]) == r.EXIT_TOOL


# ---- judging -----------------------------------------------------------------------------------------------------
def test_judge() -> None:
    """A metric may improve or hold, never regress."""
    assert r.judge(DECREASE, 3, None) == "seed"
    assert r.judge(DECREASE, 3, 3) == "hold"
    assert r.judge(DECREASE, 2, 3) == "improved"
    assert r.judge(DECREASE, 4, 3) == "regressed"
    assert r.judge(INCREASE, 99.0, 100.0) == "regressed"
    assert r.judge(INCREASE, 100.0, 99.5) == "improved"
    assert (r.best(DECREASE), r.best(INCREASE)) == (0, r.PERFECT_PERCENT)
    names = [m.name for m in r.METRICS]
    assert len(names) == len(set(names))


def test_check_and_final_round_trip() -> None:
    """A first run seeds the baseline, the same run then passes, and a tighter baseline makes it a regression."""
    clean: dict[str, object] = {
        "phpstan": {"totals": {"file_errors": 0}, "files": {}, "errors": []},
        "eslint": [],
        "biome": {"diagnostics": []},
        "stylelint": [],
        "knip": {"files": [], "issues": []},
        "depcruise": {"summary": {"violations": []}},
        "scan": dict.fromkeys((r.BUILT_SCRIPTS, *r.SCAN_METRICS), 0),
    }
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        measure, baseline, verdicts = root / "measure", root / "baseline.json", root / "verdicts.jsonl"
        for name, body in clean.items():
            save(measure, name, json.dumps(body))
        save(measure, "psalm", "No files analyzed")
        save(measure, "vue-tsc", "")
        save(measure, "type-coverage", "(0 / 0) 100.00%")
        assert r.check("fast", measure, baseline, verdicts) == 0
        assert r.final(verdicts, baseline) == r.EXIT_STALE
        rows = [r.as_object("verdicts", json.loads(line)) for line in verdicts.read_text().splitlines()]
        seeded = {str(row["metric"]): row["value"] for row in rows}
        baseline.write_text(json.dumps(seeded), encoding="utf-8")
        verdicts.unlink()
        assert r.check("fast", measure, baseline, verdicts) == 0
        assert r.final(verdicts, baseline) == 0
        baseline.write_text(json.dumps({**seeded, "phpstan_errors": -1}), encoding="utf-8")
        verdicts.unlink()
        assert r.check("fast", measure, baseline, verdicts) == r.EXIT_REGRESSION


def test_a_tool_that_stopped_running_fails() -> None:
    """A metric in the baseline must be measured on every run."""
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        measure, baseline, verdicts = root / "measure", root / "baseline.json", root / "verdicts.jsonl"
        save(measure, "ruff", "[]")
        assert r.check("fast", measure, baseline, verdicts) == 0
        assert [json.loads(line)["metric"] for line in verdicts.read_text().splitlines()] == ["ruff_findings"]
        baseline.write_text(json.dumps({"ruff_findings": 0, "phpstan_errors": 0}), encoding="utf-8")
        assert r.main(["check", "fast", str(measure), str(baseline), str(verdicts)]) == r.EXIT_TOOL


def test_baseline_files() -> None:
    """A retired metric makes the baseline stale, and a value that is not a number is refused."""
    with tempfile.TemporaryDirectory() as tmp:
        baseline, verdicts = Path(tmp) / "b.json", Path(tmp) / "v.jsonl"
        baseline.write_text(json.dumps({"retired_metric": 1}), encoding="utf-8")
        verdicts.write_text("", encoding="utf-8")
        assert r.final(verdicts, baseline) == r.EXIT_STALE
        baseline.write_text(json.dumps({"phpstan_errors": True}), encoding="utf-8")
        assert tool_error(lambda: r.load_baseline(baseline))


def test_shape_guards() -> None:
    """Output of the wrong shape is a failed tool, never a zero."""
    flag: object = True
    assert tool_error(lambda: r.read_run(Path(), "missing"))
    assert tool_error(lambda: r.as_json("t", "{bad"))
    assert tool_error(lambda: r.as_object("t", []))
    assert tool_error(lambda: r.as_array("t", {}))
    assert tool_error(lambda: r.as_int("t", flag))
    assert tool_error(lambda: r.scan_metric("suppressions")(run("{}", 1)))
    assert not tool_error(lambda: r.as_int("t", 1))


def test_command_line() -> None:
    """Each subcommand returns the exit status the gate script relies on."""
    assert r.main(["nonsense"]) == r.EXIT_USAGE
    with tempfile.TemporaryDirectory() as tmp:
        root = Path(tmp)
        verdicts, baseline, out = root / "v.jsonl", root / "b.json", root / "scan.json"
        verdicts.write_text(json.dumps({"metric": "x", "value": "x", "verdict": "seed"}) + "\n", encoding="utf-8")
        baseline.write_text("{}", encoding="utf-8")
        assert r.main(["final", str(verdicts), str(baseline)]) == 0
        subprocess.run(["git", "init", "-q", str(root)], check=True)
        assert r.main(["scan", str(root), str(out)]) == 0
        assert out.is_file()
        save(root / "measure", "eslint", json.dumps([{"errorCount": 1, "warningCount": 0}]), 1)
        assert r.main(["check", "fast", str(root / "measure"), str(baseline), str(verdicts)]) == r.EXIT_REGRESSION


def main() -> int:
    """Run every test in this file without pytest; a failed assert ends the run with its traceback."""
    tests = [test for name, test in sorted(globals().items()) if name.startswith("test_")]
    for test in tests:
        test()
    print(f"ratchet self-test: {len(tests)} passed")
    return 0


if __name__ == "__main__":
    sys.exit(main())
