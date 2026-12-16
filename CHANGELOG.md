# Changelog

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
