# Release notes

## 0.2.0 (2026-12-16)

17 checks (13 new, six of them Action Scheduler diagnoses), severity ranking, table/JSON/markdown output, Nagios exit codes, PHP 7.4+. See CHANGELOG.md for the breaking changes.

### Tested commit

- Code tested on branch `wip/round2`: CI run https://github.com/iammehedi1/wp-hosting-doctor/actions/runs/49845467796 (success: static job and all three integration legs; Pages is skipped on branches).
- The merge to `main` adds README, CHANGELOG and this file only, and re-runs the same CI; that run builds and deploys Pages from its own captures.

### Checks run locally (macOS, PHP 8.6.0)

- `vendor/bin/phpunit`: 94 tests, 13955 assertions, OK.
- `vendor/bin/phpstan analyse`: level 8, no errors.
- WP-CLI 3.0.1 against a local WordPress 7.2 on SQLite with Action Scheduler 4.2.0 and the fixture seeded: `wp hosting doctor` in table, JSON and markdown; `--check=bogus` exits 4.
- `php site/build.php <captures> <out>` with the CI artifacts from `gh run download`, served locally and driven with Playwright at 1440x900 and 390x844: no horizontal scroll, no console errors, own-report viewer success and error states, keyboard tab order.

### Checks run in CI only (GitHub Actions, ubuntu-26.04)

- PHPStan level 8, PHPUnit, shellcheck (PHP 8.3).
- Three legs: PHP 7.4 / WordPress 6.5 / Action Scheduler 3.9.3 / MySQL 8.0; PHP 8.1 / WordPress latest / AS latest / MariaDB 11; PHP 8.3 / WordPress latest / AS latest / MariaDB 11 / Redis. Each leg:
  - unit tests on that PHP; `wp package install "$GITHUB_WORKSPACE"`;
  - `tests/fixture/seed.php`, a real `wp action-scheduler run`, then `tests/fixture/seed-after-run.php`;
  - table checksums around a plain boot (control) and around the doctor run: identical;
  - `php tests/fixture/assert-output.php`: 48 to 49 assertions per leg, all PASS, including the privacy sentinels.
- PHP 8.3 leg only: `bin/web-snapshot.php` through PHP-FPM with `cgi-fcgi`, then `--web-snapshot`: OPcache judged from FPM runtime statistics (PASS).
- Pages: built from the same run's three `fixture-*` artifacts; the build refuses to run on a FAIL assertion or a checksum difference.

### Not verified

- MySQL 5.7 and PHP 8.0/8.2/8.4/8.5 were not in the matrix.
- Real production hosts: every CI result comes from synthetic fixture sites.

## 0.1.0 (2026-12-09)

First public release of `wp hosting doctor`: a read-only WP-CLI package with four checks (autoloaded option size, persistent object cache, overdue cron events, PHP memory limits). It offers text and JSON output; the JSON format is schema 1.0.0.

### Tested commit

- Code tested: `951cb70c74b2c8139b6b9df80f202db4d2aed8c2`
- CI run: https://github.com/iammehedi1/wp-hosting-doctor/actions/runs/48335120848 (success: unit, integration, Pages)
- The follow-up commit that adds this file changes only docs and one CSS alignment rule. It re-runs the same CI, and the Pages sample is rebuilt from that run's own fixture capture.

### Checks run locally (macOS, PHP 8.6.0, Composer 2.11.3)

- `composer install && vendor/bin/phpunit`: 38 tests, 76 assertions, OK.
- `php site/build.php <capture> <out>` with the CI artifact downloaded by `gh run download`, then screenshots at 1440x900 and 390x844.
- Not run locally: WP-CLI and WordPress. There is no local Docker, and downloading the WP-CLI phar was blocked in this environment. Every WP-CLI result below comes from CI only.

### Checks run in CI only (GitHub Actions, ubuntu-latest)

- PHPUnit on PHP 8.1, 8.3 and 8.4.
- Disposable WordPress fixture (WordPress 7.2, MariaDB 11 service, PHP 8.3, setup-php WP-CLI):
  - `wp package install "$GITHUB_WORKSPACE"`, then `wp help hosting doctor`.
  - `wp eval-file tests/fixture/seed.php` seeds the bloat: four ~1 MB autoloaded options, one large non-autoloaded option, three overdue events and one future event. `DISABLE_WP_CRON` is true.
  - Control: `tests/fixture/checksum.sh` (CHECKSUM TABLE on every table, plus a sha256 of every option row's name, autoload flag and value MD5) runs around a plain boot. The two results match.
  - `wp hosting doctor` and `wp hosting doctor --format=json`, then the checksum again: `diff` is empty, so the fixture is unchanged.
  - `php tests/fixture/assert-output.php`: 22 of 22 assertions passed. They cover statuses, seeded names, the exclusion of the non-autoloaded option and the future event, and the absence of option values, cron args and DB credentials from both outputs.
  - The suggested autoload next check (`wp option list --autoload=on --fields=option_name,size_bytes ...`) runs and prints names and sizes only.
- Pages: `site/build.php` builds from the same run's `fixture-run` artifact, then `actions/upload-pages-artifact@v5` and `actions/deploy-pages@v5` publish it.

### Publication result

- Repo: https://github.com/iammehedi1/wp-hosting-doctor (public, created by `gh` as `iammehedi1`).
- Pages: https://iammehedi1.github.io/wp-hosting-doctor/ (workflow deploy, success).
- First run 48334686970 failed at `deploy-pages@v4` ("No artifacts named github-pages"). Fixed by moving to the current action majors.

### Verification result (published URL)

- `curl -sSfI`: HTTP 200 for the page, style.css, all three fonts, `sample/doctor.json` and `sample/doctor.txt`.
- The page's commit link and the CI run link match the deployed commit and run.
- Playwright (Chromium) at 1440x900 and 390x844:
  - No horizontal scroll, no failed requests, no console errors.
  - All three Plex fonts load.
  - Four findings render with statuses Fail, Warn, Fail, OK.
  - Heading order is logical.
- Keyboard: 22 tab stops, each with a visible solid outline. The skip link moves to `#main`.
- Link check: every on-page link returned 200, except two github.com links that hit rate limits (429) during the automated check. Those were re-checked after this file was published; see the final report.

### Known blockers

- None open. Limits are listed in README under "Known limits".
