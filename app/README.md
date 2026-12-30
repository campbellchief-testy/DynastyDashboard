# Deploy Dynasty Dashboard on lukesplace.net

Run the deployer as root to manage system cron. Run data jobs as the PHP-FPM subscription user. Use PHP 8.2+ with PDO SQLite, curl and SimpleXML in both CLI and FPM. If the system PHP differs, use the matching Plesk binary, for example `/opt/plesk/php/8.4/bin/php`. PHP needs access to the checkout and private folder under the vhost. Serve the site over HTTPS with index.php as a directory index.

On Linux under `/var/www/vhosts`, root deployments require the verified PHP-FPM pool account. Check the pool with `ps -eo user:40,args | grep '[p]hp-fpm: pool lukesplace.net'`. The file owner of `httpdocs` can be a different user. For the account observed on lukesplace.net, run the following in your root shell before deploying. Recheck the name after any hosting changes.

```bash
export DASHBOARD_FPM_USER=lukesplace.net_yfmsvqyc02g
```

The deployer can transfer the app's private directory from root or the previous httpdocs owner and then uses `runuser` to build the release as the specified account. Run cron and imports as the same user. The account needs access to the checkout, PHP binary and private parent directory, plus permission to publish into httpdocs. Keep the dashboard data directory at 0700.

## First deployment

Place the checkout in `/var/www/vhosts/lukesplace.net/dashboard`. Run

```bash
cd /var/www/vhosts/lukesplace.net/dashboard
/opt/plesk/php/8.4/bin/php scripts/deploy.php
```

The first interactive run asks for the Sleeper username, whether to enable the RSS catalogue and an admin password. It stores only the password hash. To customise first, copy app/config.example.json to the private config path below, use mode 0600 and supply an admin hash. The deployer leaves existing configuration in place.

If the destination already contains a static site or separately installed tools, the script stops. Review the folder for custom files and take a backup first. To archive the **entire** old dashboard folder privately and replace it, run `php scripts/deploy.php --adopt` once. Any old web server rules and custom files remain in the archive. Disable older scheduled jobs that write public index.html or publish JSON into httpdocs.

The app is served at [lukesplace.net/dashboard/](https://lukesplace.net/dashboard/). Sign in and check Admin, Predictions and Trade calculator. All three require the dashboard login. Predictions uses the same configured Sleeper username or numeric ID and session. Only admins can submit picks. The standalone Predictions login still uses authorised_users.json.

After sign-in, Overview lists all synced leagues with a combined record and links to team dashboards. Division and overall leads include ties. Playoff status follows published matchups and brackets. The first Teams and picks refresh after upgrading fills the new columns. The hourly teams job keeps them current. The overview totals remaining firsts and seconds by draft year, including projected boards and excluding unknown ownership. Select a league’s early picks to open its draft plan. The needs summary counts each positional priority across the first two round recommendations, excluding best-value suggestions.

## After each update

```bash
cd /var/www/vhosts/lukesplace.net/dashboard
git pull --ff-only && /opt/plesk/php/8.4/bin/php scripts/deploy.php
```

Only the root deployment updates system cron. It validates the PHP files, creates any missing database tables, stages a versioned private copy of the web code and publishes fixed PHP entry points and static assets. It moves the previous public folder to private storage before switching directories. A short interruption is possible. If the final move fails it attempts to restore the previous folder. To revert code, check out a known good revision with the deployer and deploy again. Refresh PHP-FPM's opcode cache if your host disables timestamp checks.

## Files and SQLite

All paths are relative to `/var/www/vhosts/lukesplace.net/`. The deployer derives this directory from its location.

| Path | Contents |
|---|---|
| `dashboard/` | Git checkout, CLI jobs, Python source and authorised_users.json |
| `httpdocs/dashboard/` | Public entry points, CSS and JavaScript |
| `private/dynasty-dashboard/openai.key` | Optional server-only OpenAI credential, mode 0600 |
| `private/dynasty-dashboard/config.json` | Private setup and permissions |
| `private/dynasty-dashboard/dashboard.sqlite` | Players, snapshots, news, pick history, jobs, login throttling, prediction cards, picks and results |
| `private/dynasty-dashboard/releases/` | Private PHP releases and previous public folders |

There is one active SQLite database. Its temporary -wal and -shm files belong to SQLite. Leave them alone. The generated forecast JSON, news provider configuration, reports and logs remain separate. The deployer retains earlier releases. When pruning, preserve the current release named by `httpdocs/dashboard/.dynasty-release` and any releases still needed by archived launchers.

The deployed routes and checkout's PHP jobs resolve the shared database automatically. The Python settlement command also discovers it in this layout. Remove legacy PREDICTIONS_DB_PATH overrides, local_config.php overrides and conflicting DYNASTY_HOME settings from cron and the shell. For other scripts, use these settings

```bash
export DYNASTY_HOME=/var/www/vhosts/lukesplace.net/private/dynasty-dashboard
export PREDICTIONS_DB_PATH="$DYNASTY_HOME/dashboard.sqlite"
export DASHBOARD_DATA_DIR="$DYNASTY_HOME/agent-data"
export DASHBOARD_AUTH_DIR=/var/www/vhosts/lukesplace.net/dashboard
export DASHBOARD_OUTPUT_PATH="$DYNASTY_HOME/report.html"
```

Use the private key prompt below or a private service environment. Never put keys, the checkout, databases, backups or logs in httpdocs. For chat and scheduled analysis, follow the sections below. Deployment prepares Python privately. Only jobs run agents.

## Existing databases and backup

For a new installation skip migration. If moving an existing dashboard database, stop writers first, back up the old database using the SQLite CLI and place that backup at the new private dashboard.sqlite path **before first deployment**. Copy the existing private config.json as well. Never overwrite an existing destination database.

For an existing separate Predictions database, pause submissions, settlement and workers during cutover. After deployment and before allowing new cards, run once from the checkout, substituting the actual old path

```bash
php scripts/import_predictions.php /absolute/private/path/to/predictions.sqlite
```

The importer opens the old database read-only, checks both table layouts and creates a private pre-import backup. It copies card and pick IDs, submitted lines and settled results in a transaction. It refuses to merge into nonempty prediction tables. Verify History and the leaderboard before resuming jobs. Keep the original file as a backup.

For a consistent routine backup with the SQLite CLI, use

```bash
umask 077
cd /var/www/vhosts/lukesplace.net/private/dynasty-dashboard
sqlite3 dashboard.sqlite ".backup 'dashboard-$(date +%Y%m%d-%H%M%S).sqlite'"
```

Back up config.json and any generated files you need separately.

## Initial data and scheduling

Run these from the checkout. The news job needs approved sources.

```bash
php -d memory_limit=512M app/run.php players
php app/run.php teams
php app/run.php news
```

## Automatic cron setup

On Linux under /var/www/vhosts, every successful root deployment creates or updates `/etc/cron.d/dynasty-dashboard` with the verified DASHBOARD_FPM_USER and the PHP binary that ran deployment. No duplicate entries are appended. An unchanged managed file is left alone. The cron service must be installed and running. Times follow the server timezone.

| Job | Schedule |
|---|---|
| players | Daily at 03:20 |
| teams | Hourly at minute 10 |
| news | Every half hour at minutes 00 and 30 |
| worker | Every two minutes, starting at minute 01 |
| scheduled | Every four hours at minute 40, inactive until enabled |

If the file was previously created by hand, review it and supply `--adopt-cron` once to back it up privately in the cron directory and replace it. The flag applies to the whole dedicated file. Remove duplicate dashboard schedules from other crontabs or Plesk Scheduled Tasks. Use `--skip-cron` to leave the existing system schedule untouched. Direct non-root deployments only publish the site. A cron installation failure after publication returns an error and leaves the new site in place.

Automatic model calls require explicit opt-in with `--enable-agents`. The worker can execute paid tasks queued in Admin. Logs go to the private data folder as players.log, teams.log, news.log, worker.log and scheduled.log. Configure log rotation on the host.

## OpenAI and roster research

For an existing installation, run this once from an interactive root SSH terminal after pulling the update.

```bash
cd /var/www/vhosts/lukesplace.net/dashboard
export DASHBOARD_FPM_USER=lukesplace.net_yfmsvqyc02g
/opt/plesk/php/8.4/bin/php scripts/deploy.php --set-openai-key --enable-chat
```

If Admin already shows the OpenAI key as configured, redeploy with just `--enable-chat`. This persists separately from scheduled analysis. Check Admin → Roster chat and open Teams → Roster chat to ask a question. The overview has no selected roster. All signed-in users can use enabled chat and incur API charges.

Paste the key only at the hidden prompt. It is saved outside the checkout and web root in private/dynasty-dashboard/openai.key and persists across redeployments. Repeat `--set-openai-key` to rotate it. The format check makes no network request. Omit `--enable-chat` to leave the existing chat setting unchanged. Set `chat` to false in config.json to disable chat. Both signed-in roles can use enabled chat and API charges apply.

The private key file takes precedence over OPENAI_API_KEY and the legacy OPENAPI_KEY environment fallback. PHP passes OPENAI_API_KEY to the Python analysis and prediction processes. Direct Python commands outside the PHP runner still require their own provider environment. Keep keys out of shell arguments, cron, public files, source control and browser forms. The browser submits questions to PHP. Only PHP sends the bearer header to OpenAI for chat. Provider errors are hidden.

Chat sends the selected roster, picks, value suggestions, matched news headlines, question and up to four recent exchanges to the [Responses API](https://developers.openai.com/api/docs/guides/text). Requests use store=false. History lives in the PHP session per league. Clear chat removes that league's history. Allow at least 60 seconds for PHP-FPM requests.

Roster analysis and predictions default to `gpt-5.4-mini`. Set `agent_model` in private config.json to override the OpenAI model for both PHP-run jobs. The separate `chat_model` controls chat and individual player reviews. Deployment migrates the former `gpt-5-mini` setting. Check any standalone OPENAI_MODEL or AI_MODEL overrides if a previous model still appears in the private analysis log.

If Admin reports “Model unavailable”, check the project’s [available models](https://developers.openai.com/api/reference/resources/models/methods/list). The pipeline stops making further requests for that run after persistent model, quota or authentication errors. Existing cached reviews stay available with a warning if a refresh fails.

## Python agents on an existing VPS

Install Python 3.11 or newer with venv, ensurepip, SQLite and SSL on the host. On Debian or Ubuntu use the matching venv package, such as python3.11-venv. If needed, export DASHBOARD_PYTHON with the absolute interpreter path before deployment. The deployer leaves OS packages alone.

Run as root after updating the checkout. Add `--set-openai-key` if the private key has not been saved yet. Enabling the agents allows recurring billable model calls.

```bash
cd /var/www/vhosts/lukesplace.net/dashboard
git pull --ff-only
export DASHBOARD_FPM_USER=lukesplace.net_yfmsvqyc02g
/opt/plesk/php/8.4/bin/php scripts/deploy.php --enable-agents
sudo -u "$DASHBOARD_FPM_USER" /opt/plesk/php/8.4/bin/php -d memory_limit=512M app/run.php all
```

Subsequent deployments retain the schedule setting. Use `--disable-agents` to stop scheduled runs. Admin and manual jobs remain available. Use `app/run.php values` for a free refresh without model calls. Full refresh runs the free values job when no model key is available. The scheduled job runs analysis and, for configured open weeks, predictions. Analysis refreshes missing or week-old values first. The private report is served through the authenticated Analysis link.

Deployment installs requirements.txt as the subscription account under private/dynasty-dashboard/python, verifies imports and dependencies, then saves the interpreter path in config.json. It reuses a healthy matching environment and preserves the previous environment on replacement failure. Use `--rebuild-python` for a fresh install or to replace an existing custom interpreter. Use `--skip-python` to skip setup for this deployment. Generated caches and market files live under private/dynasty-dashboard/agent-data. The initial setup copies existing caches and market documents from the checkout if absent.

[Values by RosterAudit.com](https://rosteraudit.com) come from its [public rankings API](https://rosteraudit.com/developers/). The agent calculates trade suggestions locally. Active [Over The Cap contracts via nflverse](https://nflreadr.nflverse.com/reference/load_contracts.html) use the [DynastyProcess ID map](https://github.com/dynastyprocess/data). These sources require outbound HTTPS and no API key. Unmatched contracts stay unknown.

The trade values job runs the existing RosterAudit agent and refreshes player_directory.json, including labelled FantasyPros estimates. The app hides directories older than 14 days. Run values before analysis for the freshest prices. The analysis job builds the shortlist before launching Python. It tries a value refresh if the directory is missing or expired. The Python model may use cached analysis for unchanged inputs.

Dynasty suggestions use 1QB or superflex values. They protect starters, taxi and IR, require at least two spare players above the positional minimum, and consider only priced waiver-tier RosterAudit players for cuts. A suggested swap targets a thinner position on a different roster within 15% of the outgoing value. Check injuries, lineup rules, flex needs and market demand before acting. There are no write calls to Sleeper.

## Player reviews and trade values

After the update, run Roster analysis once from Admin. Expand a player in the roster to see the latest league-specific action, contract, depth and news. Each snapshot in agent-data/league_snapshots belongs to one username, season and league. The application checks current roster membership before displaying it. Quiet leagues make no model request. The league model picks up to eight actionable players. When chat is enabled, Get AI review requests a separate billable review for that player and roster, saved in the current session. Expanding a row is free.

Pick equivalents use the highest draft pick threshold reached in the league’s format. A player below the least expensive pick is labelled accordingly. Unpriced players have no reliable equivalent. Explore trade loads the player on Side A in the correct format. The calculator keeps the point values for arithmetic and withholds a verdict until both sides have priced assets. Back to dashboard returns to that team and player.

A partial news refresh reports source counts, a warning and the cached entry count. A complete outage still fails. The built-in ESPN feed can use the official UK feed if the primary feed is unavailable. A custom hosts list excluding www.espn.co.uk disables that fallback. The importer keeps the same source permissions, honours HTTP client errors and keeps only eligible entries from the last seven days.

## Approve news providers

The example configuration enables the RSS catalogue in `app/feeds.json`. It includes the 32 team sites, Pro Football Rumors, NFL Trade Rumors, Yahoo Sports, CBS Sports, ESPN and FantasyPros. Existing installations can opt in with `"rss_catalog": true`. Set it to false for a custom allowlist only. Verify your right to store and display content before use. RotoWire is excluded.

By default an enabled catalogue feed may cache headlines and links for private display only. No feed receives AI permission automatically. In the private config, each key under `sources` overrides a catalogue entry by exact name or adds a custom feed. Set `enabled` or `storage_allowed` to false to stop collection. Admin can pause and resume a configured source, but cannot grant additional permissions or change commands. Pausing hides its stories immediately and excludes them from future inputs. Refresh news to clear paused entries. Existing reports, submitted cards and earlier chat messages are separate records.

After confirming permission, use the following structure for a source you control. These examples use placeholder hosts.

```json
{
  "Approved feed": {
    "type": "rss",
    "url": "https://feeds.example.org/nfl.rss",
    "hosts": ["sports.example.org"],
    "display_allowed": true,
    "storage_allowed": true,
    "ai_allowed": true,
    "chat_allowed": true,
    "predictions_allowed": true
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

## Recency and weekly predictions

The dashboard, roster agent and chat use the last seven days. Recency weight halves every 48 hours. Source type, direct headline mentions and speculation affect ranking. The weights express editorial priority, not probabilities. The importer retains eligible stories when feeds roll over, trims padded CBS links and corrects implausibly future ESPN timestamps when the UTC interpretation is already in the past. Refreshes respect ETag and Last-Modified where available.

The weekly prediction agent requires both `ai_allowed` and `predictions_allowed`. Chat requires both `ai_allowed` and `chat_allowed`. Roster analysis requires `ai_allowed`. Disabling display alone does not disable AI use. Only grant the permissions you have verified. Without eligible stories the existing weekly model can still use roster facts and may incur API charges.

Weekly news expires after 72 hours and its ranking weight halves every 24 hours. Only direct, uniquely resolved Sleeper player matches with availability, transaction or usage headlines qualify. Rumour and analysis feeds, speculative headlines and body-only mentions are excluded. The top three distinct headlines per player are supplied with source, event type, publication time and age band. These are heuristic filters. They can miss an update or misclassify a headline. Sleeper status still controls eligibility. The model's existing adjustment limit is three points in either direction.

Run `php app/run.php teams` to refresh the account, standings and fixtures. The summary ranks by win percentage (half credit for ties), then points for. Divisions use Sleeper's own names and roster assignments. Playoff opponents and placement games come from published matchups and brackets. Commissioner seeding can differ from this summary.

With Python installed, `--enable-agents` enables the four-hour schedule. Run analysis once for the player caches. Then use `php app/run.php predictions` or Admin → Sync weekly predictions. Each run checks Sleeper's NFL season and week. New cards pause outside regular weeks 1–18. The first NFL kickoff from the [nflverse schedule](https://nflreadr.nflverse.com/reference/load_schedules.html) closes all cards. Unconfirmed schedules pause generation. An optional matching `predictions` config object with season, week and ISO lock_at can shorten the window. No weekly edits are needed. Generation may use paid model calls.

New cards use each league's Sleeper player points from up to four previous weeks. With no history, offensive estimates use position and reception assumptions. IDP requires scored history. After Sleeper advances and all scheduled games have scores, the same job grades submitted cards using each league's players_points. Legacy Half-PPR cards use Sleeper Half-PPR stats. Missing points remain pending for retry. Use `php app/run.php settle` to retry without a model call. Check Admin and private predictions.log if a source is unavailable.

Deploy the updated Predictions card and submission handler together. A changed line requires the player to review the card again. Previously submitted lines and settlement are unchanged. The publisher refuses to replace locked weeks, change an existing deadline or overwrite individually timed markets. Keep provider logs private.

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

Full refresh updates players at most daily, teams, news and optional analysis. Without sources the news job reports a configuration error. A lock prevents overlapping jobs. Exit 75 means another worker is busy. Admin queues fixed tasks only. Reload Admin to see results. Keep worker logs private.

[Under Sleeper's data model](https://docs.sleeper.com/), a pick's original roster and current owner can differ. Pick history records changes observed at sync time across seasons, including future picks. It cannot reconstruct intervening transactions. Records remain visible through the postseason. The next teams sync switches to draft mode when Sleeper reports off, offseason or pre. If Sleeper lags, set super_bowl_final to an object keyed by NFL season year with the confirmed final whistle time in ISO 8601 format. It applies during the postseason. Regular season restores the record view.

Team pages show next draft capital year-round, including original and acquired picks, outgoing trades and observed changes. The Teams job reads published draft orders and filters completed selections in live drafts. Without a published draft, dynasty projections assume the configured round count continues. Redraft and keeper leagues await a published board. Early-round advice is a local estimate using position requirements, flex slots, scoring and depth outside IR and taxi. Where enough rosters have current prices, it compares the strongest players at each position by trade value. Redraft advice assumes a reset. The optional AI draft review uses the existing paid roster chat.

Slots use assigned draft order, linear or snake rounds and traded ownership. Pending orders stay TBD. Before renewal a dynasty league's configured draft rounds can supply a projected rookie board. Custom rules, multiple same-season drafts, live selections and compensatory picks may require commissioner verification. Prospect matching is deferred.
