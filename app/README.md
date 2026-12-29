# Private Dynasty Dashboard

This PHP app runs alongside the existing Python tools. Only `app/public/` belongs on the web. The old static dashboard, predictions and calculator are separate deployments. Remove public access to old reports when switching over. This login protects only the new site.

## VPS setup

Use PHP 8.2+ with PDO SQLite, curl and SimpleXML. Allow 512 MB for the CLI player import. Use a dedicated unprivileged service account. Keep the repository outside your web root. From the checkout, as that account, run

```sh
umask 077
export DYNASTY_HOME=/srv/dynasty-data
mkdir -p "$DYNASTY_HOME"
cp -n app/config.example.json "$DYNASTY_HOME/config.json"
read -rs -p 'Admin password: ' password
printf '%s' "$password" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT), PHP_EOL;'
unset password
```

Use Bash for that prompt. Put the resulting hash in `admin`. Generate a separate hash for `viewer` if desired. Enter your Sleeper username in `username`. Protect the config against changes by the web process. The web process needs read access to config and write access to SQLite and its journal directory. Use a dedicated pool and restrict filesystem permissions. Back up the SQLite database with SQLite's backup command.

Set your HTTPS virtual host's document root to the absolute path of **app/public**. Route only index.php to PHP-FPM and serve style.css directly. Deny all other paths, directory listings and PHP source downloads. Keep display_errors off. Set DYNASTY_HOME for both PHP-FPM and cron. Never expose the repository, .env, private config, database, logs, PHP diagnostics or analysis caches through a web alias. Disable caching for authenticated pages at the proxy.

## OpenAI and roster research

Chat is off by default. Set `chat` to true and supply **OPENAI_API_KEY** through the PHP-FPM service's private environment. The pool can explicitly pass through `env[OPENAI_API_KEY] = $OPENAI_API_KEY` from its parent service. Restart the pool after changing it. OPENAPI_KEY is accepted as a fallback for chat. PHP does not parse the Python .env file. Never put secrets in public files, client JavaScript, URLs or forms. The browser submits questions to PHP. Only PHP sends the bearer header to OpenAI. Provider errors are hidden. The key is excluded from the model context. Both signed-in roles can use chat when enabled. Limit spending and access accordingly.

Chat sends the selected roster, picks, value suggestions, matched news headlines, question and up to four recent exchanges to the [Responses API](https://developers.openai.com/api/docs/guides/text). Requests use store=false. History lives in the PHP session per league. Clear chat removes that league's history. Allow at least 60 seconds for PHP-FPM requests.

For optional scheduled analysis, install the repository's Python requirements as described in SETUP.md. Set `analysis` to the absolute path of the virtual environment's Python interpreter. Set the existing AI provider variables for the worker. The Python agent still needs its own provider credentials. The worker overrides DASHBOARD_OUTPUT_PATH to write private report.html. The Analysis link serves a sandboxed copy with scripts disabled. The legacy report's calculator and predictions links require separate deployments. The Python pipeline can incur model charges and still uses its existing contract, ranking and trade data integrations. The PHP app and news import can run independently.

The trade values job runs the existing RosterAudit agent and refreshes player_directory.json, including labelled FantasyPros estimates. The app hides directories older than 14 days. Run values before analysis for the freshest prices. The analysis job builds the shortlist before launching Python. It tries a value refresh if the directory is missing or expired. The Python model may use cached analysis for unchanged inputs.

Dynasty suggestions use 1QB or superflex values. They protect starters, taxi and IR, require at least two spare players above the positional minimum, and consider only priced waiver-tier RosterAudit players for cuts. A suggested swap targets a thinner position on a different roster within 15% of the outgoing value. Check injuries, lineup rules, flex needs and market demand before acting. There are no write calls to Sleeper.

## Approve news providers

No vendor is implicitly approved. Add only feeds or local MCP tools you trust and have permission to use. Replace the empty sources object with your own entries. These examples use placeholder hosts.

```json
{
  "Approved feed": {
    "type": "rss",
    "url": "https://feeds.example.org/nfl.rss",
    "hosts": ["sports.example.org"]
  },
  "Approved wire": {
    "type": "mcp",
    "command": ["/opt/news/bin/nfl-mcp"],
    "tool": "recent_news",
    "arguments": {"sport": "nfl"},
    "hosts": ["wire.example.org"]
  }
}
```

RSS 2.0 needs title, HTTPS link and pubDate. Redirects are disabled. Local MCP uses stdio with newline-delimited JSON-RPC, initialize and tools/call. The executable runs with worker privileges. Use a fixed absolute executable, fixed tool and arguments. It receives PATH and optional provider-specific env from private config. Keep OpenAI credentials out of this provider config. Expect structuredContent or JSON text in this form

```json
{"items":[{"headline":"Player Name returns to practice","player_name":"Player Name","url":"https://wire.example.org/news/123","published_at":"2026-12-28T16:00:00Z"}]}
```

Use real publication timestamps. Optional body text helps name matching. Only exact approved article hosts and the last seven days are accepted. Review name matches for ambiguous players. Failed feeds retain eligible cached stories and mark the job as an error. Refresh news immediately after changing the allowlist. The local Python news path is selected by DYNASTY_HOME. Legacy Python runs without it still invoke the original scrapers.

## Run and schedule

```sh
php -d memory_limit=512M app/run.php players
php app/run.php teams
php app/run.php news
php app/run.php values       # optional Python integration
php app/run.php analysis     # optional Python integration
php app/run.php worker       # drain admin queue once
php app/test.php            # offline fixtures
```

Example crontab for a checkout at /srv/DynastyDashboard

```cron
DYNASTY_HOME=/srv/dynasty-data
* * * * * cd /srv/DynastyDashboard && php -d memory_limit=512M app/run.php worker
15 */4 * * * cd /srv/DynastyDashboard && php -d memory_limit=512M app/run.php all
```

Full refresh updates players at most daily, teams, news and optional analysis. Without sources the news job reports a configuration error. A lock prevents overlapping jobs. Exit 75 means another worker is busy. Admin queues fixed tasks only. Reload Admin to see results. Keep worker logs private.

[Under Sleeper's data model](https://docs.sleeper.com/), a pick's original roster and current owner can differ. Pick history records changes observed at sync time across seasons, including future picks. It cannot reconstruct intervening transactions. Records remain visible through the postseason. The next teams sync switches to draft mode when Sleeper reports off, offseason or pre. If Sleeper lags, set super_bowl_final to an object keyed by NFL season year with the confirmed final whistle time in ISO 8601 format. It applies during the postseason. Regular season restores the record view.

Slots use assigned draft order, linear or snake rounds and traded ownership. Pending orders stay TBD. Before renewal a dynasty league's configured draft rounds can supply a projected rookie board. Custom rules, multiple same-season drafts, live selections and compensatory picks may require commissioner verification. The board describes ownership, not remaining live picks. Prospect matching is deferred.
