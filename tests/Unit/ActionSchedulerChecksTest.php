<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\ActionSchedulerChecks as AS_;
use HostingDoctor\Finding;
use PHPUnit\Framework\TestCase;

/**
 * Fakes the evidence ActionSchedulerProbe collects, so every rule is tested without WordPress.
 */
final class ActionSchedulerChecksTest extends TestCase {
	private const NOW = 1800000000;

	/** @return array<string,mixed> */
	private function healthy(): array {
		return array(
			'loaded'        => true,
			'version'       => '4.2.0',
			'store'         => 'ActionScheduler_HybridStore',
			'sql'           => true,
			'now'           => self::NOW,
			'settings'      => array( 'batch_size' => 25, 'concurrent_batches' => 1, 'time_limit' => 30, 'timeout_period' => 300, 'failure_period' => 300, 'retention_seconds' => 2678400, 'retention_failed_seconds' => 8035200, 'purge_statuses' => array( 'complete', 'canceled' ), 'clean_failed' => true, 'cleanup_batch_size' => 20, 'async_allowed' => true, 'recurring_failure_threshold' => 5 ),
			'counts'        => array( 'pending' => 12, 'complete' => 3000 ),
			'claims_active' => 0,
			'past_due'      => array( 'grace' => 600, 'count' => 0, 'oldest_seconds' => null, 'by_hook' => array() ),
			'stale'         => array( 'claims' => array(), 'running_past_failure' => 0, 'running_by_hook' => array() ),
			'failures'      => array( 'window_seconds' => 604800, 'by_hook' => array() ),
			'storms'        => array( 'duplicates' => array(), 'pending_by_hook' => array(), 'created_by_hook' => array() ),
			'retention'     => array( 'past_retention' => 0, 'failed_past_retention' => 0, 'oldest_complete_seconds' => 86400, 'tables' => array( array( 'table' => 'wp_actionscheduler_actions', 'rows' => 3000, 'bytes' => 2000000 ) ), 'logs_rows' => 9000, 'cleanup_action' => array( 'pending' => true, 'late_seconds' => -3600 ) ),
			'runner'        => array( 'run_queue_next' => self::NOW + 30, 'completed_1h' => 120, 'completed_24h' => 2900, 'by_context_24h' => array( 'WP Cron' => 2900 ), 'last_complete_seconds' => 40, 'system_cron' => array(), 'DISABLE_WP_CRON' => false ),
		);
	}

	/** @param array<string,mixed> $over */
	private function with( array $over ): array {
		return array_replace_recursive( $this->healthy(), $over );
	}

	/** @param list<Finding> $findings */
	private function statuses( array $findings ): array {
		$out = array();
		foreach ( $findings as $f ) {
			$out[ $f->id ] = $f->status;
		}
		return $out;
	}

	public function test_healthy_queue_is_all_ok(): void {
		$this->assertSame( array_fill_keys( AS_::ids(), Finding::OK ), $this->statuses( AS_::evaluate( $this->healthy() ) ) );
	}

	public function test_not_installed_skips_and_post_store_is_unavailable(): void {
		$this->assertSame( array_fill_keys( AS_::ids(), Finding::SKIP ), $this->statuses( AS_::evaluate( array( 'loaded' => false ) ) ) );
		$this->assertSame( array_fill_keys( AS_::ids(), Finding::UNAVAILABLE ), $this->statuses( AS_::evaluate( array( 'loaded' => true, 'sql' => false, 'version' => '2.2.5', 'store' => 'ActionScheduler_wpPostStore' ) ) ) );
	}

	public function test_past_due_thresholds_and_drain_estimate(): void {
		$warnAge = $this->with( array( 'past_due' => array( 'count' => 3, 'oldest_seconds' => 3600 ) ) );
		$this->assertSame( Finding::WARN, AS_::pastDue( $warnAge )->status );
		$this->assertSame( Finding::OK, AS_::pastDue( $this->with( array( 'past_due' => array( 'count' => 3, 'oldest_seconds' => 3599 ) ) ) )->status );
		$this->assertSame( Finding::WARN, AS_::pastDue( $this->with( array( 'past_due' => array( 'count' => 500, 'oldest_seconds' => 700 ) ) ) )->status );
		$f = AS_::pastDue( $this->with( array( 'past_due' => array( 'count' => 600, 'oldest_seconds' => 86400, 'by_hook' => array( array( 'hook' => 'sync', 'group' => 'g', 'count' => 600, 'oldest_seconds' => 86400 ) ) ) ) ) );
		$this->assertSame( Finding::FAIL, $f->status );
		$this->assertSame( '5h 0m', $f->evidence['drain_estimate'] );
		$this->assertStringContainsString( 'sync [g] (600)', $f->summary );
		$this->assertSame( '1d 0h', $f->evidence['by_hook_and_group'][0]['oldest'] );
		$stalled = AS_::pastDue( $this->with( array( 'past_due' => array( 'count' => 10000, 'oldest_seconds' => 700 ), 'runner' => array( 'completed_1h' => 0 ) ) ) );
		$this->assertSame( Finding::FAIL, $stalled->status );
		$this->assertStringContainsString( 'never at the current rate', (string) $stalled->evidence['drain_estimate'] );
	}

	public function test_stale_claims_block_the_queue_when_they_reach_concurrency(): void {
		$claim = array( 'claim_id' => 7, 'age_seconds' => 7200, 'pending' => 5, 'running' => 3 );
		$f     = AS_::staleClaims( $this->with( array( 'claims_active' => 1, 'stale' => array( 'claims' => array( $claim ), 'running_past_failure' => 3, 'running_by_hook' => array( array( 'hook' => 'import', 'count' => 3, 'oldest_seconds' => 7200 ) ) ) ) ) );
		$this->assertSame( Finding::FAIL, $f->status );
		$this->assertStringContainsString( 'every new queue run exits without processing anything', $f->summary );
		$this->assertStringContainsString( 'mostly import', $f->summary );
		$two = $this->with( array( 'settings' => array( 'concurrent_batches' => 2 ), 'stale' => array( 'claims' => array( $claim ) ) ) );
		$this->assertSame( Finding::WARN, AS_::staleClaims( $two )->status );
		$this->assertSame( Finding::WARN, AS_::staleClaims( $this->with( array( 'stale' => array( 'running_past_failure' => 1 ) ) ) )->status );
	}

	/** @param array<string,mixed> $over */
	private function hook( array $over ): array {
		return $over + array( 'hook' => 'h', 'failed' => 0, 'completed' => 0, 'missing_callback' => 0, 'timeout' => 0, 'fatal' => 0, 'exception' => 0, 'other' => 0, 'pending' => 1, 'recurring' => false, 'consecutive_failed' => 0 );
	}

	public function test_failures_by_count_ratio_class_and_stopped_recurring(): void {
		$at = function ( array $row ) {
			$as                        = $this->healthy();
			$as['failures']['by_hook'] = array( $this->hook( $row ) );
			return AS_::failures( $as );
		};
		$this->assertSame( Finding::OK, $at( array( 'failed' => 4, 'completed' => 1000, 'exception' => 4 ) )->status );
		$this->assertSame( Finding::WARN, $at( array( 'failed' => 5, 'completed' => 1000, 'exception' => 5 ) )->status );
		$this->assertSame( Finding::FAIL, $at( array( 'failed' => 100, 'completed' => 100000 ) )->status );
		$this->assertSame( Finding::FAIL, $at( array( 'failed' => 10, 'completed' => 10 ) )->status, '50% of 20 attempts' );
		$this->assertSame( Finding::WARN, $at( array( 'failed' => 9, 'completed' => 10 ) )->status, 'below 50%' );
		$f = $at( array( 'hook' => 'gone', 'failed' => 12, 'missing_callback' => 12 ) );
		$this->assertStringContainsString( 'mostly no callback registered', $f->summary );
		$stopped = $at( array( 'hook' => 'report', 'failed' => 5, 'recurring' => true, 'pending' => 0, 'consecutive_failed' => 5, 'exception' => 5 ) );
		$this->assertSame( Finding::FAIL, $stopped->status );
		$this->assertTrue( $stopped->evidence['by_hook'][0]['recurring_stopped'] );
		$this->assertStringContainsString( 'stopped scheduling them', $stopped->summary );
		$this->assertSame( Finding::WARN, $at( array( 'failed' => 5, 'recurring' => true, 'pending' => 1, 'consecutive_failed' => 5, 'completed' => 1000 ) )->status, 'still scheduled' );
	}

	public function test_storm_thresholds(): void {
		$dup = function ( int $n ) {
			return AS_::storms( $this->with( array( 'storms' => array( 'duplicates' => array( array( 'hook' => 'cart', 'copies' => $n ) ) ) ) ) )->status;
		};
		$this->assertSame( array( Finding::OK, Finding::WARN, Finding::WARN, Finding::FAIL ), array( $dup( 9 ), $dup( 10 ), $dup( 999 ), $dup( 1000 ) ) );
		$made = function ( int $n ) {
			return AS_::storms( $this->with( array( 'storms' => array( 'created_by_hook' => array( array( 'hook' => 'cart', 'created' => $n ) ) ) ) ) )->status;
		};
		$this->assertSame( array( Finding::OK, Finding::WARN, Finding::FAIL ), array( $made( 999 ), $made( 1000 ), $made( 10000 ) ) );
	}

	public function test_retention_counts_size_and_late_cleanup(): void {
		$this->assertSame( Finding::WARN, AS_::retention( $this->with( array( 'retention' => array( 'past_retention' => 10000 ) ) ) )->status );
		$this->assertSame( Finding::FAIL, AS_::retention( $this->with( array( 'retention' => array( 'past_retention' => 250000 ) ) ) )->status );
		$big = $this->with( array() );
		$big['retention']['tables'] = array( array( 'table' => 'a', 'rows' => 1, 'bytes' => 1500000000 ), array( 'table' => 'l', 'rows' => 1, 'bytes' => 700000000 ) );
		$this->assertSame( Finding::FAIL, AS_::retention( $big )->status );
		$late = AS_::retention( $this->with( array( 'retention' => array( 'cleanup_action' => array( 'late_seconds' => 90000 ) ) ) ) );
		$this->assertSame( Finding::WARN, $late->status );
		$this->assertSame( 3.0, AS_::retention( $this->healthy() )->evidence['logs_per_action'] );
		$v3 = $this->with( array( 'version' => '3.9.3', 'retention' => array( 'past_retention' => 20000 ) ) );
		$v3['retention']['cleanup_action'] = null;
		$this->assertStringContainsString( 'at most 20 actions per status per queue run', AS_::retention( $v3 )->summary );
	}

	public function test_runner_modes_and_stalls(): void {
		$this->assertStringContainsString( 'WP-Cron on page visits', AS_::runner( $this->healthy() )->evidence['mode'] );
		$cli = AS_::runner( $this->with( array( 'runner' => array( 'by_context_24h' => array( 'WP CLI' => 3000 ) ) ) ) );
		$this->assertStringContainsString( 'WP-CLI', $cli->evidence['mode'] );
		$entry = $this->with( array() );
		$entry['runner']['system_cron'] = array( array( 'source' => 'crontab -l', 'kind' => 'wp action-scheduler run' ) );
		$this->assertStringContainsString( 'scheduler entry found', AS_::runner( $entry )->evidence['mode'] );

		$this->assertSame( Finding::WARN, AS_::runner( $this->with( array( 'runner' => array( 'run_queue_next' => self::NOW - 600 ) ) ) )->status );
		$stalled = AS_::runner( $this->with( array( 'past_due' => array( 'count' => 50 ), 'runner' => array( 'completed_1h' => 0 ) ) ) );
		$this->assertSame( Finding::FAIL, $stalled->status );
		$this->assertStringContainsString( 'queue is stalled', $stalled->summary );
		$noEvent = $this->with( array() );
		$noEvent['runner']['run_queue_next'] = null;
		$this->assertSame( Finding::WARN, AS_::runner( $noEvent )->status );
		$orphan = $this->with( array( 'runner' => array( 'DISABLE_WP_CRON' => true, 'by_context_24h' => array() ) ) );
		$this->assertSame( Finding::WARN, AS_::runner( $orphan )->status );
	}

	public function test_like_pattern_from_message_format(): void {
		$esc = static function ( string $s ): string {
			return addcslashes( $s, '_%\\' );
		};
		$this->assertSame( 'action failed via %: %', AS_::likeFromFormat( 'action failed via %1$s: %2$s', $esc ) );
		$this->assertSame( 'Scheduled action for % will not be executed as no callbacks are registered.', AS_::likeFromFormat( 'Scheduled action for %1$s will not be executed as no callbacks are registered.', $esc ) );
		$this->assertSame( '100\\% done\\_now %', AS_::likeFromFormat( '100% done_now %s', $esc ), 'literal % and _ are escaped' );
	}
}
