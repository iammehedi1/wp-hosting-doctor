# Changelog

## 0.2.1 (2026-12-17)

### Fixed

- `Bytes::parse()` no longer throws a `TypeError` on huge numeric values with a K/M/G suffix; it saturates at `PHP_INT_MAX`.
- Terminal report output preserves valid UTF-8 for multibyte summaries, thresholds, next checks and evidence tables (character-based wrapping, truncation and padding).
- `WebSnapshot::fromJson()` rejects non-scalar `memory_limit` and `generated_at` values with `InvalidArgumentException` instead of coercing with PHP warnings.
- OPcache `max_wasted_percentage` from the CLI `ini_get()` value below 1 is no longer treated as a fraction and multiplied by 100.
- `--check=` with only empty selectors now exits 4 (usage error) instead of running zero checks and reporting OK.
- `cron_overdue` next-step guidance for an oversized cron option without duplicate schedules now refers to the cron option instead of a duplicated hook.
- Test suite: 99 PHPUnit tests.

## 0.2.0 (2026-12-16)

### Added

- 13 new checks: PHP version support (EOL calendar), OPcache (config and, with `--web-snapshot`, PHP-FPM runtime), expired transients, table engines/collations/fragmentation, cron runner, debug display in production, site URLs and HTTPS, and six Action Scheduler diagnoses (past-due backlog, stale claims, failure clusters, scheduling storms, retention, runner).
- Autoload attribution by owner (core, installed plugin, known prefix), including plugins that are no longer installed.
- Severity (status x impact), ranked table output, `--format=markdown`, `--check=<ids|groups>`, `--list`.
- `bin/web-snapshot.php` for judging the web SAPI from PHP-FPM.
- PHPStan level 8, 94 PHPUnit tests, and a 3-leg CI matrix (PHP 7.4/8.1/8.3, WordPress 6.5 and latest, Action Scheduler 3.9.3 and latest, MySQL 8.0 and MariaDB 11, Redis).
- Pages report for all three CI legs and a local viewer for your own JSON report.

### Changed (breaking)

- Exit codes now follow Nagios: 0 ok, 1 warn, 2 fail, 3 unavailable, 4 usage error. 0.1.0 always exited 0.
- Default output is the ranked table; `--format=text` remains as an alias.
- JSON schema 2.0.0: adds `environment`, `exit_code`, `group`, `severity`, `impact` and the `skip` status.
- Minimum PHP lowered from 8.1 to 7.4.

## 0.1.0 (2026-12-09)

- First release: four checks (autoload size, object cache, overdue cron, memory limits), text and JSON output, schema 1.0.0.
