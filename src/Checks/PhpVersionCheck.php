<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Finding;

/**
 * PHP branch support status against the php.net support calendar.
 */
final class PhpVersionCheck {
	/** Source: https://www.php.net/supported-versions.php and https://www.php.net/eol.php, read on this date. */
	public const DATA_AS_OF = '2026-12-16';

	/** Warn when security support ends within this many days. */
	public const WARN_DAYS = 180;

	/** branch => [end of active support, end of security support] */
	public const BRANCHES = array(
		'5.6' => array( '2017-01-19', '2018-12-31' ),
		'7.0' => array( '2018-01-04', '2019-01-10' ),
		'7.1' => array( '2018-12-01', '2019-12-01' ),
		'7.2' => array( '2019-11-30', '2020-11-30' ),
		'7.3' => array( '2020-12-06', '2021-12-06' ),
		'7.4' => array( '2021-11-28', '2022-11-28' ),
		'8.0' => array( '2022-11-26', '2023-11-26' ),
		'8.1' => array( '2023-11-25', '2025-12-31' ),
		'8.2' => array( '2024-12-31', '2026-12-31' ),
		'8.3' => array( '2025-12-31', '2027-12-31' ),
		'8.4' => array( '2026-12-31', '2028-12-31' ),
		'8.5' => array( '2027-12-31', '2029-12-31' ),
		'8.6' => array( '2028-12-31', '2030-12-31' ),
	);

	/**
	 * @param string      $cliVersion PHP_VERSION of the process running the doctor.
	 * @param string|null $webVersion PHP_VERSION reported by a web SAPI snapshot, when one was given.
	 * @param string      $today      Y-m-d, injected for tests.
	 */
	public static function evaluate( string $cliVersion, ?string $webVersion, string $today ): Finding {
		$thresholds = array(
			'fail' => 'branch past its end of security support',
			'warn' => 'security support ends within ' . self::WARN_DAYS . ' days, or CLI and web run different PHP branches',
		);

		$measured = $webVersion ?? $cliVersion;
		$source   = null === $webVersion ? 'cli' : 'web snapshot';
		$branch   = self::branch( $measured );
		$cliBr    = self::branch( $cliVersion );
		$webBr    = null === $webVersion ? null : self::branch( $webVersion );

		$evidence = array(
			'php_version'            => $measured,
			'source'                 => $source,
			'branch'                 => $branch,
			'active_support_until'   => null,
			'security_support_until' => null,
			'days_of_security_left'  => null,
			'cli_version'            => $cliVersion,
			'web_version'            => $webVersion,
			'calendar_as_of'         => self::DATA_AS_OF,
		);

		if ( null === $branch ) {
			return new Finding( 'php_version', 'PHP version support', Finding::UNAVAILABLE, 'Could not parse the PHP version.', $evidence, $thresholds,
				'Run `php -v` and check Site Health > Info > Server.', Finding::IMPACT_HIGH );
		}

		$notes  = array();
		$status = Finding::OK;
		if ( null !== $webBr && $webBr !== $cliBr ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( 'WP-CLI and system cron run PHP %s but web requests run PHP %s. Code that works in one can fail in the other.', $cliBr, $webBr );
		}

		if ( ! isset( self::BRANCHES[ $branch ] ) ) {
			$newest = (string) array_key_last( self::BRANCHES );
			$newer  = version_compare( $branch, $newest, '>' );
			$status = $newer ? $status : Finding::FAIL;
			$notes[] = $newer
				? sprintf( 'PHP %s is newer than the support calendar in this release (data as of %s).', $branch, self::DATA_AS_OF )
				: sprintf( 'PHP %s is older than every branch in the support calendar and long past end of life.', $branch );
			$evidence['notes'] = $notes;
			return new Finding( 'php_version', 'PHP version support', $status, sprintf( 'PHP %s (%s). %s', $measured, $source, implode( ' ', $notes ) ), $evidence, $thresholds,
				self::next( $status ), Finding::IMPACT_HIGH );
		}

		list( $active, $security )          = self::BRANCHES[ $branch ];
		$daysLeft                           = (int) floor( ( strtotime( $security . ' 23:59:59 UTC' ) - strtotime( $today . ' 00:00:00 UTC' ) ) / 86400 );
		$evidence['active_support_until']   = $active;
		$evidence['security_support_until'] = $security;
		$evidence['days_of_security_left']  = $daysLeft;

		if ( $daysLeft < 0 ) {
			$status = Finding::FAIL;
			$phase  = sprintf( 'end of life since %s: no security fixes', $security );
		} elseif ( $today > $active ) {
			$phase = sprintf( 'security fixes only, until %s (%d days)', $security, $daysLeft );
			if ( $daysLeft <= self::WARN_DAYS ) {
				$status = Finding::worse( $status, Finding::WARN );
			}
		} else {
			$phase = sprintf( 'active support until %s, security until %s', $active, $security );
		}
		$evidence['notes'] = $notes;

		$summary = sprintf( 'PHP %s (%s): %s.', $measured, $source, $phase ) . ( $notes ? ' ' . implode( ' ', $notes ) : '' );
		return new Finding( 'php_version', 'PHP version support', $status, $summary, $evidence, $thresholds, self::next( $status ), Finding::IMPACT_HIGH );
	}

	private static function next( string $status ): string {
		$sapi = 'The doctor sees the CLI PHP unless you pass --web-snapshot; compare with Site Health > Info > Server, which reports the web PHP.';
		if ( Finding::OK === $status ) {
			return 'No action needed. ' . $sapi;
		}
		return 'Plan the upgrade on staging first: run `wp plugin list --fields=name,version,update` and check each plugin\'s "Requires PHP" and changelog, then switch the PHP-FPM pool (or the host panel PHP version) and the CLI binary together. ' . $sapi;
	}

	public static function branch( string $version ): ?string {
		return preg_match( '/^(\d+)\.(\d+)/', $version, $m ) ? $m[1] . '.' . $m[2] : null;
	}
}

