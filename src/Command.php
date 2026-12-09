<?php
namespace HostingDoctor;

use WP_CLI;

final class Command {
	/**
	 * Read-only hosting health checks: autoloaded option size, persistent object cache,
	 * overdue cron events and PHP memory limits.
	 *
	 * Every finding shows observed evidence, a status (ok, warn, fail, unavailable) and a
	 * practical next check. Option values and cron arguments are never read into the output.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. JSON carries a schema_version.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp hosting doctor
	 *     wp hosting doctor --format=json
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function __invoke( $args, $assoc_args ): void {
		$report = Report::build( ( new Collector() )->run(), gmdate( 'Y-m-d\TH:i:s\Z' ) );
		$format = $assoc_args['format'] ?? 'text';
		// Plain STDOUT write: no WP-CLI prefixes or colors in machine-readable output.
		fwrite( STDOUT, 'json' === $format ? Report::toJson( $report ) : Report::toText( $report ) );
	}
}
