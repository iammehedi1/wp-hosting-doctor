# wp-hosting-doctor

A read-only WP-CLI package that adds `wp hosting doctor`. It checks four things that commonly explain a slow or unreliable WordPress host:

- **Autoloaded options**: total size and the five largest option names (sizes only, never values).
- **Persistent object cache**: whether an external cache is in use and whether an `object-cache.php` drop-in exists.
- **Overdue cron events**: how many events are late and by how much (hook names only, never arguments).
- **PHP memory limits**: effective `memory_limit` against `WP_MEMORY_LIMIT` and `WP_MAX_MEMORY_LIMIT`.

Each finding reports the observed evidence, a status (`ok`, `warn`, `fail`, `unavailable`) and a practical next check. `unavailable` means the evidence could not be read. It never counts as a pass.

Annotated sample run (real output from the CI fixture of the published commit): https://iammehedi1.github.io/wp-hosting-doctor/

## Install

Needs WP-CLI 2.x and PHP 8.1+. For this release, run it only against a disposable local or CI WordPress.

```sh
wp package install https://github.com/iammehedi1/wp-hosting-doctor.git
# or from a local checkout
git clone https://github.com/iammehedi1/wp-hosting-doctor.git
wp package install ./wp-hosting-doctor
```

Remove it with `wp package uninstall iammehedi1/wp-hosting-doctor`.

## Run

```sh
wp hosting doctor                 # human-readable text
wp hosting doctor --format=json   # stable JSON, see below
```

The command always exits 0 when it runs. Read `overall_status` from the JSON to gate a script.

## Thresholds (heuristics)

| Check | ok | warn | fail |
|---|---|---|---|
| Autoloaded options | < 800 KiB | >= 800 KiB | >= 3 MiB |
| Object cache | external cache in use | none, or drop-in present but unused | never |
| Overdue cron | no event >= 15 min late | any event >= 15 min late | oldest event >= 1 hour late |
| PHP memory | >= 128 MiB or unlimited, constants consistent | < 128 MiB, `WP_MEMORY_LIMIT` above the effective limit, or `WP_MAX_MEMORY_LIMIT` below `WP_MEMORY_LIMIT` | < 64 MiB |

Why these numbers:

- 800 KiB is the WordPress core Site Health default for autoloaded options. 3 MiB is the point where loading `alloptions` on every request (or storing it as one object-cache key) commonly hurts.
- WP-Cron fires on page visits, so a few minutes of lag is normal. 15 minutes means nothing ran; an hour usually means cron is broken (blocked loopback, or `DISABLE_WP_CRON` without a system cron).
- Missing a persistent cache is a warn, not a fail: it is fine for small sites and costly for busy ones.
- The memory check reads the CLI process after WordPress boots. Web requests may use a different php.ini or PHP-FPM pool, and the next check says so every time.

Boundaries are inclusive (`>=`) and every one is covered by a PHPUnit test.

## JSON output (schema 1.0.0)

```json
{
  "schema_version": "1.0.0",
  "tool": "wp-hosting-doctor",
  "tool_version": "0.1.0",
  "generated_at": "2026-01-01T00:00:00Z",
  "read_only": true,
  "overall_status": "fail",
  "counts": { "ok": 1, "warn": 1, "fail": 2, "unavailable": 0 },
  "findings": [
    {
      "id": "autoload_size",
      "title": "Autoloaded options",
      "status": "fail",
      "summary": "...",
      "evidence": { "total_bytes": 4080000, "option_count": 130, "largest_options": [{ "option_name": "...", "bytes": 1020000 }] },
      "thresholds": { "warn": "...", "fail": "..." },
      "next_check": "..."
    }
  ]
}
```

- Finding ids and order are fixed: `autoload_size`, `object_cache`, `cron_overdue`, `memory_limits`.
- `overall_status` is the worst finding, ranked `fail > warn > unavailable > ok`. It is `ok` only when every check is `ok`.
- An evidence value of `null` means it could not be read.
- `schema_version` follows semver: a new field bumps the minor; a removed or renamed field bumps the major.

## What it reads, and what it never touches

- One `SELECT COUNT(*), SUM(LENGTH(option_value))` and one `SELECT option_name, LENGTH(option_value) ... LIMIT 5` over autoloaded rows. It never selects option values.
- `_get_cron_array()`. Hook names and timestamps are kept; arguments are dropped before evaluation.
- `wp_using_ext_object_cache()`, `file_exists(WP_CONTENT_DIR . '/object-cache.php')`, and the cache object's class name. It does not write a test key.
- `ini_get('memory_limit')`, `WP_MEMORY_LIMIT`, `WP_MAX_MEMORY_LIMIT`, `DISABLE_WP_CRON`, `ALTERNATE_WP_CRON`. No other wp-config constants are read.

No writes. CI proves the fixture database is byte-identical before and after a run (see Tests).

## Tests

Unit tests (no WordPress needed):

```sh
composer install
vendor/bin/phpunit
```

They cover every threshold boundary, missing and unparsable evidence, status roll-up, and the JSON shape.

The integration test runs only in GitHub Actions (`.github/workflows/ci.yml`, job `integration`):

1. Start a MariaDB 11 service container, then download and install a throwaway WordPress with WP-CLI.
2. Run `wp package install` from the checked-out commit.
3. Seed deliberate bloat (`tests/fixture/seed.php`): four ~1 MB autoloaded options, one large non-autoloaded option, three overdue cron events and one future event. `DISABLE_WP_CRON` is set with no system cron.
4. Control step: fingerprint the DB (`CHECKSUM TABLE` on every table, plus a hash of every option row), boot WordPress once, then fingerprint again. The two must match.
5. Run `wp hosting doctor` (text and JSON), fingerprint again, and `diff` against the earlier result.
6. Assert the output (`tests/fixture/assert-output.php`). Seeded names and statuses must be found, the non-autoloaded and future items must be ignored, and seeded option values, cron args and DB credentials must not appear.
7. Upload the captured output. The Pages job builds the annotated page from that capture.

## Architecture decisions

- **Pure check classes** (`src/Checks/*`) take plain values (ints, strings, bools, lists) and return a `Finding`. They never call WordPress, which is why PHPUnit can test them without it.
- **One collector** (`src/Collector.php`) is the only WordPress-aware code. It performs read-only calls and hands sizes, names and flags to the checks. Values never cross that line.
- **Report** (`src/Report.php`) owns the schema version, status roll-up and both renderers.
- **Pages from CI, not by hand.** `site/build.php` refuses to build without a real capture, so the published sample always matches the commit it was built from.
- No runtime dependencies. PHPUnit is the only dev dependency.

## Known limits

- Memory evidence comes from the PHP CLI. The doctor cannot see the web SAPI's limit; compare with Site Health.
- Object cache health is state only. It does not measure hit rate or test connectivity, because that would mean writing a key.
- Autoload size is `LENGTH(option_value)` in bytes. Core Site Health measures serialized strings in PHP, so totals can differ slightly.
- Multisite is not handled specially. The checks run against the current site only (`--url` picks the site).
- Thresholds are fixed in this release; there are no flags to change them.
- The WP-CLI integration ran only in GitHub Actions, never against a local WordPress. See `docs/release-notes.md`.

## License

MIT, see `LICENSE`. The Pages site self-hosts IBM Plex Sans and IBM Plex Mono under the SIL Open Font License 1.1.
