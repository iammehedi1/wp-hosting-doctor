<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Transients past their timeout that are still stored in the options table.
 */
final class TransientsCheck {
	public const WARN_ROWS  = 1000;
	public const WARN_BYTES = 1048576;   // 1 MiB
	public const FAIL_ROWS  = 50000;
	public const FAIL_BYTES = 33554432;  // 32 MiB

	/**
	 * @param array{expired:int,expired_bytes:int,expired_autoloaded:int,total:int,total_bytes:int,top_prefixes:list<array<string,mixed>>}|null $stats
	 *        Counts cover both _transient_ and _site_transient_ rows. Prefixes are name stems only.
	 * @param bool|null $externalCache wp_using_ext_object_cache()
	 */
	public static function evaluate( ?array $stats, ?bool $externalCache ): Finding {
		$thresholds = array(
			'warn' => sprintf( '>= %s expired rows or >= %s', number_format( self::WARN_ROWS ), Bytes::human( self::WARN_BYTES ) ),
			'fail' => sprintf( '>= %s expired rows or >= %s', number_format( self::FAIL_ROWS ), Bytes::human( self::FAIL_BYTES ) ),
		);
		if ( null === $stats ) {
			return new Finding( 'expired_transients', 'Expired transients', Finding::UNAVAILABLE, 'Could not count transients in the options table.', array( 'expired' => null ), $thresholds,
				'Run `wp transient list --format=count` to confirm the options table is readable.' );
		}

		$rows   = $stats['expired'];
		$bytes  = $stats['expired_bytes'];
		$status = ( $rows >= self::FAIL_ROWS || $bytes >= self::FAIL_BYTES ) ? Finding::FAIL
			: ( ( $rows >= self::WARN_ROWS || $bytes >= self::WARN_BYTES ) ? Finding::WARN : Finding::OK );

		$evidence = array(
			'expired_rows'           => $rows,
			'expired_bytes'          => $bytes,
			'expired_human'          => Bytes::human( $bytes ),
			'expired_autoloaded'     => $stats['expired_autoloaded'],
			'transient_rows'         => $stats['total'],
			'transient_bytes'        => $stats['total_bytes'],
			'external_object_cache'  => $externalCache,
			'top_expired_prefixes'   => $stats['top_prefixes'],
		);

		$summary = sprintf( '%s expired transients (%s) still in the options table, of %s transient rows (%s).',
			number_format( $rows ), Bytes::human( $bytes ), number_format( $stats['total'] ), Bytes::human( $stats['total_bytes'] ) );
		if ( true === $externalCache && $stats['total'] > 0 ) {
			$summary .= ' A persistent object cache is active, so WordPress stores new transients there: these rows are leftovers from before it was enabled.';
		}

		$next = Finding::OK === $status
			? 'No action needed.'
			: 'WordPress deletes expired transients once a day through the `delete_expired_transients` cron event, so a backlog usually means cron is not running (see the cron checks) or a plugin creates transients faster than that. Clean up deliberately with `wp transient delete --expired`, then fix the source named in top_expired_prefixes.';

		return new Finding( 'expired_transients', 'Expired transients', $status, $summary, $evidence, $thresholds, $next, Finding::IMPACT_MEDIUM );
	}

	/**
	 * Name stem for grouping: strips the transient prefix and trailing ids or hashes.
	 * "_transient_wc_report_orders_1700000000" -> "wc_report_orders", "_transient_feed_9b2c...e1" -> "feed".
	 */
	public static function stem( string $name ): string {
		$inner = (string) preg_replace( '/^_(site_)?transient_(timeout_)?/', '', $name );
		$stem  = (string) preg_replace( '/([_\-.]?([0-9a-f]{8,}|\d+))+$/i', '', $inner );
		return '' !== $stem ? $stem : ( '' !== $inner ? $inner : $name );
	}
}
