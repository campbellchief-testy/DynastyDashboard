"""Join nflverse active Over The Cap contracts to Sleeper through DynastyProcess IDs."""
import csv
import gzip
import io
from collections.abc import Sequence
from datetime import datetime, timedelta, timezone

import httpx

from .common import is_timestamp_stale
from .schemas import ContractInfo, ContractLookupPlayer
from .sleeper_agent import load_player_cache, save_player_cache

CONTRACT_URL = "https://github.com/nflverse/nflverse-data/releases/download/contracts/historical_contracts.csv.gz"
IDS_URL = "https://raw.githubusercontent.com/dynastyprocess/data/master/files/db_playerids.csv"
FRESHNESS = timedelta(days=7)
SOURCE = "Over The Cap via nflverse"


def index_contracts(ids: str, contracts: str) -> dict[str, ContractInfo]:
    """Ignore ambiguous IDs and conflicting active deals. Extensions can start after signing."""
    by_pid: dict[str, set[str]] = {}
    by_gsis: dict[str, set[str]] = {}
    for row in csv.DictReader(io.StringIO(ids)):
        pid, gsis = row["sleeper_id"], row["gsis_id"]
        if pid.isdigit() and gsis.startswith("00-"):
            by_pid.setdefault(pid, set()).add(gsis)
            by_gsis.setdefault(gsis, set()).add(pid)

    now = datetime.now(timezone.utc).isoformat()
    indexed: dict[str, ContractInfo] = {}
    ambiguous = set()
    for row in csv.DictReader(io.StringIO(contracts)):
        if row["is_active"] != "TRUE":
            continue
        matches = by_gsis.get(row["gsis_id"], set())
        if len(matches) != 1:
            continue
        pid = next(iter(matches))
        if len(by_pid[pid]) != 1:
            continue
        if pid in indexed:
            ambiguous.add(pid)
            continue
        year, years = row["year_signed"], row["years"]
        if not year.isdigit() or not years.isdigit() or int(years) < 1:
            continue
        span = f"{years} year{'s' if years != '1' else ''} signed in {year}"
        if row["value"].replace(".", "", 1).isdigit():
            span += f" for ${row['value']}M"
        indexed[pid] = {"found": True, "source": SOURCE, "contract_updated_at": now,
                        "contract_span": span, "otc_id": row["otc_id"]}
    for pid in ambiguous:
        del indexed[pid]
    if not indexed:
        raise ValueError("No active contracts matched the Sleeper ID mapping")
    return indexed


def fetch_contracts() -> dict[str, ContractInfo]:
    with httpx.Client(follow_redirects=True, timeout=45) as client:
        ids = client.get(IDS_URL).raise_for_status().text
        data = client.get(CONTRACT_URL).raise_for_status().content
    return index_contracts(ids, gzip.decompress(data).decode("utf-8-sig"))


def run(players: Sequence[ContractLookupPlayer]) -> dict[str, ContractInfo]:
    pids = {str(p["player_id"]) for p in players if str(p["player_id"]).isdigit()}
    cache = load_player_cache()
    result: dict[str, ContractInfo] = {}
    for pid in pids:
        item = cache.get(pid, {}).get("contract")
        if item and item.get("source") == SOURCE and not is_timestamp_stale(item.get("contract_updated_at"), FRESHNESS):
            result[pid] = item
    if pids == result.keys():
        return result
    indexed = fetch_contracts()
    now = datetime.now(timezone.utc).isoformat()
    for pid in pids:
        info: ContractInfo = indexed.get(pid, {"found": False, "source": SOURCE, "contract_updated_at": now})
        cache.setdefault(pid, {"sleeper_player_id": pid})["contract"] = info
        result[pid] = info
    save_player_cache(cache)
    return result
