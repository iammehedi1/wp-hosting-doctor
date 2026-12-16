<?php
namespace HostingDoctor;

use WP_CLI;

final class Command {
	/**
	 * Read-only hosting diagnosis: PHP version and EOL, memory limits, OPcache, autoloaded options
	 * by owner, expired transients, table engines and sizes, object cache drop-in health, WP-Cron
	 * lag and runner, debug settings, site URLs, and six Action Scheduler checks.
	 *
	 * Every finding has evidence, a status (ok, warn, fail, unavailable, skip), a severity
	 * (status x impact) and a next check. Option values, cron and action arguments and log
	 * messages are never read into the output. Nothing is written.
	 *
	 * Exit codes follow the Nagios plugin convention: 0 ok, 1 warn, 2 fail, 3 unavailable
	 * (worst finding wins; skipped checks do not count). 4 means bad usage.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. JSON carries a schema_version.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - markdown
	 *   - text
	 * ---
	 *
	 * [--check=<checks>]
	 * : Comma-separated check ids or groups (php, database, cache, cron, config, action_scheduler).
	 *
	 * [--web-snapshot=<file>]
	 * : JSON from bin/web-snapshot.php run through PHP-FPM. Makes the PHP version, memory and
	 * OPcache checks judge the web SAPI instead of the CLI.
	 *
	 * [--list]
	 * : List check ids and groups, then exit.
	 *
	 * ## EXAMPLES
	 *
	 *     # Everything, as a table
	 *     wp hosting doctor
	 *
	 *     # Only Action Scheduler, as JSON for a script
	 *     wp hosting doctor --check=action_scheduler --format=json
	 *
	 *     # Monitoring: exit code only
	 *     wp hosting doctor --check=cron,as_runner --format=json > /dev/null; echo $?
	 *
	 *     # Judge PHP-FPM's OPcache, not the CLI's
	 *     wp hosting doctor --web-snapshot=web.json --check=php
	 *
	 * @param array<int,string>    $args
	 * @param array<string,string> $assoc_args
	 */
	public function __invoke( $args, $assoc_args ): void {
		if ( isset( $assoc_args['list'] ) ) {
			foreach ( Collector::CHECKS as $id => $group ) {
				fwrite( STDOUT, str_pad( $id, 20 ) . $group . "\n" );
			}
			return;
		}

		try {
			$ids = Collector::select( isset( $assoc_args['check'] ) ? explode( ',', (string) $assoc_args['check'] ) : array() );
			$web = null;
			if ( isset( $assoc_args['web-snapshot'] ) ) {
				$file = (string) $assoc_args['web-snapshot'];
				if ( ! is_readable( $file ) ) {
					throw new \InvalidArgumentException( "Cannot read web snapshot: $file" );
				}
				$web = WebSnapshot::fromJson( (string) file_get_contents( $file ) );
			}
		} catch ( \InvalidArgumentException $e ) {
			fwrite( STDERR, 'Error: ' . $e->getMessage() . "\n" );
			WP_CLI::halt( 4 );
		}

		$collector = new Collector( $web );
		$report    = Report::build( $collector->run( $ids ), gmdate( 'Y-m-d\TH:i:s\Z' ), Collector::CHECKS, $collector->environment() );
		$format    = $assoc_args['format'] ?? 'table';
		// Pipes and CI logs get a fixed width so captured output is stable.
		$width     = function_exists( 'posix_isatty' ) && posix_isatty( STDOUT ) && class_exists( '\cli\Shell' ) ? (int) \cli\Shell::columns() : 120;

		// Plain STDOUT write: no WP-CLI prefixes or colors in machine-readable output.
		if ( 'json' === $format ) {
			fwrite( STDOUT, Report::toJson( $report ) );
		} elseif ( 'markdown' === $format ) {
			fwrite( STDOUT, Report::toMarkdown( $report ) );
		} else {
			fwrite( STDOUT, Report::toTable( $report, min( 140, $width ) ) );
		}
		WP_CLI::halt( (int) $report['exit_code'] );
	}
}
