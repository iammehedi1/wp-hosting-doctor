<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

final class CronCheck {
	/** Events late by less than this are normal WP-Cron lag. */
	public const GRACE_SECONDS = 900;      // 15 minutes
	public const FAIL_SECONDS  = 3600;     // 1 hour
	/** Same hook with identical args scheduled this many times is a plugin scheduling bug. */
	public const DUPLICATE_WARN = 5;
	/** The cron option is autoloaded and rewritten after every run. */
	public const OPTION_WARN_BYTES = 1048576;
	private const MAX_LISTED       = 5;

	/**
	 * @param list<array{hook:string,timestamp:int,interval?:int|null,sig?:string}>|null $events Scheduled events. sig is a hash of the args; the args themselves never reach this class.
	 * @param int|null $cronOptionBytes Serialized size of the cron option.
	 */
	public static function evaluate( ?array $events, int $now, ?bool $disableWpCron = null, ?bool $alternateWpCron = null, ?int $cronOptionBytes = null ): Finding {
		$thresholds = array(
			'overdue' => 'scheduled time >= 15 minutes in the past',
			'warn'    => 'at least one overdue event; a hook with identical args scheduled >= ' . self::DUPLICATE_WARN . ' times; cron option >= 1 MiB',
			'fail'    => 'oldest overdue event >= 1 hour late',
		);

		if ( null === $events ) {
			return new Finding( 'cron_overdue', 'Overdue cron events', Finding::UNAVAILABLE, 'Could not read the cron schedule.',
				array( 'total_events' => null, 'DISABLE_WP_CRON' => $disableWpCron, 'ALTERNATE_WP_CRON' => $alternateWpCron ), $thresholds,
				'Run `wp cron event list --fields=hook,next_run_relative` to see whether the cron option is readable.' );
		}

		$overdue = array();
		$sigs    = array();
		foreach ( $events as $event ) {
			$lag      = $now - (int) $event['timestamp'];
			$interval = isset( $event['interval'] ) ? (int) $event['interval'] : 0;
			if ( $lag >= self::GRACE_SECONDS ) {
				$overdue[] = array(
					'hook'         => (string) $event['hook'],
					'late_seconds' => $lag,
					'schedule'     => $interval > 0 ? Bytes::duration( $interval ) : 'once',
					// A recurring event that is N intervals late has silently skipped N runs.
					'missed_runs'  => $interval > 0 ? intdiv( $lag, $interval ) : 0,
				);
			}
			if ( isset( $event['sig'] ) ) {
				$key          = $event['hook'] . "\0" . $event['sig'];
				$sigs[ $key ] = ( $sigs[ $key ] ?? 0 ) + 1;
			}
		}
		usort( $overdue, static function ( $a, $b ) {
			return $b['late_seconds'] <=> $a['late_seconds'];
		} );
		$oldest = $overdue[0]['late_seconds'] ?? 0;

		$duplicates = array();
		arsort( $sigs );
		foreach ( $sigs as $key => $n ) {
			if ( $n >= self::DUPLICATE_WARN ) {
				$duplicates[] = array( 'hook' => strstr( $key, "\0", true ), 'copies' => $n );
			}
		}

		$status = array() === $overdue ? Finding::OK : ( $oldest >= self::FAIL_SECONDS ? Finding::FAIL : Finding::WARN );
		if ( $duplicates || ( null !== $cronOptionBytes && $cronOptionBytes >= self::OPTION_WARN_BYTES ) ) {
			$status = Finding::worse( $status, Finding::WARN );
		}

		$evidence = array(
			'total_events'           => count( $events ),
			'overdue_events'         => count( $overdue ),
			'oldest_overdue_seconds' => $oldest,
			'oldest_overdue_human'   => Bytes::duration( $oldest ),
			'most_overdue'           => array_slice( $overdue, 0, self::MAX_LISTED ),
			'duplicate_schedules'    => array_slice( $duplicates, 0, self::MAX_LISTED ),
			'cron_option_bytes'      => $cronOptionBytes,
			'DISABLE_WP_CRON'        => $disableWpCron,
			'ALTERNATE_WP_CRON'      => $alternateWpCron,
		);

		if ( Finding::OK === $status ) {
			return new Finding( 'cron_overdue', 'Overdue cron events', Finding::OK,
				sprintf( 'None of %d scheduled events is 15 minutes or more overdue.', count( $events ) ), $evidence, $thresholds,
				'No action needed.' );
		}

		$summary = array() === $overdue
			? sprintf( 'None of %d events is overdue.', count( $events ) )
			: sprintf( '%d of %d events overdue; oldest is %s late.', count( $overdue ), count( $events ), Bytes::duration( $oldest ) );
		$missed = array_sum( array_column( $overdue, 'missed_runs' ) );
		if ( $missed > 0 ) {
			$summary .= sprintf( ' Recurring events have skipped %s runs in total.', number_format( $missed ) );
		}
		if ( $duplicates ) {
			$summary .= sprintf( ' %s is scheduled %d times with identical args.', $duplicates[0]['hook'], $duplicates[0]['copies'] );
		}
		if ( null !== $cronOptionBytes && $cronOptionBytes >= self::OPTION_WARN_BYTES ) {
			$summary .= sprintf( ' The cron option is %s and is rewritten after every run.', Bytes::human( $cronOptionBytes ) );
		}
		$next    = array() === $overdue
			? ( $duplicates
				? 'Find the plugin that schedules the duplicated hook (`wp cron event list --hook=<hook> --fields=hook,next_run_relative,recurrence`); it is missing a wp_next_scheduled() guard.'
				: 'The cron option is large; list events with `wp cron event list --fields=hook,next_run_relative,recurrence` and find hooks scheduled with unique arguments on every request.' )
			: ( true === $disableWpCron
				? 'DISABLE_WP_CRON is true, so WP-Cron only runs when a system scheduler calls it. Check the server crontab or host scheduler for `wp cron event run --due-now` (or wp-cron.php) and its last successful run.'
				: 'WP-Cron runs on page visits. List due events with `wp cron event list --fields=hook,next_run_relative`, check Site Health for blocked loopback requests, and consider a system cron that runs `wp cron event run --due-now`.' );

		return new Finding( 'cron_overdue', 'Overdue cron events', $status, $summary, $evidence, $thresholds, $next );
	}
}
