import json
import os
import sqlite3
import subprocess
import tempfile
import unittest
from datetime import datetime, timezone
from pathlib import Path
from unittest.mock import Mock, patch

from dynasty_dashboard import weekly
from dynasty_dashboard.predictions_generate_markets import build_snapshot
from dynasty_dashboard.predictions_market_agent import generate_markets


class WeeklyTests(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.home = Path(tmp.name)
        self.db = self.home / 'dashboard.sqlite'
        (self.home / 'config.json').write_text('{"username":"99","sources":{}}')
        subprocess.run(['php', '-r', 'require "web/predictions/includes/database.php"; predictions_database($argv[1]);',
                        str(self.db)], check=True)
        self.game = dict(gameday='2026-12-31', gametime='20:15', home_score='10', away_score='0')
        self.state = dict(season='2026', season_type='regular', week=17)

    def test_kickoff_and_rollover(self):
        self.assertEqual(weekly.first_kickoff([self.game]), datetime(2027, 1, 1, 1, 15, tzinfo=timezone.utc))
        with self.assertRaises(ValueError):
            weekly.first_kickoff([self.game] * 8)
        self.assertFalse(weekly.completed(self.state, 2026, 17, [self.game]))
        self.assertFalse(weekly.completed(self.state, 2026, 16, [dict(self.game, home_score='')]))
        self.assertTrue(weekly.completed(dict(self.state, season_type='post', week=1), 2026, 18, [self.game]))

    def test_scoped_settlement(self):
        con = sqlite3.connect(self.db)
        self.addCleanup(con.close)
        with con:
            for i, league in enumerate(['11','22','33','44','55'], 1):
                con.execute("INSERT INTO prediction_cards(sleeper_user_id,sleeper_username,display_name,league_id,"
                            "league_name,season,week,submitted_at) VALUES(?,'a','a',?,'l',2026,16,'now')",
                            ('99' if i < 5 else '88', league))
                con.execute("INSERT INTO predictions(card_id,market_id,player_id,player_name,position,selection,"
                            "line_taken,heuristic_projection,context_adjustment,final_projection,model_version)"
                            " VALUES(?,'m','12','a','WR','OVER',8,8,0,8,?)",
                            (i, 'old' if i == 3 else 'sleeper-v1:test'))
        client = Mock()
        client.get.side_effect = {
            'league/11/matchups/16':[dict(players_points={'12':10})],
            'league/22/matchups/16':[dict(players_points={'12':0})],
            'stats/nfl/regular/2026/16':{'12':{'pts_half_ppr':8}},
            'league/44/matchups/16':[dict(players_points={})],
        }.__getitem__
        args = (self.db, '99', self.state, {(2026,16):[self.game]}, client)
        self.assertEqual(weekly.settle_finished(*args)['settled'], 3)
        self.assertEqual(weekly.settle_finished(*args)['settled'], 0)
        self.assertEqual([r[0] for r in con.execute('SELECT result FROM predictions ORDER BY id')],
                         ['WIN','LOSS','PUSH','PENDING','PENDING'])

    def test_dashboard_period(self):
        client = Mock()
        client.get.side_effect = {'state/nfl':self.state,'user/99':{'user_id':'99'}}.__getitem__
        args = (self.home, True, client, {(2026,17):[self.game]})
        with patch.object(weekly.markets, 'run', return_value=[]) as run:
            weekly.cycle(*args, datetime(2026,12,30,tzinfo=timezone.utc))
            self.assertEqual(run.call_args.kwargs['expected_user'], '99')
            self.assertEqual(run.call_args.args[0].week, 17)
            weekly.cycle(*args, weekly.first_kickoff([self.game]))
            self.state.update(week=1, season_type='post')
            weekly.cycle(*args, datetime(2027,1,12,tzinfo=timezone.utc))
            run.assert_called_once()

    def test_league_snapshot(self):
        for name in ['player_directory.json','player_cache.json']:
            (self.home / name).write_text('{}')
        league = dict(league_id='22', roster_positions=['LB','WR'], scoring_settings={'rec':1},
                      recent_scores=[{'10':11,'11':8},{'10':13,'11':12}])
        players = {i:dict(position=pos,full_name=i) for i,pos in [('10','WR'),('11','LB'),('12','S')]}
        period = json.dumps(dict(season='2026', week=17, lock_at='2099-01-01T00:00:00Z'))
        with patch.dict(os.environ, DYNASTY_HOME=str(self.home), DASHBOARD_MARKET_PERIOD=period):
            snapshot = build_snapshot(self.home, '2026', 17, league, {'players':list(players)}, players)
        doc = generate_markets(snapshot, cache_path=self.home/'cache.json', markets_dir=self.home,
                               analyser=lambda batch: {})
        self.assertEqual({m['position']:m['line'] for m in doc['markets']}, {'WR':12,'LB':10})
        self.assertTrue(all(m['model_version'].startswith('sleeper-v1:') for m in doc['markets']))
