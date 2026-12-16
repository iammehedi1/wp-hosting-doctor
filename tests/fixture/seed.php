<?php
// Run with: wp eval-file tests/fixture/seed.php
// Seeds deliberate, synthetic problems into a disposable WordPress. Never run against a real site.
// Part 1: everything that does not need a queue run. seed-after-run.php finishes the job.
global $wpdb;
$sentinel = 'HD-FIXTURE-VALUE-'; // must never appear in doctor output
$now      = time();

// Autoload bloat: four ~1 MB options, an orphan from a plugin that is not installed, one owned by an installed plugin.
for ( $i = 1; $i <= 4; $i++ ) {
	add_option( "hd_fixture_bloat_$i", str_repeat( $sentinel, 60000 ), '', 'yes' );
}
add_option( 'wpseo_fixture_titles_cache', str_repeat( $sentinel, 18000 ), '', 'yes' );
add_option( 'akismet_fixture_stats', str_repeat( $sentinel, 6000 ), '', 'yes' );
add_option( 'hd_fixture_large_not_autoloaded', str_repeat( $sentinel, 60000 ), '', 'no' ); // must not count

// 1,500 expired transients (~1.7 MB) that WordPress would normally purge daily.
$rows = array();
for ( $i = 1; $i <= 1500; $i++ ) {
	$key    = 'hd_fixture_feed_' . md5( (string) $i );
	$rows[] = $wpdb->prepare( '(%s, %s, %s)', "_transient_timeout_$key", (string) ( $now - 3 * DAY_IN_SECONDS ), 'off' );
	$rows[] = $wpdb->prepare( '(%s, %s, %s)', "_transient_$key", str_repeat( $sentinel, 64 ), 'off' );
	if ( 0 === count( $rows ) % 500 ) {
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES " . implode( ',', $rows ) );
		$rows = array();
	}
}

// A legacy plugin table on MyISAM with a latin1 collation.
$wpdb->query( "CREATE TABLE {$wpdb->prefix}hd_fixture_legacy_log (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, msg VARCHAR(190)) ENGINE=MyISAM DEFAULT CHARSET=latin1" );

// home on https, siteurl on http.
update_option( 'siteurl', 'http://fixture.example.test' );

// A debug log inside the web root.
file_put_contents( WP_CONTENT_DIR . '/debug.log', str_repeat( "[01-Jan-2026 00:00:00 UTC] PHP Notice: synthetic fixture line\n", 200 ) );

// WP-Cron: overdue events and one hook scheduled six times with identical args.
wp_schedule_single_event( $now - 2 * HOUR_IN_SECONDS, 'hd_fixture_overdue_report' );
wp_schedule_single_event( $now - 30 * MINUTE_IN_SECONDS, 'hd_fixture_overdue_sync', array( 'synthetic-arg' ) );
wp_schedule_event( $now - 3 * DAY_IN_SECONDS, 'hourly', 'hd_fixture_overdue_hourly' );
wp_schedule_single_event( $now + DAY_IN_SECONDS, 'hd_fixture_future_cleanup' );
for ( $i = 1; $i <= 6; $i++ ) {
	wp_schedule_single_event( $now + $i * HOUR_IN_SECONDS, 'hd_fixture_duplicate_ping', array( 'synthetic-arg' ) );
}

// Action Scheduler.
for ( $i = 1; $i <= 600; $i++ ) {
	as_schedule_single_action( $now - 2 * DAY_IN_SECONDS + $i, 'hd_fixture_sync_inventory', array( 'sku' => "HD-$i" ), 'hd-fixture-sync' );
}
for ( $i = 1; $i <= 1200; $i++ ) {
	as_enqueue_async_action( 'hd_fixture_cart_recalc', array( 'cart' => 'synthetic-arg' ), 'hd-fixture-cart' );
}
for ( $i = 1; $i <= 30; $i++ ) {
	as_schedule_single_action( $now - HOUR_IN_SECONDS + $i, 'hd_fixture_webhook_delivery', array( 'order' => $i ), 'hd-fixture-hooks' );
}
for ( $i = 1; $i <= 12; $i++ ) {
	as_schedule_single_action( $now - HOUR_IN_SECONDS + $i, 'hd_fixture_removed_plugin_hook', array( 'n' => $i ) );
}
for ( $i = 1; $i <= 4; $i++ ) {
	as_schedule_single_action( $now - 5 * HOUR_IN_SECONDS + $i * 60, 'hd_fixture_recurring_report', array() );
}
as_schedule_recurring_action( $now - HOUR_IN_SECONDS, HOUR_IN_SECONDS, 'hd_fixture_recurring_report', array() );
for ( $i = 1; $i <= 20; $i++ ) {
	as_schedule_single_action( $now - 600 + $i, 'hd_fixture_ok_job', array( 'n' => $i ) );
}

WP_CLI::success( 'Seeded part 1.' );
