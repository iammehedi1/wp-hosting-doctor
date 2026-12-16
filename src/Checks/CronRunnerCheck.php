<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Who runs WP-Cron, and is it running? WordPress keeps no "last run" stamp, but a recurring event
 * is rescheduled into the future every time it runs, so the lag of the most overdue recurring
 * event (interval <= 1 day) is a reliable liveness signal.
 */
final class CronRunnerCheck {
	public const WARN_LAG = 900;   // 15 minutes
	public const FAIL_LAG = 3600;  // 1 hour

	/**
	 * @param int|null $recurringLag Seconds the most overdue recurring event (interval <= 1 day) is late; 0 if none is due; null if there are no such events.
	 * @param array{refs:list<array{source:string,kind:string}>,checked:list<string>}|null $systemCron
	 *        Scheduler entries that mention WordPress cron, from the places this user can read. Matching lines are never returned.
	 */
	public static function evaluate( bool $disableWpCron, bool $alternateWpCron, ?int $recurringLag, ?array $systemCron ): Finding {
		$thresholds = array(
			'warn' => 'most overdue recurring event >= 15 min late, or DISABLE_WP_CRON with no system cron entry found',
			'fail' => 'most overdue recurring event >= 1 hour late',
		);
		$refs  = null === $systemCron ? null : $systemCron['refs'];
		$found = is_array( $refs ) && array() !== $refs;
		$mode  = $disableWpCron
			? ( $found ? 'system scheduler (DISABLE_WP_CRON, entry found)' : 'system scheduler expected (DISABLE_WP_CRON), no entry found' )
			: ( $alternateWpCron ? 'WP-Cron via redirect (ALTERNATE_WP_CRON)' : 'WP-Cron on page visits (loopback request to wp-cron.php)' );

		$evidence = array(
			'mode'                   => $mode,
			'DISABLE_WP_CRON'        => $disableWpCron,
			'ALTERNATE_WP_CRON'      => $alternateWpCron,
			'recurring_lag_seconds'  => $recurringLag,
			'system_cron_entries'    => $refs,
			'places_checked'         => null === $systemCron ? null : $systemCron['checked'],
		);

		if ( null === $recurringLag ) {
			return new Finding( 'cron_runner', 'Cron runner', Finding::UNAVAILABLE, 'No recurring events with an interval of a day or less, so cron liveness cannot be inferred. Mode: ' . $mode . '.', $evidence, $thresholds,
				'WordPress core schedules wp_version_check twice daily; if it is missing, the cron option may have been reset. Run `wp cron event list`.', Finding::IMPACT_HIGH );
		}

		$status = $recurringLag >= self::FAIL_LAG ? Finding::FAIL : ( $recurringLag >= self::WARN_LAG ? Finding::WARN : Finding::OK );
		$alive  = Finding::OK === $status;
		if ( $disableWpCron && ! $found && null !== $refs ) {
			$status = Finding::worse( $status, Finding::WARN );
		}

		if ( $alive ) {
			$summary = sprintf( 'Cron is running: no recurring event is 15 minutes late. Mode: %s.', $mode );
		} else {
			$summary = sprintf( 'Cron is not running reliably: a recurring event is %s late. Mode: %s.', Bytes::duration( $recurringLag ), $mode );
		}
		if ( $disableWpCron && ! $found ) {
			$summary .= null === $refs
				? ' Could not read any scheduler configuration from this user.'
				: ' No crontab or systemd entry mentioning wp-cron.php, `wp cron event run` or `wp action-scheduler run` was readable by this user.';
		}

		if ( $alive && $disableWpCron && ! $found ) {
			$next = 'Something runs cron (it is on time), probably a host panel scheduler or another user\'s crontab. Confirm which, so it is not lost in a migration.';
		} elseif ( $alive ) {
			$next = $disableWpCron
				? 'No action needed.'
				: 'No action needed. WP-Cron depends on traffic: on low-traffic sites jobs run late, on busy sites every request checks the schedule. A system cron (`*/5 * * * * wp cron event run --due-now --path=...`) with DISABLE_WP_CRON is more predictable.';
		} elseif ( $disableWpCron && $found ) {
			$next = 'A scheduler entry exists but cron is late: run the entry\'s command by hand as the same user and check its exit code, PHP binary, --path and output (mail or log). A failing PHP fatal in one hook can stop the whole run.';
		} elseif ( $disableWpCron ) {
			$next = 'DISABLE_WP_CRON is true and nothing appears to run cron. Add a system cron, e.g. `*/5 * * * * cd /path/to/site && wp cron event run --due-now --quiet`, or remove DISABLE_WP_CRON.';
		} else {
			$next = 'WP-Cron fires from page visits through a loopback HTTP request to wp-cron.php. Check Tools > Site Health for a loopback failure (basic auth, firewall/WAF rule, DNS that does not resolve to this server, a self-signed certificate), and whether the site gets traffic at all.';
		}

		return new Finding( 'cron_runner', 'Cron runner', $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}
}
