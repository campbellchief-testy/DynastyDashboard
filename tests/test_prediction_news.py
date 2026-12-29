"""Local news to weekly markets, without network calls or a provider key."""
import json
import os
import shutil
import sqlite3
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest.mock import patch

from dynasty_dashboard import news_agent
from dynasty_dashboard import predictions_generate_markets as pgm
from dynasty_dashboard import predictions_market_agent as pma


@unittest.skipUnless(shutil.which("php"), "PHP CLI required")
class PredictionNewsTests(unittest.TestCase):
    def test_approved_story_reaches_weekly_context_and_expires(self):
        with tempfile.TemporaryDirectory() as directory, patch.dict(os.environ, {"DYNASTY_HOME": directory}):
            home = Path(directory)
            now = datetime.now(timezone.utc)
            deadline = (now + timedelta(days=2)).isoformat()
            permissions = {"hosts": ["example.org"], "ai_allowed": True, "predictions_allowed": True}
            config = {"sources": {"Club": permissions, "Display": {"hosts": ["example.org"]}},
                      "predictions": {"season": "2026", "week": 4, "lock_at": deadline}}
            (home / "config.json").write_text(json.dumps(config))
            (home / "player_directory.json").write_text("{}")
            (home / "player_cache.json").write_text(json.dumps({"42": {"news_items": [{"headline": "legacy"}]}}))
            story = dict(player_id="42", player_name="Test Player", event="availability", direct=True,
                         headline="Test Player returns to practice", source="Club", url="https://example.org/1",
                         published_at=now.isoformat())

            def write(items):
                connection = sqlite3.connect(home / "dashboard.sqlite")
                try:
                    connection.execute("CREATE TABLE IF NOT EXISTS snapshots(kind TEXT PRIMARY KEY,payload TEXT,updated INTEGER)")
                    connection.execute("INSERT OR REPLACE INTO snapshots VALUES('news',?,0)",
                                       (json.dumps({"items": items, "status": {}}),))
                    connection.commit()
                finally:
                    connection.close()

            def build(week=4):
                return pgm.build_snapshot(home, "2026", week, {"league_id": "L1"},
                                          {"players": ["42"], "starters": ["42"]},
                                          {"42": {"full_name": "Test Player", "position": "WR", "team": "GB"}})

            write([])
            original = build()["players"][0]
            self.assertEqual(original["news_items"], [])
            write([story, dict(story, source="Display", headline="Excluded")])
            self.assertEqual(news_agent.run()["total_items"], 1)
            snapshot = build()
            player = snapshot["players"][0]
            self.assertEqual([n["source"] for n in player["news_items"]], ["Club"])
            self.assertEqual(player["heuristic_projection"], original["heuristic_projection"])
            self.assertNotEqual(player["input_hash"], original["input_hash"])
            self.assertEqual(build(5)["players"][0]["news_items"], [])
            write([dict(story, scraped_at="another refresh")])
            self.assertEqual(build()["players"][0]["input_hash"], player["input_hash"])

            def generate(roster, **kwargs):
                def analyse(players):
                    self.assertEqual(players[0]["news_items"][0]["headline"], story["headline"])
                    return {"42": {"projection_adjustment": 1, "summary": "Practice update."}}
                return pma.generate_markets(roster, analyser=analyse, **kwargs)

            market, path, _ = pgm.publish_one(snapshot, home, generator=generate)
            self.assertEqual(market["lock_at"], deadline)
            self.assertEqual(market["markets"][0]["news_sources"], ["Club"])
            self.assertEqual(market["markets"][0]["context_adjustment"], 1)
            before = path.read_bytes()
            with self.assertRaises(pgm.GenerationError):
                pgm.publish_one(dict(snapshot, lock_at=None), home, generator=generate)
            self.assertEqual(path.read_bytes(), before)
            write([dict(story, published_at=(now - timedelta(days=4)).isoformat())])
            self.assertEqual(build()["players"][0]["input_hash"], original["input_hash"])
            self.assertEqual(news_agent.run()["total_items"], 1)
            write([dict(story, published_at=(now - timedelta(days=8)).isoformat())])
            self.assertEqual(news_agent.run()["total_items"], 0)

    def test_closed_week_rejected(self):
        with tempfile.TemporaryDirectory() as directory, self.assertRaises(pgm.GenerationError):
            pgm.check_market_window({"lock_at": "2000-01-01T00:00:00Z"}, Path(directory) / "week.json")
