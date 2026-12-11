#!/usr/bin/env python3
"""Exercise the actual shutdownlog endpoint with delayed Unix-socket startup."""

import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import unittest


REPO = Path(__file__).resolve().parents[1]
SOURCE = REPO / "emhttp/plugins/dynamix/include/OpenTerminal.php"


class ShutdownLogStartup(unittest.TestCase):
    def setUp(self):
        # Keep the socket pathname below the macOS Unix-socket length limit.
        self.tmp = tempfile.TemporaryDirectory(prefix="bootlog-", dir="/tmp")
        self.root = Path(self.tmp.name)
        self.sock = self.root / "log.sock"
        self.pid_file = self.root / "server.pid"
        self.php = shutil.which("php")
        self.assertIsNotNone(self.php, "PHP CLI is required")
        launcher = self.root / "ttyd-exec"
        launcher.write_text(
            "#!/bin/sh\n"
            '"$TEST_PYTHON" "$TEST_SERVER" >/dev/null 2>&1 &\n'
            'echo $! > "$TEST_PID"\n'
        )
        launcher.chmod(0o755)
        server = self.root / "server.py"
        server.write_text(
            "import os, socket, time\n"
            "time.sleep(float(os.environ['TEST_DELAY']))\n"
            "s = socket.socket(socket.AF_UNIX)\n"
            "s.bind(os.environ['TEST_SOCKET'])\n"
            "s.listen()\n"
            "while True:\n"
            "    c, _ = s.accept()\n"
            "    c.close()\n"
        )
        self.env = {
            **os.environ,
            "PATH": str(self.root) + os.pathsep + os.environ["PATH"],
            "TEST_PYTHON": shutil.which("python3"),
            "TEST_SERVER": str(server),
            "TEST_PID": str(self.pid_file),
            "TEST_SOCKET": str(self.sock),
        }

    def tearDown(self):
        if self.pid_file.exists():
            pid = int(self.pid_file.read_text())
            try:
                os.kill(pid, 15)
            except ProcessLookupError:
                pass
        self.tmp.cleanup()

    def request(self, delay):
        source = SOURCE.read_text()
        branch = source.split("case 'shutdownlog':", 1)[1].split("case 'disklog':", 1)[0]
        # Relocate only the fixed guest socket. Execute the endpoint's PHP code.
        branch = branch.replace("/var/tmp/shutdownlog.sock", str(self.sock))
        program = (
            "$run='unused'; $rows=90; $started=hrtime(true); switch ('shutdownlog') { case 'shutdownlog':"
            + branch
            + "} echo json_encode(['status'=>http_response_code() ?: 200,'elapsed'=>(hrtime(true)-$started)/1e9]);"
        )
        result = subprocess.run(
            [self.php, "-r", program],
            env={**self.env, "TEST_DELAY": str(delay)},
            capture_output=True,
            text=True,
            timeout=5,
            check=True,
        )
        response = json.loads(result.stdout)
        return response["status"], response["elapsed"]

    def assertListening(self):
        with socket.socket(socket.AF_UNIX) as client:
            try:
                client.connect(str(self.sock))
            except OSError as error:
                self.fail(f"Endpoint returned success without a listening viewer: {error}")

    def test_slow_launcher_only_reports_success_when_viewer_is_listening(self):
        status, elapsed = self.request(0.7)
        self.assertEqual(status, 200)
        self.assertGreaterEqual(
            elapsed, 0.7, "Endpoint acknowledged startup before the viewer was ready"
        )
        self.assertListening()

    def test_fast_launcher_starts_without_fixed_client_delay(self):
        status, _ = self.request(0)
        self.assertEqual(status, 200)
        self.assertListening()

    def test_failed_launcher_returns_bounded_failure(self):
        status, elapsed = self.request(20)
        self.assertEqual(status, 503, "A missing viewer must not be reported as started")
        self.assertLess(elapsed, 3)

    def test_stale_socket_file_is_not_readiness(self):
        stale = socket.socket(socket.AF_UNIX)
        stale.bind(str(self.sock))
        stale.close()
        status, elapsed = self.request(20)
        self.assertEqual(status, 503, "An unserved socket path must not report success")
        self.assertLess(elapsed, 3)


if __name__ == "__main__":
    unittest.main()
