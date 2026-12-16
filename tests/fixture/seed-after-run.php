<?php
// Run with: wp eval-file tests/fixture/seed-after-run.php, after `wp action-scheduler run` processed the
// failing and ok hooks. A queue run resets stale claims, so these are seeded afterwards.
global $wpdb;
$now     = time();
$actions = $wpdb->actionscheduler_actions;
$claims  = $wpdb->actionscheduler_claims;
$gmt     = static function ( int $ts ): string {
	return gmdate( 'Y-m-d H:i:s', $ts );
};

// A worker that died two hours ago: its claim still holds 5 pending actions, and 3 actions are stuck in-progress.
$wpdb->insert( $claims, array( 'date_created_gmt' => $gmt( $now - 2 * HOUR_IN_SECONDS ) ) );
$claim = (int) $wpdb->insert_id;
$wpdb->query( $wpdb->prepare( "UPDATE $actions SET claim_id = %d WHERE hook = 'hd_fixture_sync_inventory' AND status = 'pending' ORDER BY action_id LIMIT 5", $claim ) );
for ( $i = 1; $i <= 3; $i++ ) {
	$id = as_schedule_single_action( $now - 3 * HOUR_IN_SECONDS, 'hd_fixture_import_batch', array( 'batch' => $i ), 'hd-fixture-import' );
	$wpdb->update( $actions, array( 'status' => 'in-progress', 'claim_id' => $claim, 'attempts' => 1, 'last_attempt_gmt' => $gmt( $now - 2 * HOUR_IN_SECONDS ), 'last_attempt_local' => $gmt( $now - 2 * HOUR_IN_SECONDS ) ), array( 'action_id' => $id ) );
}

// 15,000 completed actions far past the 31-day retention window.
$group = (int) $wpdb->get_var( "SELECT group_id FROM {$wpdb->actionscheduler_groups} WHERE slug = 'hd-fixture-sync'" );
for ( $batch = 0; $batch < 15; $batch++ ) {
	$rows = array();
	for ( $i = 0; $i < 1000; $i++ ) {
		$ts     = $gmt( $now - 90 * DAY_IN_SECONDS + $batch * 1000 + $i );
		$rows[] = $wpdb->prepare( "('hd_fixture_order_note', 'complete', %s, %s, '[]', 'O:30:\"ActionScheduler_SimpleSchedule\":0:{}', %d, 1, %s, %s)", $ts, $ts, $group, $ts, $ts );
	}
	$wpdb->query( "INSERT INTO $actions (hook, status, scheduled_date_gmt, scheduled_date_local, args, schedule, group_id, attempts, last_attempt_gmt, last_attempt_local) VALUES " . implode( ',', $rows ) );
}

// WP-Cron has not fired for two hours: move the queue runner's every-minute event into the past.
$next = wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) );
if ( $next ) {
	wp_unschedule_event( $next, 'action_scheduler_run_queue', array( 'WP Cron' ) );
}
wp_schedule_event( $now - 2 * HOUR_IN_SECONDS, 'every_minute', 'action_scheduler_run_queue', array( 'WP Cron' ) );

WP_CLI::success( 'Seeded part 2.' );
