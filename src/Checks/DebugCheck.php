<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Debug constants that are fine on staging and harmful in production.
 */
final class DebugCheck {
	public const LOG_WARN_BYTES = 104857600; // 100 MiB

	/**
	 * @param array{
	 *   environment: string,
	 *   environment_source: string,
	 *   WP_DEBUG: bool,
	 *   WP_DEBUG_DISPLAY: bool|null,
	 *   WP_DEBUG_LOG: bool|string,
	 *   SCRIPT_DEBUG: bool,
	 *   SAVEQUERIES: bool,
	 *   log_path: string|null,
	 *   log_bytes: int|null,
	 *   log_in_webroot: bool|null
	 * } $in WP_DEBUG_DISPLAY null means "not defined" (WordPress treats that as true).
	 */
	public static function evaluate( array $in ): Finding {
		$thresholds = array(
			'fail' => 'production with WP_DEBUG on and WP_DEBUG_DISPLAY not false (errors printed into pages)',
			'warn' => 'production with SAVEQUERIES or SCRIPT_DEBUG on; a debug.log inside the web root; a debug.log >= 100 MiB',
		);
		$prod    = 'production' === $in['environment'];
		$display = $in['WP_DEBUG'] && false !== $in['WP_DEBUG_DISPLAY'];

		$evidence = array(
			'environment'      => $in['environment'],
			'environment_from' => $in['environment_source'],
			'WP_DEBUG'         => $in['WP_DEBUG'],
			'WP_DEBUG_DISPLAY' => null === $in['WP_DEBUG_DISPLAY'] ? 'not defined (defaults to true)' : $in['WP_DEBUG_DISPLAY'],
			'WP_DEBUG_LOG'     => $in['WP_DEBUG_LOG'],
			'SCRIPT_DEBUG'     => $in['SCRIPT_DEBUG'],
			'SAVEQUERIES'      => $in['SAVEQUERIES'],
			'debug_log'        => $in['log_path'],
			'debug_log_bytes'  => $in['log_bytes'],
			'debug_log_in_web_root' => $in['log_in_webroot'],
		);

		$status = Finding::OK;
		$notes  = array();
		if ( $prod && $display ) {
			$status  = Finding::FAIL;
			$notes[] = 'WP_DEBUG is on and WP_DEBUG_DISPLAY is not false: PHP notices, warnings and file paths are printed into pages visitors and crawlers see.';
		}
		if ( $prod && $in['SAVEQUERIES'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = 'SAVEQUERIES keeps every SQL query and its backtrace in memory for each request.';
		}
		if ( $prod && $in['SCRIPT_DEBUG'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = 'SCRIPT_DEBUG serves unminified core JS and CSS.';
		}
		if ( null !== $in['log_bytes'] && true === $in['log_in_webroot'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'A %s debug log sits inside the web root, where it is downloadable unless the web server blocks it.', Bytes::human( $in['log_bytes'] ) );
		}
		if ( null !== $in['log_bytes'] && $in['log_bytes'] >= self::LOG_WARN_BYTES ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'The debug log is %s.', Bytes::human( $in['log_bytes'] ) );
		}
		if ( ! $prod && ( $display || $in['SAVEQUERIES'] ) ) {
			$notes[] = sprintf( 'Debug output is on, which is expected for a "%s" environment.', $in['environment'] );
		}
		$evidence['notes'] = $notes;

		$summary = sprintf( 'Environment "%s" (%s); WP_DEBUG %s.', $in['environment'], $in['environment_source'], $in['WP_DEBUG'] ? 'on' : 'off' );
		$summary .= $notes ? ' ' . implode( ' ', $notes ) : '';

		$next = Finding::OK === $status
			? 'No action needed.'
			: 'In wp-config.php set `define( \'WP_DEBUG_DISPLAY\', false );` and `@ini_set( \'display_errors\', 0 );`; log to a path outside the web root with `define( \'WP_DEBUG_LOG\', \'/var/log/php/site-debug.log\' );`. Confirm the old log is not public: `curl -sI https://<site>/wp-content/debug.log` should return 403 or 404.';

		return new Finding( 'debug_display', 'Debug settings in production', $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}
}
