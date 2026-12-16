<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Total size of autoloaded options. Inputs are sizes and names only; values never reach this class.
 */
final class AutoloadCheck {
	/** Same default as WordPress core Site Health (site_status_autoloaded_options_size_limit). */
	public const WARN_BYTES = 819200;      // 800 KiB
	public const FAIL_BYTES = 3145728;     // 3 MiB

	/**
	 * @param int|null              $totalBytes Sum of LENGTH(option_value) for autoloaded rows, null if not measured.
	 * @param int|null              $count      Number of autoloaded rows.
	 * @param list<array<string,mixed>> $largest Rows with option_name, bytes and optionally owner, source, installed; largest first.
	 * @param list<array<string,mixed>> $byOwner Rows with owner, options, bytes, installed; largest first.
	 */
	public static function evaluate( ?int $totalBytes, ?int $count, array $largest = array(), array $byOwner = array() ): Finding {
		$thresholds = array(
			'warn' => '>= 800 KiB total autoloaded (WordPress Site Health default)',
			'fail' => '>= 3 MiB total autoloaded',
		);

		if ( null === $totalBytes ) {
			return new Finding(
				'autoload_size',
				'Autoloaded options',
				Finding::UNAVAILABLE,
				'Could not measure autoloaded option size.',
				array( 'total_bytes' => null, 'option_count' => $count ),
				$thresholds,
				'Confirm database access with `wp db check`, then count rows with `wp option list --autoload=on --format=count`.'
			);
		}

		$status = $totalBytes >= self::FAIL_BYTES ? Finding::FAIL : ( $totalBytes >= self::WARN_BYTES ? Finding::WARN : Finding::OK );

		$summary = sprintf( '%s autoloaded across %s options.', Bytes::human( $totalBytes ), null === $count ? 'an unknown number of' : number_format( $count ) );
		if ( array() !== $byOwner && $totalBytes > 0 ) {
			$summary .= sprintf( ' Largest owner: %s with %s (%d%%).', $byOwner[0]['owner'], Bytes::human( (int) $byOwner[0]['bytes'] ), (int) round( 100 * $byOwner[0]['bytes'] / $totalBytes ) );
		}
		$orphans = array_values( array_filter( $byOwner, static function ( $o ) {
			return false === ( $o['installed'] ?? null );
		} ) );
		$orphanBytes = array_sum( array_column( $orphans, 'bytes' ) );
		if ( $orphanBytes > 0 ) {
			$summary .= sprintf( ' %s belongs to plugins that are not installed.', Bytes::human( (int) $orphanBytes ) );
		}

		$next = Finding::OK === $status
			? 'No action needed. Re-run after adding plugins that store settings or caches in options.'
			: 'Rank autoloaded options by size without printing values: `wp option list --autoload=on --fields=option_name,size_bytes --format=csv | sort -t, -k2 -rn | head`. For each large name, ask the owning plugin whether it must load on every request; for names owned by plugins that are no longer installed, back up and then `wp option set-autoload <name> off` (WordPress 6.4+) or delete them.';

		return new Finding(
			'autoload_size',
			'Autoloaded options',
			$status,
			$summary,
			array(
				'total_bytes'     => $totalBytes,
				'total_human'     => Bytes::human( $totalBytes ),
				'option_count'    => $count,
				'largest_options' => $largest,
				'by_owner'        => $byOwner,
			),
			$thresholds,
			$next,
			Finding::IMPACT_HIGH
		);
	}
}
