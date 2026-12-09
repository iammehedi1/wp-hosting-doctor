<?php
// Run with: wp eval-file tests/fixture/seed.php
// Seeds deliberate, synthetic bloat into a disposable WordPress. Never run against a real site.
$sentinel = 'HD-FIXTURE-VALUE-'; // must never appear in doctor output

for ( $i = 1; $i <= 4; $i++ ) {
	add_option( "hd_fixture_bloat_$i", str_repeat( $sentinel, 60000 ), '', 'yes' ); // ~1 MB each, autoloaded
}
add_option( 'hd_fixture_large_not_autoloaded', str_repeat( $sentinel, 60000 ), '', 'no' ); // must not count

$now = time();
wp_schedule_single_event( $now - 2 * HOUR_IN_SECONDS, 'hd_fixture_overdue_report' );
wp_schedule_single_event( $now - 30 * MINUTE_IN_SECONDS, 'hd_fixture_overdue_sync', array( 'synthetic-arg' ) );
wp_schedule_event( $now - 3 * DAY_IN_SECONDS, 'hourly', 'hd_fixture_overdue_hourly' );
wp_schedule_single_event( $now + DAY_IN_SECONDS, 'hd_fixture_future_cleanup' );

WP_CLI::success( 'Seeded synthetic bloat.' );
