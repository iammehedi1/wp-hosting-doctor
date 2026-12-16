<?php
namespace HostingDoctor\Probe;

use HostingDoctor\Checks\ActionSchedulerChecks;

/**
 * Collects Action Scheduler evidence through its public store API (action_counts, query_actions,
 * get_claim_count, get_date, fetch_action) wherever that API can answer. Aggregations it cannot
 * express (GROUP BY hook/group, claims by age, log classification) are single read-only SELECTs
 * on its custom tables. Arguments and log messages are never selected.
 */
final class ActionSchedulerProbe {
	public const FAILURE_WINDOW = 604800; // 7 days

	/** @var array<string,mixed>|null */
	private static $cache;

	/** @return array<string,mixed> */
	public static function collect( int $now ): array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		if ( ! class_exists( 'ActionScheduler' ) || ! class_exists( 'ActionScheduler_Store' ) || ! \ActionScheduler::is_initialized() ) {
			return self::$cache = array( 'loaded' => false );
		}
		global $wpdb;
		$store   = \ActionScheduler::store();
		$version = class_exists( 'ActionScheduler_Versions' ) ? (string) \ActionScheduler_Versions::instance()->latest_version() : null;
		$sql     = $store instanceof \ActionScheduler_DBStore || $store instanceof \ActionScheduler_HybridStore;
		$t       = array(
			'actions' => $wpdb->actionscheduler_actions ?? $wpdb->prefix . 'actionscheduler_actions',
			'claims'  => $wpdb->actionscheduler_claims ?? $wpdb->prefix . 'actionscheduler_claims',
			'groups'  => $wpdb->actionscheduler_groups ?? $wpdb->prefix . 'actionscheduler_groups',
			'logs'    => $wpdb->actionscheduler_logs ?? $wpdb->prefix . 'actionscheduler_logs',
		);

		$timeLimit = (int) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 );
		$settings  = array(
			'batch_size'                  => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ),
			'concurrent_batches'          => (int) apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 1 ),
			'time_limit'                  => $timeLimit,
			'timeout_period'              => (int) apply_filters( 'action_scheduler_timeout_period', 10 * $timeLimit ),
			'failure_period'              => (int) apply_filters( 'action_scheduler_failure_period', 10 * $timeLimit ),
			'retention_seconds'           => (int) apply_filters( 'action_scheduler_retention_period', 2678400 ),
			'retention_failed_seconds'    => (int) apply_filters( 'action_scheduler_retention_period_for_failed', 3 * 2678400 ),
			'purge_statuses'              => array_values( (array) apply_filters( 'action_scheduler_default_cleaner_statuses', array( 'complete', 'canceled' ) ) ),
			'clean_failed'                => (bool) apply_filters( 'action_scheduler_enable_failed_action_cleanup', true ),
			'cleanup_batch_size'          => (int) apply_filters( 'action_scheduler_cleanup_batch_size', 20 ),
			'async_allowed'               => (bool) apply_filters( 'action_scheduler_allow_async_request_runner', true ),
			'recurring_failure_threshold' => (int) apply_filters( 'action_scheduler_recurring_action_failure_threshold', 5 ),
		);
		$is4 = null !== $version && version_compare( $version, '4.0.0', '>=' );

		$as = array(
			'loaded'        => true,
			'version'       => $version,
			'store'         => get_class( $store ),
			'sql'           => $sql,
			'now'           => $now,
			'settings'      => $settings,
			'counts'        => array_map( 'intval', (array) $store->action_counts() ),
			'claims_active' => (int) $store->get_claim_count(),
		);
		if ( ! $sql ) {
			return self::$cache = $as;
		}

		$count = static function ( array $q ) use ( $store ): ?int {
			try {
				$n = $store->query_actions( $q, 'count' );
				return null === $n ? null : (int) $n;
			} catch ( \Throwable $e ) {
				return null;
			}
		};
		$first = static function ( array $q ) use ( $store ): ?int {
			try {
				$ids = $store->query_actions( $q + array( 'per_page' => 1 ) );
				return is_array( $ids ) && $ids ? (int) $ids[0] : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		};
		$dateOf = static function ( ?int $id ) use ( $store ): ?int {
			if ( null === $id ) {
				return null;
			}
			try {
				return $store->get_date( (string) $id )->getTimestamp();
			} catch ( \Throwable $e ) {
				return null;
			}
		};
		$dt = static function ( int $ts ): \DateTime {
			return new \DateTime( '@' . $ts );
		};

		// Past-due backlog.
		$cutoff         = $now - ActionSchedulerChecks::PAST_DUE_GRACE;
		$pastDueQ       = array( 'status' => 'pending', 'date' => $dt( $cutoff ), 'date_compare' => '<=' );
		$oldestTs       = $dateOf( $first( $pastDueQ + array( 'orderby' => 'date', 'order' => 'ASC' ) ) );
		$byHook         = Db::rows(
			"SELECT a.hook, COALESCE(g.slug, '') AS grp, COUNT(*) AS n, MIN(a.scheduled_date_gmt) AS oldest FROM {$t['actions']} a LEFT JOIN {$t['groups']} g ON g.group_id = a.group_id WHERE a.status = 'pending' AND a.scheduled_date_gmt <= %s GROUP BY a.hook, g.slug ORDER BY n DESC LIMIT 10",
			array( Db::gmt( $cutoff ) )
		);
		$as['past_due'] = array(
			'grace'          => ActionSchedulerChecks::PAST_DUE_GRACE,
			'count'          => $count( $pastDueQ ),
			'oldest_seconds' => null === $oldestTs ? null : max( 0, $now - $oldestTs ),
			'by_hook'        => null === $byHook ? null : array_map( static function ( $r ) use ( $now ) {
				return array( 'hook' => (string) $r['hook'], 'group' => (string) $r['grp'], 'count' => (int) $r['n'], 'oldest_seconds' => Db::ageOf( $r['oldest'], $now ) );
			}, $byHook ),
		);

		// Claims held past the timeout, and actions in progress past the failure period.
		$claims      = Db::rows(
			"SELECT c.claim_id, c.date_created_gmt AS created, SUM(a.status = 'pending') AS p, SUM(a.status = 'in-progress') AS r FROM {$t['claims']} c JOIN {$t['actions']} a ON a.claim_id = c.claim_id WHERE a.status IN ('pending', 'in-progress') AND c.date_created_gmt <= %s GROUP BY c.claim_id, c.date_created_gmt ORDER BY c.date_created_gmt ASC LIMIT 50",
			array( Db::gmt( $now - $settings['timeout_period'] ) )
		);
		$runningHook = Db::rows(
			"SELECT hook, COUNT(*) AS n, MIN(last_attempt_gmt) AS oldest FROM {$t['actions']} WHERE status = 'in-progress' AND last_attempt_gmt <= %s GROUP BY hook ORDER BY n DESC LIMIT 10",
			array( Db::gmt( $now - $settings['failure_period'] ) )
		);
		$as['stale'] = array(
			'claims'               => null === $claims ? null : array_map( static function ( $r ) use ( $now ) {
				return array( 'claim_id' => (int) $r['claim_id'], 'age_seconds' => (int) Db::ageOf( $r['created'], $now ), 'pending' => (int) $r['p'], 'running' => (int) $r['r'] );
			}, $claims ),
			'running_past_failure' => $count( array( 'status' => 'in-progress', 'modified' => $dt( $now - $settings['failure_period'] ), 'modified_compare' => '<=' ) ),
			'running_by_hook'      => null === $runningHook ? null : array_map( static function ( $r ) use ( $now ) {
				return array( 'hook' => (string) $r['hook'], 'count' => (int) $r['n'], 'oldest_seconds' => Db::ageOf( $r['oldest'], $now ) );
			}, $runningHook ),
		);

		$as['failures'] = array(
			'window_seconds' => self::FAILURE_WINDOW,
			'by_hook'        => self::failures( $t, $now, $store, $settings['recurring_failure_threshold'] ),
		);
		$as['storms']   = self::storms( $t, $now );

		// Retention and table growth.
		$retainCut = $now - $settings['retention_seconds'] - 86400;
		$failedCut = $now - $settings['retention_failed_seconds'] - 86400;
		$oldestCom = $dateOf( $first( array( 'status' => 'complete', 'orderby' => 'modified', 'order' => 'ASC' ) ) );
		$sizes     = Db::tableSizes( array_values( $t ) );
		$cleanup   = null;
		if ( $is4 ) {
			$cid     = $first( array( 'hook' => 'action_scheduler_run_actions_cleanup_hook', 'status' => 'pending', 'orderby' => 'date', 'order' => 'ASC' ) );
			$cts     = $dateOf( $cid );
			$cleanup = array( 'pending' => null !== $cid, 'late_seconds' => null === $cts ? null : $now - $cts );
		}
		$logsRows          = null;
		foreach ( (array) $sizes as $s ) {
			if ( $s['table'] === $t['logs'] ) {
				$logsRows = $s['rows'];
			}
		}
		$as['retention'] = array(
			'past_retention'          => $settings['purge_statuses'] ? $count( array( 'status' => $settings['purge_statuses'], 'modified' => $dt( $retainCut ), 'modified_compare' => '<=' ) ) : 0,
			'failed_past_retention'   => ( $is4 && $settings['clean_failed'] && ! in_array( 'failed', $settings['purge_statuses'], true ) )
				? $count( array( 'status' => 'failed', 'modified' => $dt( $failedCut ), 'modified_compare' => '<=' ) ) : null,
			'oldest_complete_seconds' => null === $oldestCom ? null : max( 0, $now - $oldestCom ),
			'tables'                  => $sizes,
			'logs_rows'               => $logsRows,
			'cleanup_action'          => $cleanup,
		);

		// Runner liveness.
		$lastCom = $dateOf( $first( array( 'status' => 'complete', 'orderby' => 'modified', 'order' => 'DESC' ) ) );
		$next    = wp_next_scheduled( 'action_scheduler_run_queue', array( 'WP Cron' ) );
		$as['runner'] = array(
			'run_queue_next'        => false === $next ? null : (int) $next,
			'completed_1h'          => $count( array( 'status' => 'complete', 'modified' => $dt( $now - 3600 ), 'modified_compare' => '>=' ) ),
			'completed_24h'         => $count( array( 'status' => 'complete', 'modified' => $dt( $now - 86400 ), 'modified_compare' => '>=' ) ),
			'by_context_24h'        => self::contexts( $t, $now ),
			'last_complete_seconds' => null === $lastCom ? null : max( 0, $now - $lastCom ),
			'system_cron'           => null === ( $sc = SystemCron::scan() ) ? null : $sc['refs'],
			'DISABLE_WP_CRON'       => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
		);

		return self::$cache = $as;
	}

	/**
	 * The message formats Action Scheduler logs, in English and in the site's translation.
	 *
	 * @return list<string>
	 */
	private static function formats( string $english ): array {
		// translate() rather than __(): the point is to look up Action Scheduler's own msgids at runtime.
		return array_values( array_unique( array( $english, translate( $english, 'action-scheduler' ) ) ) );
	}

	/**
	 * @param array<string,string> $t
	 * @return list<array<string,mixed>>|null
	 */
	private static function failures( array $t, int $now, \ActionScheduler_Store $store, int $threshold ): ?array {
		global $wpdb;
		$esc  = static function ( string $s ) use ( $wpdb ): string {
			return $wpdb->esc_like( $s );
		};
		$like = static function ( array $formats, bool $embedded ) use ( $esc ): array {
			return array_map( static function ( $f ) use ( $esc, $embedded ) {
				$p = ActionSchedulerChecks::likeFromFormat( $f, $esc );
				return $embedded ? '%' . $p . '%' : $p;
			}, $formats );
		};
		$classes = array(
			1 => $like( self::formats( 'Scheduled action for %1$s will not be executed as no callbacks are registered.' ), true ),
			2 => array_merge(
				$like( self::formats( 'action was in-progress for at least %s seconds without completing and has been marked as failed. Check server, PHP and database error logs to diagnose cause.' ), false ),
				$like( self::formats( 'action marked as failed after %s seconds. Unknown error occurred. Check server, PHP and database error logs to diagnose cause.' ), false )
			),
			3 => $like( self::formats( 'unexpected shutdown: PHP Fatal error %1$s in %2$s on line %3$s' ), false ),
			4 => array_merge( $like( self::formats( 'action failed via %1$s: %2$s' ), false ), $like( self::formats( 'action failed: %s' ), false ) ),
		);
		$case = 'CASE';
		$args = array();
		foreach ( $classes as $cls => $patterns ) {
			$case .= ' WHEN ' . implode( ' OR ', array_fill( 0, count( $patterns ), 'l.message LIKE %s' ) ) . " THEN $cls";
			$args  = array_merge( $args, $patterns );
		}
		$case  .= ' ELSE 9 END';
		$args[] = Db::gmt( $now - self::FAILURE_WINDOW );
		$rows   = Db::rows(
			"SELECT x.hook, COUNT(*) AS failed, SUM(x.cls = 1) AS c1, SUM(x.cls = 2) AS c2, SUM(x.cls = 3) AS c3, SUM(x.cls = 4) AS c4
			 FROM (SELECT a.action_id, a.hook, MIN($case) AS cls FROM {$t['actions']} a LEFT JOIN {$t['logs']} l ON l.action_id = a.action_id
			       WHERE a.status = 'failed' AND a.last_attempt_gmt >= %s GROUP BY a.action_id, a.hook) x
			 GROUP BY x.hook ORDER BY failed DESC LIMIT 10",
			$args
		);
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$hook   = (string) $r['hook'];
			$failed = (int) $r['failed'];
			$c      = array( (int) $r['c1'], (int) $r['c2'], (int) $r['c3'], (int) $r['c4'] );
			$out[]  = array(
				'hook'               => $hook,
				'failed'             => $failed,
				'completed'          => (int) $store->query_actions( array( 'hook' => $hook, 'status' => 'complete', 'modified' => new \DateTime( '@' . ( $now - self::FAILURE_WINDOW ) ), 'modified_compare' => '>=' ), 'count' ),
				'missing_callback'   => $c[0],
				'timeout'            => $c[1],
				'fatal'              => $c[2],
				'exception'          => $c[3],
				'other'              => max( 0, $failed - array_sum( $c ) ),
				'pending'            => (int) $store->query_actions( array( 'hook' => $hook, 'status' => 'pending' ), 'count' ),
				'recurring'          => self::isRecurring( $store, $hook ),
				'consecutive_failed' => self::consecutiveFailures( $store, $hook, $threshold ),
			);
		}
		return $out;
	}

	private static function isRecurring( \ActionScheduler_Store $store, string $hook ): bool {
		try {
			$ids = $store->query_actions( array( 'hook' => $hook, 'orderby' => 'date', 'order' => 'DESC', 'per_page' => 1 ) );
			if ( ! $ids ) {
				return false;
			}
			return $store->fetch_action( (string) $ids[0] )->get_schedule()->is_recurring();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** How many of the hook's most recent finished actions failed in a row (capped at $threshold). */
	private static function consecutiveFailures( \ActionScheduler_Store $store, string $hook, int $threshold ): int {
		try {
			$ids = $store->query_actions( array( 'hook' => $hook, 'status' => array( 'complete', 'failed' ), 'orderby' => 'date', 'order' => 'DESC', 'per_page' => max( 1, $threshold ) ) );
		} catch ( \Throwable $e ) {
			return 0;
		}
		$n = 0;
		foreach ( (array) $ids as $id ) {
			if ( 'failed' !== $store->get_status( (string) $id ) ) {
				break;
			}
			++$n;
		}
		return $n;
	}

	/**
	 * @param array<string,string> $t
	 * @return array<string,mixed>
	 */
	private static function storms( array $t, int $now ): array {
		$dups    = Db::rows( "SELECT hook, COUNT(*) AS n FROM {$t['actions']} WHERE status = 'pending' GROUP BY hook, args, extended_args HAVING COUNT(*) >= 2 ORDER BY n DESC LIMIT 10" );
		$pending = Db::rows( "SELECT hook, COUNT(*) AS n FROM {$t['actions']} WHERE status = 'pending' GROUP BY hook ORDER BY n DESC LIMIT 10" );
		$created = self::formats( 'action created' );
		$in      = implode( ',', array_fill( 0, count( $created ), '%s' ) );
		$burst   = Db::rows(
			"SELECT a.hook, COUNT(*) AS n FROM {$t['logs']} l JOIN {$t['actions']} a ON a.action_id = l.action_id WHERE l.log_date_gmt >= %s AND l.message IN ($in) GROUP BY a.hook ORDER BY n DESC LIMIT 10",
			array_merge( array( Db::gmt( $now - 3600 ) ), $created )
		);
		$map = static function ( $key ) {
			return static function ( $r ) use ( $key ) {
				return array( 'hook' => (string) $r['hook'], $key => (int) $r['n'] );
			};
		};
		return array(
			'duplicates'      => null === $dups ? null : array_map( $map( 'copies' ), $dups ),
			'pending_by_hook' => null === $pending ? null : array_map( $map( 'pending' ), $pending ),
			'created_by_hook' => null === $burst ? null : array_map( $map( 'created' ), $burst ),
		);
	}

	/**
	 * Completions in the last 24 h by runner context. Only messages equal to Action Scheduler's own
	 * "action complete via <context>" strings are counted, so no free text is selected.
	 *
	 * @param array<string,string> $t
	 * @return array<string,int>|null
	 */
	private static function contexts( array $t, int $now ): ?array {
		$map = array();
		foreach ( array( 'WP Cron', 'WP CLI', 'Async Request', 'Admin List Table' ) as $ctx ) {
			foreach ( self::formats( 'action complete via %s' ) as $f ) {
				$map[ sprintf( $f, $ctx ) ] = $ctx;
			}
		}
		$in   = implode( ',', array_fill( 0, count( $map ), '%s' ) );
		$rows = Db::rows( "SELECT message AS m, COUNT(*) AS n FROM {$t['logs']} WHERE log_date_gmt >= %s AND message IN ($in) GROUP BY message", array_merge( array( Db::gmt( $now - 86400 ) ), array_keys( $map ) ) );
		if ( null === $rows ) {
			return null;
		}
		$out = array();
		foreach ( $rows as $r ) {
			$ctx         = $map[ $r['m'] ] ?? 'other';
			$out[ $ctx ] = ( $out[ $ctx ] ?? 0 ) + (int) $r['n'];
		}
		return $out;
	}
}
