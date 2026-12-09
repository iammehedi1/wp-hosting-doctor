#!/usr/bin/env bash
# Prints a fingerprint of every table plus a per-option hash. Uses `wp db query`, which does not boot WordPress.
set -euo pipefail
WP="wp --path=${WP_PATH:?}"
tables=$($WP db query "SHOW TABLES" --skip-column-names | paste -sd, -)
$WP db query "CHECKSUM TABLE ${tables} EXTENDED" --skip-column-names
$WP db query "SELECT option_name, autoload, MD5(option_value) FROM wp_options ORDER BY option_name" --skip-column-names | sha256sum | sed 's/^/wp_options rows sha256 /'
