"""Exercise the Plesk directory layout with disposable files and no network."""
import json
import os
import shutil
import sqlite3
import subprocess
import tempfile
import unittest
from contextlib import closing
from pathlib import Path

from dynasty_dashboard.prediction_settlement_agent import settle


@unittest.skipUnless(shutil.which("php"), "PHP CLI required")
class DeploymentTest(unittest.TestCase):
    def test_redeploy_and_import(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            repo = root / "dashboard"
            source = Path(__file__).resolve().parents[1]
            for sub in ["app", "web", "scripts"]:
                shutil.copytree(source / sub, repo / sub, ignore=shutil.ignore_patterns(
                    "private", "config.json", "local_config.php", "*.sqlite*", ".env"))
            private = root / "private" / "dynasty-dashboard"
            private.mkdir(parents=True)
            public = root / "httpdocs" / "dashboard"
            public.mkdir(parents=True)
            (public / "index.html").write_text("legacy page")
            env = dict(os.environ, DYNASTY_HOME=str(private))

            def php(*args, ok=True):
                result = subprocess.run(["php", *args], env=env, cwd=repo, capture_output=True, text=True)
                self.assertEqual(result.returncode == 0, ok, result.stderr)
                return result.stdout

            admin = php("-r", 'echo password_hash("test", PASSWORD_DEFAULT);')
            cfg = json.dumps({"username": "fixture", "admin": admin, "sources": {}, "chat_model": "gpt-5-mini", "agent_model": "gpt-custom"})
            (private / "config.json").write_text(cfg)
            php("scripts/deploy.php", "--skip-python", ok=False)
            self.assertTrue((public / "index.html").exists())
            secret = "sk-fake-key-deployment-fixture"
            (private / "openai.key").write_text(secret)
            (private / "openai.key").chmod(0o600)
            self.assertNotIn(secret, php("scripts/deploy.php", "--skip-python", "--adopt", "--enable-chat"))
            cfg = (private / "config.json").read_text()
            self.assertTrue(json.loads(cfg)["chat"])
            self.assertEqual(json.loads(cfg)["chat_model"], "gpt-5.4-mini")
            self.assertEqual(json.loads(cfg)["agent_model"], "gpt-custom")
            self.assertNotIn(secret, cfg)
            for file in public.rglob("*"):
                if file.is_file():
                    self.assertNotIn(secret.encode(), file.read_bytes())
            self.assertFalse((public / "index.html").exists())
            self.assertTrue(list(private.glob("releases/*/previous-public/index.html")))
            self.assertTrue((public / "predictions" / "card.php").is_file())
            self.assertTrue((public / "trade_calculator.php").is_file())
            self.assertFalse(list(public.rglob("*.sqlite*")))
            self.assertFalse(list(public.rglob("*.json")))
            db = private / "dashboard.sqlite"
            # Exercise the deployed route, including authentication and an older snapshot.
            overview = """$_SERVER['REQUEST_METHOD']='GET'; $_GET['overview']='';
                require '../httpdocs/dashboard/index.php';"""
            self.assertIn("Welcome back", php("-r", overview))
            board = {"standing":{"division":"Eastern", "rank":1,"overall":2,"size":10},
                     "fixture":{"week":17,"opponent":"A < B"},"status":"Third place"}
            teams = {str(i):{"name":f"League {i}","record":"8–5–1","rules":"Dynasty · PPR",
                             "format":"sf","leagueBoard":board} for i in range(1,18)}
            signed = """session_name('dynasty'); session_start();
                $_SESSION=['role'=>'viewer','active'=>time()]; session_write_close();""" + overview
            with closing(sqlite3.connect(db)) as con:
                def render():
                    con.execute("INSERT OR REPLACE INTO snapshots VALUES('teams',?,1)",
                                (json.dumps({"teams":teams,"year":2026,"off":False}),))
                    con.commit()
                    return php("-r", signed)
                html = render()
                self.assertEqual(html.count('scope="row"'),17)
                for expected in ['Eastern #1','#2 of 10','136–85–17','Third place','W17 vs A &lt; B','?team=17']:
                    self.assertIn(expected,html)
                self.assertNotIn(secret,html)
                del teams["1"]["leagueBoard"]
                self.assertIn("Refresh Teams and picks",render())
            legacy = root / "old.sqlite"
            php("-r", 'require "web/predictions/includes/database.php"; predictions_database("../old.sqlite");')
            with closing(sqlite3.connect(legacy)) as old:
                old.execute("INSERT INTO prediction_cards VALUES(7,'a','b','c','d','e',2026,4,'submitted','test',NULL,0)")
                old.execute("INSERT INTO predictions VALUES(9,7,'m','42','Test','WR','GB','OVER',12.5,12,0,12,'v','PENDING',NULL)")
                old.commit()
            with closing(sqlite3.connect(db)) as con:
                con.execute("INSERT INTO players VALUES('42','Test','WR','GB','')")
                con.commit()
            php("scripts/import_predictions.php", str(legacy))
            php("scripts/import_predictions.php", str(legacy), ok=False)
            php("scripts/deploy.php", "--skip-python")
            self.assertEqual((private / "config.json").read_text(), cfg)
            self.assertEqual((private / "openai.key").read_text(), secret)
            self.assertEqual(php("app/run.php", "scheduled"), "")
            php("scripts/deploy.php", "--skip-python", "--enable-agents", ok=False)
            env["DASHBOARD_PYTHON"] = str(root / "missing-interpreter")
            marker = (public / ".dynasty-release").read_text()
            php("scripts/deploy.php", "--enable-agents", ok=False)
            self.assertEqual((public / ".dynasty-release").read_text(), marker)
            self.assertEqual((private / "config.json").read_text(), cfg)
            scores = root / "actual_scores_2026_04.json"
            scores.write_text(json.dumps({"season": 2026, "week": 4, "scores": {"42": 15}}))
            self.assertEqual(settle(db, scores)["cards_completed"], 1)
            with closing(sqlite3.connect(db)) as con:
                self.assertEqual(con.execute("SELECT id FROM players").fetchall(), [("42",)])
                self.assertEqual(con.execute("SELECT id,result FROM predictions").fetchall(), [(9, "WIN")])
            with closing(sqlite3.connect(legacy)) as old:
                self.assertEqual(old.execute("SELECT result FROM predictions").fetchone(), ("PENDING",))
