"""Refresh the trade agent and its Sleeper-ID directory without running the LLM."""
from . import player_directory_agent, sleeper_agent, trade_value_agent


def main() -> None:
    market = trade_value_agent.run(force=True)
    if market.get("degraded_formats"):
        raise SystemExit("Market refresh degraded. Retaining the previous directory.")
    players = sleeper_agent.get_nfl_players()
    if not players or not player_directory_agent.run(players, market, force=True):
        raise SystemExit("Could not build the player directory.")


if __name__ == "__main__":
    main()
