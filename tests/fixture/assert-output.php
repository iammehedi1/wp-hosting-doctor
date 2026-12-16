<?php
// php tests/fixture/assert-output.php <out-dir>
// Asserts the doctor found every seeded problem, kept the exit-code contract and leaked nothing.
// Leg-specific expectations come from the environment: EXPECT_PHP (ok|warn|fail), EXPECT_CACHE (warn|ok).
$dir  = $argv[1] ?? '';
$read = static function ( string $f ) use ( $dir ): string {
	$s = file_get_contents( "$dir/$f" );
	if ( false === $s ) {
		fwrite( STDERR, "missing $dir/$f\n" );
		exit( 1 );
	}
	return $s;
};
$json = $read( 'doctor.json' );
$text = $read( 'doctor.txt' );
$md   = $read( 'doctor.md' );
$exit = (int) trim( $read( 'exit-code.txt' ) );
$r    = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
$fail = 0;

function check( bool $ok, string $what ): void {
	global $fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $what . "\n";
	$fail += $ok ? 0 : 1;
}

/** @param array<int,array<string,mixed>> $rows */
function row( array $rows, string $key, string $value ): ?array {
	foreach ( $rows as $row ) {
		if ( ( $row[ $key ] ?? null ) === $value ) {
			return $row;
		}
	}
	return null;
}

$ids = array( 'php_version', 'memory_limits', 'opcache', 'autoload_size', 'expired_transients', 'table_health', 'object_cache', 'cron_overdue', 'cron_runner', 'debug_display', 'site_urls', 'as_past_due', 'as_stale_claims', 'as_failures', 'as_storms', 'as_retention', 'as_runner' );
$by  = array_column( $r['findings'], null, 'id' );
check( '2.0.0' === $r['schema_version'] && true === $r['read_only'], 'schema 2.0.0, read_only' );
check( $ids === array_keys( $by ), '17 findings in stable order' );
check( 'fail' === $r['overall_status'] && 2 === $r['exit_code'] && 2 === $exit, 'overall fail, JSON exit_code 2, process exit 2' );
check( null !== $r['environment']['wordpress'] && null !== $r['environment']['action_scheduler'], 'environment names WordPress and Action Scheduler versions' );

$st = static function ( string $id ) use ( $by ): string {
	return (string) $by[ $id ]['status'];
};
check( getenv( 'EXPECT_PHP' ) === $st( 'php_version' ), 'php_version is ' . getenv( 'EXPECT_PHP' ) . ' for PHP ' . PHP_VERSION );
check( 'ok' === $st( 'memory_limits' ), 'memory_limits ok (control)' );
check( in_array( $st( 'opcache' ), array( 'ok', 'warn', 'unavailable' ), true ) && 'cli' === $by['opcache']['evidence']['source'], 'opcache judged from the CLI without a snapshot' );

$a      = $by['autoload_size']['evidence'];
$yoast  = row( $a['by_owner'], 'owner', 'Yoast SEO (not installed)' );
$aki    = row( $a['largest_options'], 'option_name', 'akismet_fixture_stats' );
check( 'fail' === $st( 'autoload_size' ) && $a['total_bytes'] >= 4 * 1020000, 'autoload_size fail with the four ~1 MB options' );
check( null !== $yoast && false === $yoast['installed'], 'orphaned wpseo_ option attributed to Yoast SEO (not installed)' );
check( null !== $aki && 0 === strpos( (string) $aki['owner'], 'Akismet' ), 'akismet_ option attributed to the installed Akismet plugin' );
check( null === row( $a['largest_options'], 'option_name', 'hd_fixture_large_not_autoloaded' ), 'non-autoloaded option excluded' );

$t = $by['expired_transients']['evidence'];
check( 'warn' === $st( 'expired_transients' ) && 1500 === $t['expired_rows'], 'expired_transients warn with exactly 1,500 expired rows' );
check( 'hd_fixture_feed' === ( $t['top_expired_prefixes'][0]['prefix'] ?? null ), 'expired transients grouped by stem' );

$tb = $by['table_health']['evidence'];
check( 'warn' === $st( 'table_health' ) && null !== row( $tb['non_innodb'], 'table', 'wp_hd_fixture_legacy_log' ), 'MyISAM plugin table found (warn, not core)' );
check( null !== row( $tb['collations'], 'collation', 'latin1_swedish_ci' ), 'latin1 collation reported' );

check( getenv( 'EXPECT_CACHE' ) === $st( 'object_cache' ), 'object_cache is ' . getenv( 'EXPECT_CACHE' ) );
if ( 'ok' === getenv( 'EXPECT_CACHE' ) ) {
	$o = $by['object_cache']['evidence'];
	check( 'redis-cache' === $o['provider'] && true === $o['backend_connected'] && 0 === strpos( (string) $o['backend_version'], 'Redis ' ), 'Redis drop-in detected, connected, server version read' );
}

$c = $by['cron_overdue']['evidence'];
check( 'fail' === $st( 'cron_overdue' ) && null !== row( $c['most_overdue'], 'hook', 'hd_fixture_overdue_hourly' ), 'cron_overdue fail lists the 3-day-late hourly event' );
check( 6 === ( row( $c['duplicate_schedules'], 'hook', 'hd_fixture_duplicate_ping' )['copies'] ?? 0 ), 'duplicate schedule with identical args counted (6)' );
check( null === row( $c['most_overdue'], 'hook', 'hd_fixture_future_cleanup' ), 'future event not overdue' );
check( 'fail' === $st( 'cron_runner' ) && true === $by['cron_runner']['evidence']['DISABLE_WP_CRON'], 'cron_runner fail: DISABLE_WP_CRON and nothing runs cron' );
check( 'fail' === $st( 'debug_display' ), 'debug_display fail: WP_DEBUG with display in production' );
check( true === $by['debug_display']['evidence']['debug_log_in_web_root'], 'debug.log inside the web root found' );
check( 'fail' === $st( 'site_urls' ) && false !== strpos( $by['site_urls']['summary'], 'siteurl is http' ), 'site_urls fail: https home, http siteurl' );

$p = $by['as_past_due']['evidence'];
check( 'fail' === $st( 'as_past_due' ) && 600 === ( row( $p['by_hook_and_group'], 'hook', 'hd_fixture_sync_inventory' )['count'] ?? 0 ), 'as_past_due fail: 600 sync_inventory actions grouped by hook' );
check( 'hd-fixture-sync' === ( row( $p['by_hook_and_group'], 'hook', 'hd_fixture_sync_inventory' )['group'] ?? null ), 'past-due backlog carries its group' );
$s = $by['as_stale_claims']['evidence'];
check( 'fail' === $st( 'as_stale_claims' ) && 1 === $s['stale_claims'] && 3 === $s['in_progress_past_failure_period'], 'as_stale_claims fail: 1 stale claim, 3 stuck in-progress' );
$f   = $by['as_failures']['evidence']['by_hook'];
$web = row( $f, 'hook', 'hd_fixture_webhook_delivery' );
$gone = row( $f, 'hook', 'hd_fixture_removed_plugin_hook' );
$rep = row( $f, 'hook', 'hd_fixture_recurring_report' );
check( 'fail' === $st( 'as_failures' ), 'as_failures fail' );
check( 30 === ( $web['failed'] ?? 0 ) && 30 === $web['exception'], 'webhook failures classified as exceptions (30)' );
check( 12 === ( $gone['no_callback'] ?? 0 ), 'removed-plugin hook classified as no callback (12)' );
check( true === ( $rep['recurring_stopped'] ?? null ), 'recurring hook that stopped rescheduling detected' );
$sm = $by['as_storms']['evidence'];
check( 'fail' === $st( 'as_storms' ) && 1200 === ( row( $sm['identical_pending_copies'], 'hook', 'hd_fixture_cart_recalc' )['copies'] ?? 0 ), 'as_storms fail: 1,200 identical pending copies' );
check( 'warn' === $st( 'as_retention' ) && $by['as_retention']['evidence']['past_retention'] >= 15000, 'as_retention warn: 15,000 actions past retention' );
$rn = $by['as_runner']['evidence'];
check( 'warn' === $st( 'as_runner' ) && false !== strpos( (string) $rn['run_queue_event'], 'late' ), 'as_runner warn: WP-Cron queue event late' );
check( 20 === ( $rn['completed_24h_by_context']['WP CLI'] ?? 0 ), 'completions attributed to the WP CLI runner context (20)' );

foreach ( array( 'json' => $json, 'table' => $text, 'markdown' => $md ) as $kind => $body ) {
	check( false === strpos( $body, 'HD-FIXTURE-VALUE' ), "$kind: no option values" );
	check( false === strpos( $body, 'HD-FIXTURE-SECRET' ) && false === strpos( $body, 'customer@example.test' ), "$kind: no Action Scheduler log messages" );
	check( false === strpos( $body, 'synthetic-arg' ) && false === strpos( $body, '"sku"' ), "$kind: no cron or action arguments" );
	check( false === strpos( $body, 'fixture-db-pass' ), "$kind: no DB credentials" );
}
check( 1 === preg_match( '/^critical\s+fail\s+/m', $text ) && false !== strpos( $text, 'next:' ), 'table output ranks critical findings first and shows next checks' );
check( false !== strpos( $md, '| Severity | Status | Check | Summary |' ), 'markdown summary table' );

echo $fail ? "\n$fail assertion(s) failed\n" : "\nall assertions passed\n";
exit( $fail ? 1 : 0 );
