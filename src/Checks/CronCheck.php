<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

final class CronCheck {
	/** Events late by less than this are normal WP-Cron lag. */
	public const GRACE_SECONDS = 900;      // 15 minutes
	public const FAIL_SECONDS  = 3600;     // 1 hour
	private const MAX_LISTED   = 5;

	/**
	 * @param list<array{hook:string,timestamp:int}>|null $events Scheduled events (hook and time only, never args).
	 */
	public static function evaluate( ?array $events, int $now, ?bool $disableWpCron = null, ?bool $alternateWpCron = null ): Finding {
		$thresholds = array(
			'overdue' => 'scheduled time >= 15 minutes in the past',
			'warn'    => 'at least one overdue event',
			'fail'    => 'oldest overdue event >= 1 hour late',
		);

		if ( null === $events ) {
			return new Finding( 'cron_overdue', 'Overdue cron events', Finding::UNAVAILABLE, 'Could not read the cron schedule.',
				array( 'total_events' => null, 'DISABLE_WP_CRON' => $disableWpCron, 'ALTERNATE_WP_CRON' => $alternateWpCron ), $thresholds,
				'Run `wp cron event list --fields=hook,next_run_relative` to see whether the cron option is readable.' );
		}

		$overdue = array();
		foreach ( $events as $event ) {
			$lag = $now - (int) $event['timestamp'];
			if ( $lag >= self::GRACE_SECONDS ) {
				$overdue[] = array( 'hook' => (string) $event['hook'], 'late_seconds' => $lag );
			}
		}
		usort( $overdue, static fn( $a, $b ) => $b['late_seconds'] <=> $a['late_seconds'] );
		$oldest = $overdue[0]['late_seconds'] ?? 0;

		$status = array() === $overdue ? Finding::OK : ( $oldest >= self::FAIL_SECONDS ? Finding::FAIL : Finding::WARN );

		$evidence = array(
			'total_events'           => count( $events ),
			'overdue_events'         => count( $overdue ),
			'oldest_overdue_seconds' => $oldest,
			'oldest_overdue_human'   => Bytes::duration( $oldest ),
			'most_overdue'           => array_slice( $overdue, 0, self::MAX_LISTED ),
			'DISABLE_WP_CRON'        => $disableWpCron,
			'ALTERNATE_WP_CRON'      => $alternateWpCron,
		);

		if ( Finding::OK === $status ) {
			return new Finding( 'cron_overdue', 'Overdue cron events', Finding::OK,
				sprintf( 'None of %d scheduled events is 15 minutes or more overdue.', count( $events ) ), $evidence, $thresholds,
				'No action needed.' );
		}

		$summary = sprintf( '%d of %d events overdue; oldest is %s late.', count( $overdue ), count( $events ), Bytes::duration( $oldest ) );
		$next    = true === $disableWpCron
			? 'DISABLE_WP_CRON is true, so WP-Cron only runs when a system scheduler calls it. Check the server crontab or host scheduler for `wp cron event run --due-now` (or wp-cron.php) and its last successful run.'
			: 'WP-Cron runs on page visits. List due events with `wp cron event list --fields=hook,next_run_relative`, check Site Health for blocked loopback requests, and consider a system cron that runs `wp cron event run --due-now`.';

		return new Finding( 'cron_overdue', 'Overdue cron events', $status, $summary, $evidence, $thresholds, $next );
	}
}
