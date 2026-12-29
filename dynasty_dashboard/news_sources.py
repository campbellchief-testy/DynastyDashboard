"""
News Agent
Scrapes NFL injury reports, depth chart changes, and trade news from:
- Rotowire
- NFL.com news
- CBS Sports NFL news
Cross-references sources and returns structured news per player.
"""

import httpx
import logging
import time
from datetime import datetime, timezone
from urllib.parse import urljoin
from bs4 import BeautifulSoup
from typing import Optional

from .common import USER_AGENT
from .schemas import NewsItem

log = logging.getLogger(__name__)

HEADERS = {
    "User-Agent": USER_AGENT,
    "Accept": "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8",
    "Accept-Language": "en-US,en;q=0.5",
}


def fetch_html(url: str, retries: int = 2, headers: Optional[dict] = None) -> Optional[str]:
    """Fetch HTML with retry logic and polite delay."""
    for attempt in range(retries + 1):
        try:
            time.sleep(1.5)  # polite crawl delay
            r = httpx.get(url, headers=headers or HEADERS, timeout=15, follow_redirects=True)
            r.raise_for_status()
            return r.text
        except httpx.HTTPStatusError as e:
            log.warning(f"HTTP {e.response.status_code} for {url} (attempt {attempt + 1})")
        except (httpx.RequestError, ValueError) as e:
            log.warning(f"Fetch failed for {url}: {e} (attempt {attempt + 1})")
        if attempt < retries:
            time.sleep(3)
    return None


def scrape_rotowire() -> tuple[list[NewsItem], Optional[str]]:
    """
    Scrape Rotowire NFL news feed.
    Returns (news items, error) — error is None on success (even with 0 items
    found, since that just means nothing new today), or a short reason the
    fetch itself failed, for the per-source health check in orchestrator.py.
    """
    url = "https://www.rotowire.com/football/news.php"
    log.info(f"Scraping Rotowire: {url}")
    html = fetch_html(url)
    if not html:
        log.warning("Rotowire scrape failed")
        return [], "HTML fetch failed"

    soup = BeautifulSoup(html, "html.parser")
    news_items: list[NewsItem] = []

    # Rotowire news cards
    cards = soup.select(".news-update") or soup.select("[class*='news']")

    for card in cards[:50]:  # cap at 50 most recent
        try:
            # Player name — the wildcard fallback below used to match the
            # wrapping ".news-update__playerhead" container, which includes
            # the headline link's text too (e.g. "Josh DownsNursing groin
            # injury"), so it never matched any real roster player.
            player_el = card.select_one(".news-update__player-link, .player-name")
            player_name = player_el.get_text(strip=True) if player_el else None

            # Team
            team_el = card.select_one(".news-update__team, [class*='team']")
            team = team_el.get_text(strip=True) if team_el else None

            # Headline / impact
            headline_el = card.select_one(".news-update__headline, [class*='headline']")
            headline = headline_el.get_text(strip=True) if headline_el else None

            # Body text
            body_el = card.select_one(".news-update__news, [class*='news-text'], p")
            body = body_el.get_text(strip=True) if body_el else None

            # Analysis
            analysis_el = card.select_one(".news-update__analysis, [class*='analysis']")
            analysis = analysis_el.get_text(strip=True) if analysis_el else None

            if player_name and (headline or body):
                news_items.append({
                    "source": "rotowire",
                    "player_name": player_name,
                    "team": team,
                    "headline": headline,
                    "body": body,
                    "analysis": analysis,
                    "url": url,
                    "scraped_at": datetime.now(timezone.utc).isoformat(),
                })
        except (AttributeError, KeyError, TypeError, ValueError) as e:
            log.debug(f"Error parsing Rotowire card: {e}")
            continue

    log.info(f"Rotowire: {len(news_items)} items found")
    return news_items, None


def scrape_nfl_news() -> tuple[list[NewsItem], Optional[str]]:
    """
    Scrape NFL.com news feed.
    Returns (news items, error) — see scrape_rotowire() for the convention.
    """
    url = "https://www.nfl.com/news/"
    log.info(f"Scraping NFL.com: {url}")
    html = fetch_html(url)
    if not html:
        log.warning("NFL.com scrape failed")
        return [], "HTML fetch failed"

    soup = BeautifulSoup(html, "html.parser")
    news_items: list[NewsItem] = []
    seen_links = set()

    cards = soup.select("a[href*='/news/']")

    for card in cards[:50]:
        try:
            link = card.get("href")
            if not link or link in seen_links:
                continue

            headline_el = card.select_one("h3, h2")
            headline = headline_el.get_text(strip=True) if headline_el else None

            body_el = card.select_one("p")
            body = body_el.get_text(strip=True) if body_el else None

            if not headline:
                continue
            seen_links.add(link)

            # Headlines are often formatted "Player: update" - best-effort extraction.
            player_name = headline.split(":", 1)[0].strip() if ":" in headline else None

            news_items.append({
                "source": "nfl_com",
                "player_name": player_name,
                "team": None,
                "headline": headline,
                "body": body,
                "analysis": None,
                "url": link,
                "scraped_at": datetime.now(timezone.utc).isoformat(),
            })
        except (AttributeError, KeyError, TypeError, ValueError) as e:
            log.debug(f"Error parsing NFL.com card: {e}")
            continue

    log.info(f"NFL.com: {len(news_items)} items found")
    return news_items, None


def scrape_cbssports_nfl() -> tuple[list[NewsItem], Optional[str]]:
    """
    Scrape CBS Sports NFL news feed.
    Returns (news items, error) — see scrape_rotowire() for the convention.
    """
    url = "https://www.cbssports.com/nfl/"
    log.info(f"Scraping CBS Sports NFL: {url}")
    html = fetch_html(url)
    if not html:
        log.warning("CBS Sports NFL scrape failed")
        return [], "HTML fetch failed"

    soup = BeautifulSoup(html, "html.parser")
    news_items: list[NewsItem] = []
    seen_links = set()

    cards = soup.select("a[href*='/nfl/news/']")

    for card in cards[:50]:
        try:
            link = card.get("href")
            headline = card.get_text(strip=True)
            if not link or not headline or len(headline) < 10 or link in seen_links:
                continue
            seen_links.add(link)

            full_link = urljoin(url, link)

            # Headlines are often formatted "Player: update" - best-effort extraction.
            player_name = headline.split(":", 1)[0].strip() if ":" in headline else None

            news_items.append({
                "source": "cbssports",
                "player_name": player_name,
                "team": None,
                "headline": headline,
                "body": None,
                "analysis": None,
                "url": full_link,
                "scraped_at": datetime.now(timezone.utc).isoformat(),
            })
        except (AttributeError, KeyError, TypeError, ValueError) as e:
            log.debug(f"Error parsing CBS Sports NFL card: {e}")
            continue

    log.info(f"CBS Sports NFL: {len(news_items)} items found")
    return news_items, None


# Case-insensitive substring markers for "this news item is about an injury"
