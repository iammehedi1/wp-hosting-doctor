<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Action Scheduler diagnosis: six findings from one evidence snapshot (see Probe\ActionSchedulerProbe).
 *
 * Defaults mirror Action Scheduler 3.x/4.x: the WP-Cron runner fires every minute, takes batches
 * of 25 for up to 30 s, allows 1 concurrent batch; claims and in-progress actions older than
 * 10 x time limit (300 s) are reset or failed by the cleaner at the start of each run; complete
 * and canceled actions are deleted 31 days after their last attempt (failed: 93 days in 4.x).
 */
final class ActionSchedulerChecks {
	public const PAST_DUE_GRACE    = 600;     // runner fires every 60 s; 10 min of lag is not a problem
	public const PAST_DUE_WARN_AGE = 3600;
	public const PAST_DUE_FAIL_AGE = 86400;   // Action Scheduler's own admin notice threshold
	public const PAST_DUE_WARN_N   = 500;
	public const PAST_DUE_FAIL_N   = 10000;

	public const FAIL_HOOK_WARN  = 5;
	public const FAIL_HOOK_FAIL  = 100;
	public const FAIL_RATIO_FAIL = 0.5;
	public const FAIL_RATIO_MIN  = 20;

	public const DUP_WARN     = 10;
	public const DUP_FAIL     = 1000;
	public const CREATED_WARN = 1000;   // per hook per hour
	public const CREATED_FAIL = 10000;

	public const RETAIN_WARN_N     = 10000;
	public const RETAIN_FAIL_N     = 250000;
	public const TABLE_WARN_BYTES  = 536870912;   // 512 MiB
	public const TABLE_FAIL_BYTES  = 2147483648;  // 2 GiB

	public const RUNNER_WARN_LAG = 600;
	public const RUNNER_FAIL_LAG = 3600;

	/** @return list<string> */
	public static function ids(): array {
		return array( 'as_past_due', 'as_stale_claims', 'as_failures', 'as_storms', 'as_retention', 'as_runner' );
	}

	/**
	 * @param array<string,mixed> $as
	 * @return list<Finding>
	 */
	public static function evaluate( array $as ): array {
		return array( self::pastDue( $as ), self::staleClaims( $as ), self::failures( $as ), self::storms( $as ), self::retention( $as ), self::runner( $as ) );
	}

	/** @param array<string,mixed> $as */
	private static function gate( array $as, string $id, string $title ): ?Finding {
		if ( empty( $as['loaded'] ) ) {
			return new Finding( $id, $title, Finding::SKIP, 'Action Scheduler is not loaded on this site.', array(), array(), 'Nothing to check.' );
		}
		if ( empty( $as['sql'] ) ) {
			return new Finding( $id, $title, Finding::UNAVAILABLE,
				sprintf( 'Action Scheduler %s uses %s; this check needs the custom tables (DBStore or HybridStore).', $as['version'] ?? '?', $as['store'] ?? 'an unknown store' ),
				array( 'store' => $as['store'] ?? null ), array(),
				'Run `wp action-scheduler migrate` on a staging copy first if the site is still on the post store.' );
		}
		return null;
	}

	/** @param array<string,mixed> $as */
	public static function pastDue( array $as ): Finding {
		$title = 'Action Scheduler past-due backlog';
		if ( $g = self::gate( $as, 'as_past_due', $title ) ) {
			return $g;
		}
		$p          = $as['past_due'];
		$thresholds = array(
			'past_due' => 'pending and scheduled >= 10 min ago',
			'warn'     => sprintf( 'oldest >= 1 h or >= %s past-due actions', number_format( self::PAST_DUE_WARN_N ) ),
			'fail'     => sprintf( 'oldest >= 1 day (Action Scheduler\'s own admin notice) or >= %s', number_format( self::PAST_DUE_FAIL_N ) ),
		);
		if ( null === $p['count'] ) {
			return new Finding( 'as_past_due', $title, Finding::UNAVAILABLE, 'Could not count past-due actions.', array(), $thresholds, 'Run `wp action-scheduler status`.', Finding::IMPACT_HIGH );
		}
		$n      = (int) $p['count'];
		$oldest = (int) ( $p['oldest_seconds'] ?? 0 );
		$status = ( $oldest >= self::PAST_DUE_FAIL_AGE || $n >= self::PAST_DUE_FAIL_N ) ? Finding::FAIL
			: ( ( $oldest >= self::PAST_DUE_WARN_AGE || $n >= self::PAST_DUE_WARN_N ) ? Finding::WARN : Finding::OK );
		$done1h = $as['runner']['completed_1h'] ?? null;
		$eta    = null;
		if ( $n > 0 && null !== $done1h ) {
			$eta = $done1h > 0 ? Bytes::duration( (int) ceil( 3600 * $n / $done1h ) ) : 'never at the current rate (0 completed in the last hour)';
		}
		$evidence = array(
			'pending_total'        => $as['counts']['pending'] ?? null,
			'past_due'             => $n,
			'oldest_past_due'      => $n > 0 ? Bytes::duration( $oldest ) : null,
			'completed_last_hour'  => $done1h,
			'drain_estimate'       => $eta,
			'by_hook_and_group'    => self::ages( $p['by_hook'] ?? array() ),
		);
		if ( 0 === $n ) {
			return new Finding( 'as_past_due', $title, Finding::OK, sprintf( 'No pending action is more than 10 minutes past due (%s pending in total).', number_format( (int) ( $as['counts']['pending'] ?? 0 ) ) ), $evidence, $thresholds, 'No action needed.', Finding::IMPACT_HIGH );
		}
		$top     = $p['by_hook'][0] ?? null;
		$summary = sprintf( '%s actions past due, oldest %s late.', number_format( $n ), Bytes::duration( $oldest ) );
		if ( $top ) {
			$summary .= sprintf( ' Largest share: %s%s (%s).', $top['hook'], '' !== (string) $top['group'] ? ' [' . $top['group'] . ']' : '', number_format( (int) $top['count'] ) );
		}
		if ( null !== $eta ) {
			$summary .= ' Drain estimate at the last hour\'s throughput: ' . $eta . '.';
		}
		$next = Finding::OK === $status
			? 'Small lag only. Watch it with `wp action-scheduler status`.'
			: 'Read as_runner first: a backlog with zero completions means the runner is not running. If it runs but cannot keep up, process the backlog with a system cron (`* * * * * wp action-scheduler run --batches=10 --batch-size=100 --quiet`) and fix the hook that floods the queue. Inspect without changing anything: `wp action-scheduler action list --status=pending --hook=<hook> --per_page=5`.';
		return new Finding( 'as_past_due', $title, $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}

	/** @param array<string,mixed> $as */
	public static function staleClaims( array $as ): Finding {
		$title = 'Action Scheduler stale claims';
		if ( $g = self::gate( $as, 'as_stale_claims', $title ) ) {
			return $g;
		}
		$s          = $as['stale'];
		$timeout    = (int) $as['settings']['timeout_period'];
		$failure    = (int) $as['settings']['failure_period'];
		$allowed    = max( 1, (int) $as['settings']['concurrent_batches'] );
		$thresholds = array(
			'stale' => sprintf( 'claim older than the timeout period (%s) still holding pending or in-progress actions', Bytes::duration( $timeout ) ),
			'warn'  => sprintf( 'any stale claim, or an in-progress action older than the failure period (%s)', Bytes::duration( $failure ) ),
			'fail'  => sprintf( 'stale claims >= allowed concurrent batches (%d): the runner refuses to start a new batch', $allowed ),
		);
		if ( null === $s['claims'] || null === $s['running_past_failure'] ) {
			return new Finding( 'as_stale_claims', $title, Finding::UNAVAILABLE, 'Could not read claims.', array(), $thresholds, 'Run `wp action-scheduler status`.', Finding::IMPACT_HIGH );
		}
		$stale   = count( $s['claims'] );
		$running = (int) $s['running_past_failure'];
		$active  = $as['claims_active'];
		$status  = $stale >= $allowed ? Finding::FAIL : ( ( $stale > 0 || $running > 0 ) ? Finding::WARN : Finding::OK );
		$claims  = array();
		foreach ( array_slice( $s['claims'], 0, 5 ) as $c ) {
			$claims[] = array( 'claim_id' => $c['claim_id'], 'age' => Bytes::duration( (int) $c['age_seconds'] ), 'pending' => $c['pending'], 'in_progress' => $c['running'] );
		}
		$evidence = array(
			'active_claims'              => $active,
			'allowed_concurrent_batches' => $allowed,
			'stale_claims'               => $stale,
			'oldest_stale_claims'        => $claims,
			'in_progress_past_failure_period' => $running,
			'in_progress_by_hook'        => self::ages( $s['running_by_hook'] ?? array() ),
		);
		if ( Finding::OK === $status ) {
			return new Finding( 'as_stale_claims', $title, Finding::OK, sprintf( 'No stale claims (%s active).', null === $active ? '?' : number_format( (int) $active ) ), $evidence, $thresholds, 'No action needed.', Finding::IMPACT_HIGH );
		}
		$parts = array();
		if ( $stale > 0 ) {
			$parts[] = sprintf( '%d claim(s) older than %s still hold actions; the oldest is %s old', $stale, Bytes::duration( $timeout ), $claims[0]['age'] );
		}
		if ( $running > 0 ) {
			$hook    = $s['running_by_hook'][0]['hook'] ?? null;
			$parts[] = sprintf( '%d action(s) have been in-progress longer than %s%s: the PHP process that ran them died (fatal error, timeout, OOM kill or FPM restart) before it could record a result', $running, Bytes::duration( $failure ), $hook ? ' (mostly ' . $hook . ')' : '' );
		}
		$summary = implode( '. ', $parts ) . '.';
		if ( Finding::FAIL === $status ) {
			$summary .= sprintf( ' With %d stale claim(s) and %d allowed concurrent batch(es), every new queue run exits without processing anything.', $stale, $allowed );
		}
		$summary .= ' The cleaner that resets these runs at the start of every queue run, so stale claims also mean no queue run has started recently.';
		$next = 'Find why the worker died: PHP error log and PHP-FPM log around the claim age (fatal errors, "max_execution_time", "SIGKILL"), and the in-progress hooks above. A queue run releases stale claims; run one deliberately with `wp action-scheduler run --batch-size=25 --batches=1` and watch the output.';
		return new Finding( 'as_stale_claims', $title, $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}

	/** @param array<string,mixed> $as */
	public static function failures( array $as ): Finding {
		$title = 'Action Scheduler repeated failures';
		if ( $g = self::gate( $as, 'as_failures', $title ) ) {
			return $g;
		}
		$f          = $as['failures'];
		$days       = (int) round( $f['window_seconds'] / 86400 );
		$threshold  = (int) $as['settings']['recurring_failure_threshold'];
		$thresholds = array(
			'window' => sprintf( 'actions last attempted in the past %d days', $days ),
			'warn'   => sprintf( 'a hook with >= %d failures', self::FAIL_HOOK_WARN ),
			'fail'   => sprintf( 'a hook with >= %d failures, >= %d%% failed of >= %d attempts, or a recurring hook that stopped rescheduling', self::FAIL_HOOK_FAIL, (int) ( 100 * self::FAIL_RATIO_FAIL ), self::FAIL_RATIO_MIN ),
		);
		if ( null === $f['by_hook'] ) {
			return new Finding( 'as_failures', $title, Finding::UNAVAILABLE, 'Could not read failed actions.', array(), $thresholds, 'Run `wp action-scheduler action list --status=failed --per_page=10`.' );
		}
		$status  = Finding::OK;
		$rows    = array();
		$stopped = array();
		$total   = 0;
		foreach ( $f['by_hook'] as $h ) {
			$failed   = (int) $h['failed'];
			$attempts = $failed + (int) $h['completed'];
			$total   += $failed;
			$ratio    = $attempts > 0 ? $failed / $attempts : 0;
			if ( $failed >= self::FAIL_HOOK_FAIL || ( $attempts >= self::FAIL_RATIO_MIN && $ratio >= self::FAIL_RATIO_FAIL ) ) {
				$status = Finding::FAIL;
			} elseif ( $failed >= self::FAIL_HOOK_WARN ) {
				$status = Finding::worse( $status, Finding::WARN );
			}
			$isStopped = ! empty( $h['recurring'] ) && 0 === (int) $h['pending'] && (int) $h['consecutive_failed'] >= $threshold;
			if ( $isStopped ) {
				$status    = Finding::FAIL;
				$stopped[] = $h['hook'];
			}
			$rows[] = array(
				'hook'             => $h['hook'],
				'failed'           => $failed,
				'completed'        => (int) $h['completed'],
				'failure_rate'     => $attempts > 0 ? round( 100 * $ratio, 1 ) . '%' : 'n/a',
				'no_callback'      => (int) $h['missing_callback'],
				'timeout'          => (int) $h['timeout'],
				'php_fatal'        => (int) $h['fatal'],
				'exception'        => (int) $h['exception'],
				'unclassified'     => (int) $h['other'],
				'recurring_stopped' => $isStopped,
			);
		}
		$evidence = array(
			'window_days'      => $days,
			'failed_in_window' => $total,
			'failed_all_time'  => $as['counts']['failed'] ?? null,
			'by_hook'          => array_slice( $rows, 0, 10 ),
			'recurring_failure_threshold' => $threshold,
			'classified_from'  => 'log messages matched against Action Scheduler\'s own (translated) message formats; messages are never printed',
		);
		if ( 0 === $total ) {
			return new Finding( 'as_failures', $title, Finding::OK, sprintf( 'No failed actions in the past %d days.', $days ), $evidence, $thresholds, 'No action needed.' );
		}
		$top     = $rows[0];
		$cause   = self::dominantCause( $top );
		$summary = sprintf( '%s failures in %d days across %d hook(s). Top: %s, %s failed (%s), mostly %s.', number_format( $total ), $days, count( $rows ), $top['hook'], number_format( $top['failed'] ), $top['failure_rate'], $cause );
		if ( $stopped ) {
			$summary .= sprintf( ' Recurring hook(s) %s failed %d times in a row and Action Scheduler stopped scheduling them: they will not run again until re-registered.', implode( ', ', $stopped ), $threshold );
		}
		$next = 'By class: "no_callback" means the plugin that scheduled the hook is inactive or removed (cancel with `wp action-scheduler action cancel <hook> --all` after confirming); "timeout" and "php_fatal" mean the worker died, so check the PHP error log; "exception" is the plugin\'s own error, readable with `wp action-scheduler action logs <action-id>`. List examples with `wp action-scheduler action list --status=failed --hook=<hook> --per_page=5`.';
		return new Finding( 'as_failures', $title, $status, $summary, $evidence, $thresholds, $next );
	}

	/** @param array<string,mixed> $row */
	private static function dominantCause( array $row ): string {
		$labels = array( 'no_callback' => 'no callback registered', 'timeout' => 'timeouts (worker died)', 'php_fatal' => 'PHP fatal errors', 'exception' => 'exceptions thrown by the callback', 'unclassified' => 'unclassified' );
		$best   = 'unclassified';
		foreach ( $labels as $k => $unused ) {
			if ( $row[ $k ] > $row[ $best ] ) {
				$best = $k;
			}
		}
		return $labels[ $best ];
	}

	/** @param array<string,mixed> $as */
	public static function storms( array $as ): Finding {
		$title = 'Action Scheduler scheduling storms';
		if ( $g = self::gate( $as, 'as_storms', $title ) ) {
			return $g;
		}
		$s          = $as['storms'];
		$thresholds = array(
			'warn' => sprintf( '>= %d pending copies of one hook with identical args, or >= %s actions of one hook created in the last hour', self::DUP_WARN, number_format( self::CREATED_WARN ) ),
			'fail' => sprintf( '>= %s identical pending copies, or >= %s created in an hour', number_format( self::DUP_FAIL ), number_format( self::CREATED_FAIL ) ),
		);
		if ( null === $s['duplicates'] ) {
			return new Finding( 'as_storms', $title, Finding::UNAVAILABLE, 'Could not group pending actions.', array(), $thresholds, 'Run `wp action-scheduler status`.' );
		}
		$status = Finding::OK;
		$dupTop = $s['duplicates'][0] ?? null;
		$crTop  = $s['created_by_hook'][0] ?? null;
		if ( $dupTop ) {
			$status = $dupTop['copies'] >= self::DUP_FAIL ? Finding::FAIL : ( $dupTop['copies'] >= self::DUP_WARN ? Finding::WARN : Finding::OK );
		}
		if ( $crTop ) {
			$status = Finding::worse( $status, $crTop['created'] >= self::CREATED_FAIL ? Finding::FAIL : ( $crTop['created'] >= self::CREATED_WARN ? Finding::WARN : Finding::OK ) );
		}
		$evidence = array(
			'identical_pending_copies' => array_slice( $s['duplicates'], 0, 5 ),
			'created_last_hour'        => null === $s['created_by_hook'] ? null : array_slice( $s['created_by_hook'], 0, 5 ),
			'pending_by_hook'          => array_slice( $s['pending_by_hook'] ?? array(), 0, 5 ),
		);
		$parts = array();
		if ( $dupTop && $dupTop['copies'] >= self::DUP_WARN ) {
			$parts[] = sprintf( '%s has %s pending copies with identical args', $dupTop['hook'], number_format( $dupTop['copies'] ) );
		}
		if ( $crTop && $crTop['created'] >= self::CREATED_WARN ) {
			$parts[] = sprintf( '%s was scheduled %s times in the last hour', $crTop['hook'], number_format( $crTop['created'] ) );
		}
		if ( ! $parts ) {
			return new Finding( 'as_storms', $title, Finding::OK, 'No hook is being scheduled in bulk.', $evidence, $thresholds, 'No action needed.' );
		}
		$summary = implode( '; ', $parts ) . '. The code scheduling it is not checking for an existing action first, so every request or event adds another.';
		$next    = 'Find the caller (grep the plugin for the hook name). The fix is a guard: `if ( ! as_has_scheduled_action( $hook, $args, $group ) )`, or the $unique flag on as_enqueue_async_action()/as_schedule_single_action() (Action Scheduler 3.5+). Once fixed, cancel the duplicates with `wp action-scheduler action cancel <hook> --all` if they are safe to drop.';
		return new Finding( 'as_storms', $title, $status, $summary, $evidence, $thresholds, $next );
	}

	/** @param array<string,mixed> $as */
	public static function retention( array $as ): Finding {
		$title = 'Action Scheduler table growth';
		if ( $g = self::gate( $as, 'as_retention', $title ) ) {
			return $g;
		}
		$r          = $as['retention'];
		$retain     = (int) $as['settings']['retention_seconds'];
		$thresholds = array(
			'past_retention' => sprintf( '%s actions last attempted more than %s ago (+1 day grace)', implode( '/', (array) $as['settings']['purge_statuses'] ), Bytes::duration( $retain ) ),
			'warn'           => sprintf( '>= %s past retention, actions+logs >= %s, or the 4.x cleanup action >= 1 day late', number_format( self::RETAIN_WARN_N ), Bytes::human( self::TABLE_WARN_BYTES ) ),
			'fail'           => sprintf( '>= %s past retention or actions+logs >= %s', number_format( self::RETAIN_FAIL_N ), Bytes::human( self::TABLE_FAIL_BYTES ) ),
		);
		if ( null === $r['past_retention'] ) {
			return new Finding( 'as_retention', $title, Finding::UNAVAILABLE, 'Could not count actions past retention.', array(), $thresholds, 'Run `wp action-scheduler status`.' );
		}
		$past   = (int) $r['past_retention'];
		$bytes  = null === $r['tables'] ? null : (int) array_sum( array_column( $r['tables'], 'bytes' ) );
		$status = ( $past >= self::RETAIN_FAIL_N || ( null !== $bytes && $bytes >= self::TABLE_FAIL_BYTES ) ) ? Finding::FAIL
			: ( ( $past >= self::RETAIN_WARN_N || ( null !== $bytes && $bytes >= self::TABLE_WARN_BYTES ) ) ? Finding::WARN : Finding::OK );
		$cleanup = $r['cleanup_action'];
		if ( is_array( $cleanup ) && null !== $cleanup['late_seconds'] && $cleanup['late_seconds'] >= 86400 ) {
			$status = Finding::worse( $status, Finding::WARN );
		}
		$tables = array();
		foreach ( (array) $r['tables'] as $t ) {
			$tables[] = array( 'table' => $t['table'], 'rows' => $t['rows'], 'size' => Bytes::human( (int) $t['bytes'] ) );
		}
		$counts     = (array) $as['counts'];
		$actionsN   = array_sum( array_map( 'intval', $counts ) );
		$logsN      = $r['logs_rows'];
		$evidence = array(
			'retention_period'          => Bytes::duration( $retain ),
			'purged_statuses'           => $as['settings']['purge_statuses'],
			'past_retention'            => $past,
			'failed_past_retention'     => $r['failed_past_retention'],
			'oldest_complete_age'       => null === $r['oldest_complete_seconds'] ? null : Bytes::duration( (int) $r['oldest_complete_seconds'] ),
			'actions_by_status'         => $counts,
			'logs_per_action'           => ( null !== $logsN && $actionsN > 0 ) ? round( $logsN / $actionsN, 1 ) : null,
			'tables'                    => $tables,
			'cleanup'                   => is_array( $cleanup ) ? ( $cleanup['pending'] ? sprintf( 'scheduled cleanup action pending%s', null === $cleanup['late_seconds'] ? '' : ( $cleanup['late_seconds'] > 0 ? ', ' . Bytes::duration( (int) $cleanup['late_seconds'] ) . ' late' : ', not due yet' ) ) : 'scheduled cleanup action missing' ) : 'inline with each queue run (Action Scheduler < 4.0)',
			'cleanup_batch_size'        => $as['settings']['cleanup_batch_size'],
		);
		$summary = sprintf( '%s actions past the %s retention window', number_format( $past ), Bytes::duration( $retain ) );
		$summary .= null === $bytes ? '.' : sprintf( '; actions and logs tables hold %s.', Bytes::human( $bytes ) );
		if ( Finding::OK !== $status ) {
			$summary .= is_array( $cleanup )
				? ' Action Scheduler 4.x deletes old actions in a daily scheduled cleanup action, which itself needs a working queue runner.'
				: sprintf( ' Action Scheduler < 4.0 deletes at most %d actions per status per queue run, so a backlog this size means the runner is not running often enough or retention was raised by a filter.', (int) $as['settings']['cleanup_batch_size'] );
		}
		$next = Finding::OK === $status
			? 'No action needed.'
			: 'Get the runner healthy first (as_runner), then clean in bounded batches during a quiet hour: `wp action-scheduler clean --status=complete,canceled --before=\'31 days ago\' --batch-size=1000 --pause=1`. Logs rows are deleted with their actions. Check for an `action_scheduler_retention_period` filter that raised retention.';
		return new Finding( 'as_retention', $title, $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_LOW );
	}

	/** @param array<string,mixed> $as */
	public static function runner( array $as ): Finding {
		$title = 'Action Scheduler runner';
		if ( $g = self::gate( $as, 'as_runner', $title ) ) {
			return $g;
		}
		$r          = $as['runner'];
		$now        = (int) $as['now'];
		$thresholds = array(
			'warn' => 'WP-Cron queue event >= 10 min late, or DISABLE_WP_CRON with no system cron entry and no WP-CLI runs in 24 h',
			'fail' => 'past-due actions exist and nothing completed in the last hour, or the queue event is >= 1 h late with nothing completed',
		);
		$next      = $r['run_queue_next'];
		$queueLag  = null === $next ? null : max( 0, $now - (int) $next );
		$done1h    = $r['completed_1h'];
		$ctx       = (array) $r['by_context_24h'];
		$cliRuns   = (int) ( $ctx['WP CLI'] ?? 0 );
		$refs      = $r['system_cron'];
		$asRef     = is_array( $refs ) && array() !== array_filter( $refs, static function ( $x ) {
			return 'wp action-scheduler run' === $x['kind'];
		} );
		$disable   = (bool) $r['DISABLE_WP_CRON'];
		$pastDue   = (int) ( $as['past_due']['count'] ?? 0 );

		if ( $asRef || ( $cliRuns > 0 && $cliRuns >= array_sum( array_map( 'intval', $ctx ) ) / 2 ) ) {
			$mode = 'WP-CLI (`wp action-scheduler run`)' . ( $asRef ? ', scheduler entry found' : ', inferred from completions in the last 24 h' );
		} elseif ( $disable ) {
			$mode = 'WP-Cron, triggered by a system scheduler (DISABLE_WP_CRON)';
		} else {
			$mode = 'WP-Cron on page visits (loopback), plus the async request runner on admin requests';
		}

		$status = Finding::OK;
		$notes  = array();
		if ( null === $next && ! $asRef && 0 === $cliRuns ) {
			$status  = Finding::WARN;
			$notes[] = 'The action_scheduler_run_queue cron event is not scheduled, so WP-Cron never starts the queue.';
		} elseif ( null !== $queueLag && $queueLag >= self::RUNNER_WARN_LAG ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( 'The every-minute WP-Cron event action_scheduler_run_queue is %s late: WP-Cron itself is not firing (see cron_runner).', Bytes::duration( $queueLag ) );
		}
		if ( $pastDue > 0 && 0 === $done1h ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( '%s actions are past due and none completed in the last hour: the queue is stalled.', number_format( $pastDue ) );
		} elseif ( null !== $queueLag && $queueLag >= self::RUNNER_FAIL_LAG && 0 === $done1h ) {
			$status  = Finding::FAIL;
			$notes[] = 'Nothing completed in the last hour.';
		}
		if ( $disable && ! $asRef && 0 === $cliRuns && is_array( $refs ) && array() === $refs ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = 'DISABLE_WP_CRON is true, no readable crontab or systemd entry runs WordPress cron, and no action ran through WP-CLI in 24 h.';
		}

		$last     = $r['last_complete_seconds'];
		$evidence = array(
			'mode'                       => $mode,
			'version'                    => $as['version'],
			'store'                      => $as['store'],
			'DISABLE_WP_CRON'            => $disable,
			'run_queue_event'            => null === $next ? 'not scheduled' : ( $queueLag > 0 ? Bytes::duration( $queueLag ) . ' late' : 'on time' ),
			'async_request_runner'       => $as['settings']['async_allowed'],
			'completed_last_hour'        => $done1h,
			'completed_last_24h'         => $r['completed_24h'],
			'completed_24h_by_context'   => $ctx,
			'last_completion_ago'        => null === $last ? null : Bytes::duration( (int) $last ),
			'batch_size'                 => $as['settings']['batch_size'],
			'concurrent_batches'         => $as['settings']['concurrent_batches'],
			'time_limit_seconds'         => $as['settings']['time_limit'],
			'system_cron_entries'        => $refs,
			'notes'                      => $notes,
		);
		$summary = sprintf( 'Runner: %s. %s completed in the last hour%s.', $mode, null === $done1h ? '?' : number_format( (int) $done1h ),
			null === $last ? '' : ', last completion ' . Bytes::duration( (int) $last ) . ' ago' );
		$summary .= $notes ? ' ' . implode( ' ', $notes ) : '';

		if ( Finding::OK === $status ) {
			$fix = 'No action needed. For busy WooCommerce stores, a dedicated system cron (`* * * * * wp action-scheduler run --quiet`) decouples the queue from page traffic.';
		} else {
			$fix = 'Make one runner reliable. Either fix WP-Cron (cron_runner explains how) or add `* * * * * cd /path/to/site && wp action-scheduler run --quiet` for the site user. Raise throughput only after it runs: the `action_scheduler_queue_runner_concurrent_batches` and `action_scheduler_queue_runner_batch_size` filters.';
		}
		return new Finding( 'as_runner', $title, $status, $summary, $evidence, $thresholds, $fix, Finding::IMPACT_HIGH );
	}

	/**
	 * Human ages for evidence rows that carry *_seconds.
	 *
	 * @param list<array<string,mixed>> $rows
	 * @return list<array<string,mixed>>
	 */
	private static function ages( array $rows ): array {
		return array_map( static function ( $row ) {
			if ( isset( $row['oldest_seconds'] ) ) {
				$row['oldest'] = Bytes::duration( (int) $row['oldest_seconds'] );
				unset( $row['oldest_seconds'] );
			}
			return $row;
		}, array_slice( $rows, 0, 10 ) );
	}

	/**
	 * LIKE pattern from a printf-style message format: placeholders become %, literal parts are escaped.
	 * Used to classify log messages without ever selecting them.
	 *
	 * @param callable(string):string $escLike $wpdb->esc_like
	 */
	public static function likeFromFormat( string $format, callable $escLike ): string {
		$parts = preg_split( '/%(?:\d+\$)?[sd]/', $format ) ?: array( $format );
		return implode( '%', array_map( $escLike, $parts ) );
	}
}
