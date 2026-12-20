import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


CHECKER = Path(__file__).resolve().parents[1] / ".github/scripts/check-pr.py"
SHELL_ERROR = '#!/bin/bash\nargs=("$@")\nprintf "%s\\n" ${args[@]}\n'


class StaticAnalysisTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.git("init", "--quiet")
        self.git("config", "user.email", "test@example.invalid")
        self.git("config", "user.name", "Static analysis test")
        self.git("config", "commit.gpgsign", "false")
        self.git("config", "core.hooksPath", os.devnull)
        self.write("old-shell", SHELL_ERROR)
        self.write("removed.php", "<?php $invalid = ;\n")
        self.git("add", "--all")
        self.git("commit", "--quiet", "-m", "Base")

    def git(self, *args):
        subprocess.run(["git", *args], cwd=self.root, check=True, capture_output=True)

    def write(self, name, source):
        path = self.root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        path.write_text(source, encoding="utf-8")

    def analyze(self, *flags):
        self.git("add", "--all")
        return subprocess.run(
            [sys.executable, str(CHECKER), "--base", "HEAD", *flags], cwd=self.root,
            env={**os.environ, "GITHUB_ACTIONS": "true", "GITHUB_STEP_SUMMARY": str(self.root / "summary")},
            text=True, capture_output=True,
        )

    def test_valid_pages_and_renamed_shell_with_existing_error(self):
        self.git("mv", "old-shell", "moved shell")
        self.write("moved shell", SHELL_ERROR.replace("args=", "\nargs="))
        (self.root / "removed.php").unlink()
        (self.root / "template-link.php").symlink_to("missing-target")
        self.write("Menu.page", 'Type="xmenu"\nTabs="true"\n')
        self.write("Template.page-", "Title='A\nmultiline title'\nCond=\"isset($var['value'])\"\n---\n<? exit(99); ?>\n")
        self.write("module.js", "export const ok = true;\nthrow new Error('do not execute');\n")
        self.write("warning.sh", '#!/bin/bash\necho "$unassigned_variable"\n')

        result = self.analyze("--phpstan")

        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("| Page validation | 2 | 0 | 0 |", result.stdout)
        self.assertIn("| PHP syntax | 0 | 0 | 0 |", result.stdout)
        self.assertIn("| ShellCheck | 2 | 0 | 1 |", result.stdout)
        self.assertIn("::warning file=warning.sh,line=2,title=ShellCheck::SC2154", result.stdout)
        self.assertIn("PHPStan skipped because no runtime PHP files changed.", result.stdout)
        self.assertIn("| JavaScript syntax | 1 | 0 | 0 |", (self.root / "summary").read_text())

    def test_reports_regressions_at_source_lines(self):
        self.write("Bad header.page", 'Title="Header"\n<h2>Body without a separator</h2>\n')
        self.write("Bad condition.page", 'Title="Condition"\nCond="true &&"\n---\n')
        self.write("Bad template.page-", 'Title="Body"\n---\n<? $invalid = ; ?>\n')
        self.write("php tool", "#!/usr/bin/env php\n<?php $invalid = ;\n")
        self.write("bad, module.js", "const invalid = ;\n")
        self.write("old-shell", SHELL_ERROR + 'printf "%s\\n" ${args[@]}\n')

        result = self.analyze()

        self.assertEqual(result.returncode, 1, result.stdout + result.stderr)
        for file, line, check in (
            ("Bad header.page", 2, "Page validation"),
            ("Bad condition.page", 2, "Page validation"),
            ("Bad template.page-", 3, "Page validation"),
            ("php tool", 2, "PHP syntax"),
            ("bad%2C module.js", 1, "JavaScript syntax"),
            ("old-shell", 4, "ShellCheck"),
        ):
            self.assertIn(f"::error file={file},line={line},title={check}::", result.stdout)
        self.assertNotIn("old-shell,line=3", result.stdout)

    @unittest.skipUnless(
        (CHECKER.parents[2] / "tools/phpstan/vendor/bin/phpstan").is_file(),
        "PHPStan is not installed",
    )
    def test_phpstan_reports_added_runtime_code_without_running_it(self):
        page = "emhttp/Template.page-"
        script = "sbin/php tool"
        self.write(page, 'Title="Example"\n---\n<?\n$old = strlen([]);\n')
        self.git("add", page)
        self.git("commit", "--quiet", "-m", "Existing type error")
        self.write(page, 'Title="Example"\n---\n<?\n\n$old = strlen([]);\n$new = strlen([]);\nexit(99);\n')
        self.write(script, "#!/usr/bin/env php\n<? $length = strlen([]);\n")
        self.write("tools/fixture.php", "<?php $length = strlen([]);\n")

        result = self.analyze("--phpstan")

        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn("| PHPStan | 2 | 0 | 2 |", result.stdout)
        self.assertIn(
            "3 total, 2 annotated on edited lines, 1 outside edited lines.",
            (self.root / "summary").read_text(),
        )
        self.assertIn(f"::warning file={page},line=6,title=PHPStan::[argument.type]", result.stdout)
        self.assertIn(f"::warning file={script},line=2,title=PHPStan::[argument.type]", result.stdout)
        self.assertNotIn(f"file={page},line=5,title=PHPStan", result.stdout)
        self.assertNotIn("file=tools/fixture.php", result.stdout)


if __name__ == "__main__":
    unittest.main()
