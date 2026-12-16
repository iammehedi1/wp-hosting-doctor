# wp-hosting-doctor

A read-only WP-CLI command, `wp hosting doctor`, that finds hosting-level WordPress problems and ranks them by severity, with the evidence, the threshold and the next command to run.

[![CI](https://github.com/iammehedi1/wp-hosting-doctor/actions/workflows/ci.yml/badge.svg)](https://github.com/iammehedi1/wp-hosting-doctor/actions/workflows/ci.yml) [![Release](https://img.shields.io/github/v/release/iammehedi1/wp-hosting-doctor)](https://github.com/iammehedi1/wp-hosting-doctor/releases) [![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

Live sample report, built by CI from three seeded WordPress sites: https://iammehedi1.github.io/wp-hosting-doctor/

Real terminal output from the PHP 8.1 / WordPress 7.2 / MariaDB 11 CI leg (first lines; synthetic `example.test` site):

```text
WP Hosting Doctor 0.2.1 (read-only, schema 2.0.0)
wordpress 7.2  php_cli 8.1.34  database 11.8.10-MariaDB-ubu2404  action_scheduler 4.2.0  wp_cli 3.0.1
Overall: FAIL (exit 2)   fail 10  warn 5  unavailable 0  ok 2  skipped 0

SEVERITY  STATUS       CHECK               SUMMARY
critical  fail         php_version         PHP 8.1.34 (cli): end of life since 2025-12-31: no security fixes.
critical  fail         autoload_size       4.3 MiB autoloaded across 126 options. Largest owner: unknown with 3.9 MiB
                                           (90%). 298.8 KiB belongs to plugins that are not installed.
critical  fail         cron_runner         Cron is not running reliably: a recurring event is 3d 0h late. Mode: system
                                           scheduler expected (DISABLE_WP_CRON), no entry found. No crontab or systemd
                                           entry mentioning wp-cron.php, `wp cron event run` or `wp action-scheduler
                                           run` was readable by this user.
critical  fail         debug_display       Environment "production" (WP_ENVIRONMENT_TYPE constant); WP_DEBUG on.
                                           WP_DEBUG is on and WP_DEBUG_DISPLAY is not false: PHP notices, warnings and
                                           file paths are printed into pages visitors and crawlers see. A 12.1 KiB debug
                                           log sits inside the web root, where it is downloadable unless the web server
                                           blocks it.
critical  fail         site_urls           home https://fixture.example.test, siteurl http://fixture.example.test. home
                                           is https but siteurl is http: wp-admin, login and core assets are linked over
                                           http, causing mixed content and redirect loops behind an HTTPS proxy.
critical  fail         as_past_due         600 actions past due, oldest 2d 0h late. Largest share:
                                           hd_fixture_sync_inventory [hd-fixture-sync] (600). Drain estimate at the last
```

## Why it exists

Site Health answers "is this WordPress install configured sensibly?". On a shared or managed host the slow and broken sites usually fail one level lower: an end-of-life PHP branch, an OPcache that is too small for the codebase, 4 MiB of autoloaded options left by a removed plugin, a `DISABLE_WP_CRON` with no system cron behind it, or an Action Scheduler queue whose runner died mid-batch. This command reads those facts from the CLI, explains them in hosting terms and exits with a Nagios-style code, so the same run works in a ticket and in monitoring.

## Quick start

```sh
wp package install https://github.com/iammehedi1/wp-hosting-doctor.git
wp hosting doctor                          # ranked table, details for every non-ok finding
wp hosting doctor --format=json > report.json
wp hosting doctor --format=markdown        # paste into a ticket
wp hosting doctor --check=action_scheduler # one group, or ids: --check=opcache,cron_runner
wp hosting doctor --list                   # every check id and group
```

Needs PHP 7.4+. Tested with WP-CLI 3.0.1. Open your `report.json` in the [Pages viewer](https://iammehedi1.github.io/wp-hosting-doctor/#own); the file stays in your browser.

Exit codes: `0` ok, `1` warn, `2` fail, `3` unavailable (a check could not read its evidence), `4` usage error. `skip` (for example no Action Scheduler) never changes the exit code.

## How it works

```mermaid
flowchart LR
  CLI[wp hosting doctor] --> C[Collector: WordPress-aware reads]
  C --> P1[Probe/Db: SELECTs, information_schema]
  C --> P2[Probe/ActionSchedulerProbe: store API + SQL]
  C --> P3[Probe/SystemCron: crontab, cron.d, systemd]
  C --> S[optional --web-snapshot from PHP-FPM]
  C --> K[Pure checks: evidence in, Finding out]
  K --> R[Report: severity, ranking, exit code]
  R --> T[table / json / markdown]
```

Decisions that are not obvious:

- **Checks are pure.** Every check takes a plain array of evidence and returns a `Finding`. Only `Collector` and the probes touch WordPress, so the rules are unit-tested with fakes (99 tests) and the integration matrix proves the reads.
- **Severity is status x impact.** A fail on a high-impact check (PHP EOL, autoload) is critical; a warn on a low-impact one is low. The table is ranked by it.
- **The CLI is not the web server.** OPcache and PHP version are judged from the CLI unless you pass `--web-snapshot`, a JSON file produced by `bin/web-snapshot.php` run through PHP-FPM itself:

  ```sh
  SCRIPT_FILENAME=$(wp package path iammehedi1/wp-hosting-doctor)/bin/web-snapshot.php REQUEST_METHOD=GET \
    cgi-fcgi -bind -connect /run/php/php-fpm.sock > web.json
  wp hosting doctor --web-snapshot=web.json --check=php
  ```

  The snapshot script refuses to answer an HTTP request (it returns 403 when `REMOTE_ADDR` is set).
- **Action Scheduler is diagnosed, not counted.** Six checks use the store API (`query_actions`, `action_counts`, `fetch_action`) and read-only SQL against `actionscheduler_*`: past-due backlog by hook and group with a drain estimate, claims held past Action Scheduler's own failure period, failures clustered by hook and classified (missing callback, timeout, fatal, exception) from the log message formats, storms of identical pending actions, table growth against the retention period, and the runner (WP-Cron vs system cron, queue lag, last completion). Log messages and action args are never printed.
- **Attribution.** Autoloaded options, transients and tables are attributed to core, an installed plugin slug or a known prefix, so "290 KiB from a plugin that is not installed" is a finding, not a guess.

## Checks

| Id | Group | Fails when (summary) |
|---|---|---|
| `php_version` | php | branch past end of life (warn within 180 days); CLI and web on different branches warns |
| `memory_limits` | php | effective limit below 128 MiB or inconsistent `WP_*_MEMORY_LIMIT` (warn) |
| `opcache` | php | off on the web SAPI, OOM/hash restarts, cache full, hit rate < 80% after 1 h |
| `autoload_size` | database | >= 3 MiB autoloaded (warn at 800 KiB); top owners listed |
| `expired_transients` | database | >= 50,000 expired rows or 32 MiB (warn at 1,000 or 1 MiB) |
| `table_health` | database | a core table not on InnoDB; plugin MyISAM, mixed collations, fragmentation warn |
| `object_cache` | cache | drop-in present but backend disconnected; version mismatch warns |
| `cron_overdue` | cron | oldest event >= 1 h late; duplicate schedules, 1 MiB cron option warn |
| `cron_runner` | cron | recurring events >= 1 h late; `DISABLE_WP_CRON` with no system cron entry warns |
| `debug_display` | config | production with errors displayed; debug.log in the web root warns |
| `site_urls` | config | https home with http siteurl, or different hosts |
| `as_past_due` | action_scheduler | oldest >= 1 day late or >= 10,000 past due |
| `as_stale_claims` | action_scheduler | stale claims >= allowed concurrent batches (the queue is blocked) |
| `as_failures` | action_scheduler | a hook with >= 100 failures, >= 50% failure rate, or a stopped recurring action |
| `as_storms` | action_scheduler | >= 1,000 identical pending copies or >= 10,000 creations per hour |
| `as_retention` | action_scheduler | >= 250k rows or 2 GiB; cleanup action a day late warns |
| `as_runner` | action_scheduler | past-due actions and nothing completed in the last hour |

Every finding in JSON (schema 2.0.0) carries `id`, `group`, `title`, `status`, `severity`, `impact`, `summary`, `evidence`, `thresholds` and `next_check`.

## Compatibility and test matrix

CI runs PHPStan level 8 (with `phpVersion: 70400`), PHPUnit and shellcheck, then installs the package with `wp package install` into three disposable WordPress sites, seeds every problem above and asserts each one is found:

| Leg | PHP | WordPress | Action Scheduler | Database | Extra |
|---|---|---|---|---|---|
| 1 | 7.4 | 6.5 | 3.9.3 | MySQL 8.0 | |
| 2 | 8.1 | latest | latest | MariaDB 11 | |
| 3 | 8.3 | latest | latest | MariaDB 11 | Redis + redis-cache, PHP-FPM web snapshot |

Each leg checksums every table before and after the run and fails if anything changed. The Pages build refuses to publish if any assertion failed or a checksum differs.

## Compared with alternatives

- **`wp doctor check` (wp-cli/doctor-command):** a configurable rule runner (core updates, plugin counts, constants). Good for policy checks you define; it has no OPcache, PHP EOL, Action Scheduler or attribution logic. The two work side by side.
- **Site Health:** in the dashboard, aimed at site owners, web SAPI only. It flags autoload over 800 KiB but not who owns it, and it does not look at cron runners or Action Scheduler.
- **Query Monitor:** per-request profiling in the browser. Use it after this tool points at a slow plugin; it does not see queue backlogs or server configuration over time.

## Limits and safety

- Read-only: SELECTs, `information_schema`, `get_option`/`wp_cache_get` style reads, file stats, `crontab -l`. Object-cache reads can populate the cache, as any page view would.
- Printed: option, hook, table and plugin names, sizes and counts, and the `home`/`siteurl` URLs. Never printed: option values, action args, log messages, crontab lines, DB credentials. CI asserts this with sentinel values.
- On very large `actionscheduler_*` tables (millions of rows) the GROUP BY queries can take seconds; use `--check=` to skip that group on a busy primary.
- Thresholds are heuristics from hosting practice, written into every finding so you can disagree with them.

## Related tools

- [slowlog-lens](https://github.com/iammehedi1/slowlog-lens): WordPress-aware PHP-FPM slowlog analyzer; use it after a doctor finding points to a slow site to name the plugin or theme behind the requests.
- [fpm-capacity-planner](https://github.com/iammehedi1/fpm-capacity-planner): Sizes PHP-FPM pools from memory, traffic and service times; use it when memory or object-cache findings point to worker pressure or an undersized pool.
- [nginx-wp-lint](https://github.com/iammehedi1/nginx-wp-lint): WordPress-aware nginx config linter; use it to check nginx caching, timeouts and FastCGI settings behind the hosting problems the doctor reports.
- [cache-blockers](https://github.com/iammehedi1/cache-blockers): WordPress plugin that names what blocks a page cache; use it when object-cache or page-cache findings need a source inside WordPress.

## License

MIT. See [LICENSE](LICENSE). Fonts on the Pages site (Barlow, JetBrains Mono) are under the SIL Open Font License.
