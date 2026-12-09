<?php
// php tests/fixture/assert-output.php <doctor.json> <doctor.txt>
// Asserts the fixture run found the seeded bloat and leaked no option values or cron args.
[ , $jsonFile, $textFile ] = $argv;
$json = file_get_contents( $jsonFile );
$text = file_get_contents( $textFile );
$r    = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
$fail = 0;

function check( bool $ok, string $what ): void {
	global $fail;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $what . "\n";
	$fail += $ok ? 0 : 1;
}

$by = array_column( $r['findings'], null, 'id' );
check( '1.0.0' === $r['schema_version'], 'schema_version is 1.0.0' );
check( true === $r['read_only'], 'read_only flag' );
check( array( 'autoload_size', 'object_cache', 'cron_overdue', 'memory_limits' ) === array_keys( $by ), 'four findings in stable order' );
check( 'fail' === $r['overall_status'], 'overall_status fail' );

$a = $by['autoload_size'];
check( 'fail' === $a['status'], 'autoload_size fail' );
check( $a['evidence']['total_bytes'] >= 4 * 1020000, 'autoload total includes the 4 seeded options' );
$names = array_column( $a['evidence']['largest_options'], 'option_name' );
check( 4 === count( array_filter( $names, fn( $n ) => str_starts_with( $n, 'hd_fixture_bloat_' ) ) ), 'largest_options lists the seeded names' );
check( ! in_array( 'hd_fixture_large_not_autoloaded', $names, true ), 'non-autoloaded option excluded' );

$o = $by['object_cache'];
check( 'warn' === $o['status'] && false === $o['evidence']['external_object_cache'], 'object_cache warn (none configured)' );

$c     = $by['cron_overdue'];
$hooks = array_column( $c['evidence']['most_overdue'], 'hook' );
check( 'fail' === $c['status'], 'cron_overdue fail' );
check( in_array( 'hd_fixture_overdue_report', $hooks, true ) && in_array( 'hd_fixture_overdue_hourly', $hooks, true ) && in_array( 'hd_fixture_overdue_sync', $hooks, true ), 'seeded overdue hooks listed' );
check( ! in_array( 'hd_fixture_future_cleanup', $hooks, true ), 'future event not overdue' );
check( true === $c['evidence']['DISABLE_WP_CRON'], 'DISABLE_WP_CRON evidence' );
check( str_contains( $c['next_check'], 'system scheduler' ), 'cron next check matches DISABLE_WP_CRON' );

$m = $by['memory_limits'];
check( 'ok' === $m['status'] && '256M' === $m['evidence']['WP_MEMORY_LIMIT'], 'memory_limits ok with fixture constants' );

foreach ( array( 'json' => $json, 'text' => $text ) as $kind => $body ) {
	check( ! str_contains( $body, 'HD-FIXTURE-VALUE' ), "$kind output contains no option values" );
	check( ! str_contains( $body, 'synthetic-arg' ), "$kind output contains no cron args" );
	check( ! str_contains( $body, 'fixture-db-pass' ), "$kind output contains no DB credentials" );
}
check( str_contains( $text, '[FAIL] Autoloaded options' ) && str_contains( $text, 'Next check:' ), 'text output renders statuses and next checks' );

exit( $fail ? 1 : 0 );
