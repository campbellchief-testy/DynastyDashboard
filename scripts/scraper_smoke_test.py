"""
Scraper Smoke Test
Hits every news_agent.py source for real (live network, no mocks).

Deliberately NOT named test_*.py: it makes live requests to third-party
sites and an external API, so it must not run on every push/PR alongside
the mocked unit tests. Run manually with:

    python scripts/scraper_smoke_test.py

"""

import logging
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent.parent))

from dynasty_dashboard import news_agent  # noqa: E402

logging.basicConfig(level=logging.INFO, format="%(asctime)s [SMOKE] %(message)s")
log = logging.getLogger("scraper_smoke_test")


def main() -> int:
    failures = []

    for label, scraper in news_agent.SOURCES:
        log.info(f"Checking {label}...")
        items, error = scraper()

        if error:
            failures.append(f"{label}: fetch failed ({error})")
            log.error(f"{label}: FAILED — {error}")
            continue

        if not items:
            failures.append(f"{label}: returned zero items")
            log.error(f"{label}: FAILED — zero items (selectors likely drifted)")
            continue

        malformed = [
            item for item in items
            if not item.get("headline") and not item.get("player_name")
        ]
        if malformed:
            failures.append(f"{label}: {len(malformed)}/{len(items)} item(s) missing headline and player_name")
            log.error(f"{label}: FAILED — {len(malformed)}/{len(items)} malformed item(s)")
            continue

        log.info(f"{label}: OK — {len(items)} item(s)")

    log.info("=" * 60)
    if failures:
        log.error(f"{len(failures)} source(s) failed:")
        for f in failures:
            log.error(f"  - {f}")
        return 1

    log.info("All checked sources returned non-empty, well-formed output.")
    return 0


if __name__ == "__main__":
    sys.exit(main())
