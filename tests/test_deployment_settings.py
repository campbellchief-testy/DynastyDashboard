"""Test private credential setup and system cron generation in a disposable directory."""
import json
import os
import pty
import select
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


@unittest.skipUnless(shutil.which("php"), "PHP CLI required")
class DeploymentSettingsTest(unittest.TestCase):
    def test_cron_update_and_permissions(self):
        with tempfile.TemporaryDirectory() as tmp:
            path = Path(tmp) / "dynasty-dashboard"

            def install(binary, adopt=False, ok=True):
                code = """require 'scripts/deployment_settings.php';
                    installDashboardSchedule($argv[1],'/var/www/vhosts/lukesplace.net',
                        'site.example_123',$argv[2],$argv[3]==='yes');"""
                result = subprocess.run(["php", "-r", code, tmp, binary, "yes" if adopt else "no"],
                                        cwd=ROOT, text=True, capture_output=True)
                self.assertEqual(result.returncode == 0, ok, result.stderr)
                return result.stdout

            install("/usr/bin/php")
            text = path.read_text()
            self.assertEqual(path.stat().st_mode & 0o777, 0o644)
            self.assertTrue(text.endswith("\n"))
            self.assertEqual(text.count("site.example_123 "), 5)
            self.assertNotIn("OPENAI", text)
            self.assertNotIn("run.php all", text)
            for task in ["teams", "news", "players", "worker"]:
                self.assertEqual(text.count("app/run.php " + task + " "), 1)
            self.assertIn("already current", install("/usr/bin/php"))
            install("/opt/plesk/php/8.4/bin/php")
            self.assertEqual(path.read_text().count("/opt/plesk/php/8.4/bin/php"), 5)
            install("/bad\npath", ok=False)
            path.write_text("existing schedule")
            install("/usr/bin/php", ok=False)
            self.assertEqual(path.read_text(), "existing schedule")
            install("/usr/bin/php", adopt=True)
            self.assertEqual(next(Path(tmp).glob(".dynasty-backup-*")).read_text(), "existing schedule")

    def test_hidden_prompt_and_rotation(self):
        with tempfile.TemporaryDirectory() as tmp:
            home = Path(tmp)
            keyfile = home / "openai.key"
            env = dict(os.environ, DYNASTY_HOME=tmp)
            for key in (b"sk-fixture-original-secret", b"sk-fixture-replaced-secret"):
                master, slave = pty.openpty()
                try:
                    with subprocess.Popen(
                        ["php", "-r", "require 'scripts/deployment_settings.php'; promptOpenAiKey($argv[1]);", tmp],
                        stdin=slave, stdout=subprocess.PIPE, stderr=subprocess.PIPE, cwd=ROOT,
                    ) as process:
                        assert process.stderr
                        self.assertTrue(select.select([process.stderr], [], [], 5)[0])
                        prompt = os.read(process.stderr.fileno(), 1024)
                        self.assertIn(b"hidden", prompt)
                        os.write(master, key + b"\n")
                        out, err = process.communicate(timeout=5)
                        self.assertEqual(process.returncode, 0, err)
                        self.assertNotIn(key, out + err)
                        self.assertFalse(select.select([master], [], [], 0)[0])
                finally:
                    os.close(master)
                    os.close(slave)
                self.assertEqual(keyfile.read_bytes().strip(), key)
                self.assertEqual(keyfile.stat().st_mode & 0o777, 0o600)
            check = """require 'app/credentials.php';
              echo json_encode([redactKey(chatKey()),agentEnvironment(true)['OPENAI_API_KEY']===chatKey(),
                isset(agentEnvironment(false)['OPENAI_API_KEY'])]);"""
            result = subprocess.check_output(["php", "-r", check], cwd=ROOT, env=env)
            self.assertEqual(json.loads(result), ["[redacted]", True, False])
