"""Synchronise dashboard prediction cards with Sleeper's regular-season clock."""
import argparse
import csv
import io
import json
import math
import os
import sqlite3
import sys
from contextlib import closing
from datetime import datetime, timezone
from pathlib import Path
from typing import Any
from urllib.parse import quote
from zoneinfo import ZoneInfo

import httpx

from . import predictions_generate_markets as markets
from .common import write_json_atomic
from .prediction_settlement_agent import settle_scores

SCHEDULE = "https://raw.githubusercontent.com/nflverse/nfldata/master/data/games.csv"


def games_by_week(text: str) -> dict[tuple[int, int], list[dict]]:
    weeks: dict[tuple[int, int], list[dict]] = {}
    for game in csv.DictReader(io.StringIO(text)):
        if game["game_type"] == "REG":
            weeks.setdefault((int(game["season"]), int(game["week"])), []).append(game)
    return weeks


def first_kickoff(games: list[dict]) -> datetime:
    if not games or any(not g["gameday"] or not g["gametime"] for g in games):
        raise ValueError("No complete kickoff schedule")
    times = [datetime.strptime(g["gameday"] + " " + g["gametime"], "%Y-%m-%d %H:%M")
             .replace(tzinfo=ZoneInfo("America/New_York")) for g in games]
    if len(times) > 1 and len(set(times)) == 1:
        raise ValueError("Kickoff schedule still provisional")
    return min(times).astimezone(timezone.utc)


def completed(state: dict, season: int, week: int, games: list[dict]) -> bool:
    current = int(state["season"])
    phase = state["season_type"]
    advanced = (season < current or (season == current and (
        phase in {"post", "postseason", "off", "offseason"}
        or (phase == "regular" and week < int(state["week"]))
    )))
    return advanced and bool(games) and all(
        game["home_score"].isdigit() and game["away_score"].isdigit() for game in games
    )


def half_ppr(stats: dict) -> dict[str, float]:
    # An absent player or points field is not evidence for a zero or a void.
    scores = {}
    for pid, row in stats.items():
        score = row.get("pts_half_ppr") if isinstance(row, dict) else None
        if isinstance(score, (int, float)) and not isinstance(score, bool) and math.isfinite(score):
            scores[str(pid)] = float(score)
    return scores


def settle_finished(db: Path, user: str, state: dict, schedule: dict, client: Any) -> dict:
    with closing(sqlite3.connect(db.resolve().as_uri()+"?mode=ro", uri=True)) as con:
        cards = con.execute("""
            SELECT c.id, c.league_id, c.season, c.week, MIN(p.model_version LIKE 'sleeper-v1:%')
            FROM prediction_cards c JOIN predictions p ON p.card_id=c.id
            WHERE c.sleeper_user_id=? AND c.status='submitted' GROUP BY c.id
        """, (user,)).fetchall()
    totals = {"settled": 0, "pending": 0, "errors": 0}
    for card, league, year, week, native in cards:
        if not completed(state, year, week, schedule.get((year, week), [])):
            totals["pending"] += 1
            continue
        try:
            if native:
                scores = markets.league_scores(client.get(f"league/{quote(league, safe='')}/matchups/{week}"))
            else:
                scores = half_ppr(client.get(f"stats/nfl/regular/{year}/{week}"))
            counts = settle_scores(db, year, week, scores, user, card)
            totals["settled"] += counts["cards_completed"]
            totals["pending"] += counts["cards_pending"]
        except (ValueError, TypeError, AttributeError, markets.GenerationError, sqlite3.Error) as exc:
            print(f"Scores unavailable for {year} week {week}: {type(exc).__name__}", file=sys.stderr)
            totals["errors"] += 1
            totals["pending"] += 1
    return totals


def cycle(home: Path, publish: bool, client: Any, schedule: dict, now: datetime) -> dict:
    config = json.loads((home / "config.json").read_text())
    login = str(config["username"]).strip()
    state = client.get("state/nfl")
    season = int(state["season"])
    week = int(state.get("week") or 0)
    user = client.get("user/"+quote(login, safe=""))
    uid = str(user.get("user_id") or "")
    if not uid or login.lower() not in {uid, str(user.get("username")).lower()}:
        raise ValueError("Unverified Sleeper identity")
    status = settle_finished(home / "dashboard.sqlite", uid, state, schedule, client)
    status.update(season=season, week=week, phase=state["season_type"], published=0)
    if not publish or state["season_type"] != "regular" or not 1 <= week <= 18:
        return status
    games = schedule.get((season, week), [])
    try:
        kickoff = first_kickoff(games)
    except ValueError as exc:
        status["note"] = str(exc)
        return status
    manual = config.get("predictions") or {}
    deadline = kickoff.isoformat().replace("+00:00", "Z")
    if str(manual.get("season")) == str(season) and manual.get("week") == week and manual.get("lock_at"):
        requested = datetime.fromisoformat(manual["lock_at"].replace("Z", "+00:00"))
        if requested <= kickoff:
            kickoff = requested
            deadline = manual["lock_at"]
    status["lock_at"] = deadline
    if kickoff <= now:
        return status
    args = argparse.Namespace(username=login, season=str(season), week=week, all_leagues=True)
    os.environ["DASHBOARD_MARKET_PERIOD"] = json.dumps({
        "season": str(season), "week": week, "lock_at": status["lock_at"]
    })
    try:
        status["published"] = len(markets.run(args, client=client, expected_user=uid))
    finally:
        os.environ.pop("DASHBOARD_MARKET_PERIOD", None)
    return status


def main() -> int:
    home = Path(os.environ["DYNASTY_HOME"])
    try:
        schedule = games_by_week(httpx.get(SCHEDULE, timeout=25).raise_for_status().text)
        status = cycle(home, "--settle-only" not in sys.argv, markets.SleeperClient(), schedule, datetime.now(timezone.utc))
        write_json_atomic(home / "weekly-status.json", status)
        return int(status["errors"] > 0)
    except Exception as exc:
        print(f"Weekly sync failed: {type(exc).__name__}: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
