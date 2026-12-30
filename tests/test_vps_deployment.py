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
                con.execute("INSERT INTO players VALUES('42','Test','WR','GB','')")
                teams["1"].update(dynasty=True,positions=["QB","SUPER_FLEX","WR"],players=["42"],
                                  draft={"year":2027,"changes":[{"year":2027,"round":1,"incoming":False}]},
                                  boards=[{"projected":True,"picks":[{"round":1,"own":False},
                                                                      {"round":2,"own":True},
                                                                      {"round":2,"own":False}]}])
                teams["2"].update(draft={"year":2028,"changes":[{"year":2028,"round":1,"incoming":False}]},
                                  boards=[{"picks":[{"round":2,"slot":7,"own":True}]}])
                html=render()
                for expected in ['2027</strong> · 1 first', '2028</strong> · 0 firsts',
                                 "Ownership pending in 15 leagues","R1 · Traded","2.07",
                                 "2 picks · 1 acquired","2027 projected","?team=1#draft","QB <strong>1"]:
                    self.assertIn(expected,html)
                del teams["1"]["leagueBoard"]
                self.assertIn("Refresh Teams and picks",render())
            self.assertTrue((public / "navigation.css").exists())
            with closing(sqlite3.connect(db)) as con:
                teams["1"].update(season=2026,mine=1,rosters={"1":["42"]},starters=["42"],
                                  taxi=[],reserve=[],moves={},boards=[],draft={"year":2027,"note":"Pending"})
                payload = {"account":{"login":"fixture","id":"123","name":"fixture"},
                           "teams":teams,"off":False,"year":2026}
                con.execute("UPDATE snapshots SET payload=? WHERE kind='teams'",(json.dumps(payload),))
                con.commit()
            def page(route, role="viewer", params=""):
                return php("-r", """session_name('dynasty'); session_start();
                    $_SESSION=['role'=>$argv[1],'active'=>time(),'dashboard_team'=>'1'];
                    session_write_close(); $_SERVER['REQUEST_METHOD']='GET';
                    parse_str($argv[2],$_GET); require '../httpdocs/dashboard/'.$argv[3];""",
                    role,params,route)
            for route in ["trade_calculator.php","predictions/history.php","predictions/leaderboard.php",
                          "predictions/results.php"]:
                rendered = page(route, params="team=1")
                for link in ["?overview","?team=1","trade_calculator.php?team=1","predictions/"]:
                    self.assertIn('href="/dashboard/'+link+'"',rendered)
                self.assertNotIn('href="/dashboard/?admin"',rendered)
                self.assertIn('action="/dashboard/"',rendered)
                self.assertNotIn(secret,rendered)
            admin_page=page("index.php","admin","admin")
            self.assertIn("Enabled · Open a team",admin_page)
            self.assertNotIn(secret,admin_page)
            team_page=page("index.php",params="team=1&chat")
            self.assertIn('id="chat" open',team_page)
            self.assertTrue((public / "adviser.js").is_file())
            self.assertIn('data-adviser="Reviewing your roster"',team_page)
            self.assertIn('src="adviser.js',team_page)
            self.assertIn("Roster chat",team_page)
            self.assertNotIn(secret,team_page)
            report = private / "report.html"
            report.write_text("<html><head></head><body>Fixture report " + secret + "</body></html>")
            for role in ["viewer", "admin"]:
                shell = page("index.php",role,"report")
                self.assertIn('href="/dashboard/?report" aria-current="page"',shell)
                self.assertIn('href="/dashboard/?team=1"',shell)
                self.assertIn('href="/dashboard/?overview"',shell)
                self.assertIn('href="/dashboard/predictions/"',shell)
                self.assertIn('href="/dashboard/trade_calculator.php?team=1"',shell)
                self.assertEqual('href="/dashboard/?admin"' in shell, role=="admin")
                self.assertIn('name="logout"',shell)
                self.assertIn('sandbox src="?report-body"',shell)
                self.assertNotIn("Fixture report",shell)
                body = page("index.php",role,"report-body")
                self.assertIn("Fixture report [redacted]",body)
                self.assertNotIn(secret,body)
                self.assertNotIn("logout",body)
            self.assertNotIn("Fixture report",page("index.php","","report-body"))
            report.write_text('<html><body><details class="league-details" id="league-1" open>One</details>'
                              '<details class="league-details" id="league-12">Twelve</details></body></html>')
            teams["12"].update(teams["1"],name="League 12",leagueBoard=board)
            with closing(sqlite3.connect(db)) as con:
                con.execute("UPDATE snapshots SET payload=? WHERE kind='teams'",(json.dumps(payload),))
                con.commit()
            self.assertIn('href="/dashboard/?report&amp;team=12"',page("index.php",params="team=12"))
            shell=page("index.php",params="report&team=12")
            self.assertIn('src="?report-body&amp;team=12#league-12"',shell)
            self.assertIn('href="/dashboard/?team=12"',shell)
            focused=page("index.php",params="report-body&team=12")
            self.assertIn('id="league-12" open>',focused)
            self.assertNotIn('id="league-1" open>',focused)
            self.assertIn('id="league-1" open>',page("index.php",params="report-body"))
            self.assertIn('missing from the latest report',page("index.php",params="report-body&team=2"))
            self.assertNotIn('#league-',page("index.php",params="report&team[]=12"))
            legacy = root / "old.sqlite"
            php("-r", 'require "web/predictions/includes/database.php"; predictions_database("../old.sqlite");')
            with closing(sqlite3.connect(legacy)) as old:
                old.execute("INSERT INTO prediction_cards VALUES(7,'a','b','c','d','e',2026,4,'submitted','test',NULL,0)")
                old.execute("INSERT INTO predictions VALUES(9,7,'m','42','Test','WR','GB','OVER',12.5,12,0,12,'v','PENDING',NULL)")
                old.commit()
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
