<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

final class MemoryCheck {
	public const FAIL_BELOW = 67108864;    // 64 MiB
	public const WARN_BELOW = 134217728;   // 128 MiB

	public static function evaluate( ?string $phpLimit, ?string $wpLimit, ?string $wpMaxLimit, string $sapi = 'cli' ): Finding {
		$thresholds = array(
			'fail' => 'effective memory_limit < 64 MiB',
			'warn' => 'memory_limit < 128 MiB, WP_MEMORY_LIMIT above the effective limit, or WP_MAX_MEMORY_LIMIT below WP_MEMORY_LIMIT',
		);

		$php   = Bytes::parse( $phpLimit );
		$wp    = Bytes::parse( $wpLimit );
		$wpMax = Bytes::parse( $wpMaxLimit );

		$evidence = array(
			'php_sapi'            => $sapi,
			'memory_limit'        => $phpLimit,
			'memory_limit_bytes'  => $php,
			'WP_MEMORY_LIMIT'     => $wpLimit,
			'WP_MAX_MEMORY_LIMIT' => $wpMaxLimit,
			'notes'               => array(),
		);

		$sapiNote = sprintf( 'These values come from the %s process. Web requests can use a different php.ini or PHP-FPM pool: compare with Site Health > Info > Server > PHP memory limit.', $sapi );

		if ( null === $php ) {
			return new Finding( 'memory_limits', 'PHP memory limits', Finding::UNAVAILABLE, 'Could not read or parse PHP memory_limit.', $evidence, $thresholds,
				'Run `wp eval "echo ini_get(\'memory_limit\');"` and check that memory_limit uses PHP shorthand such as 256M. ' . $sapiNote );
		}

		$status = Finding::OK;
		$notes  = array();
		if ( -1 !== $php && $php < self::FAIL_BELOW ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( 'memory_limit %s is below 64 MiB.', Bytes::human( $php ) );
		} elseif ( -1 !== $php && $php < self::WARN_BELOW ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( 'memory_limit %s is below 128 MiB.', Bytes::human( $php ) );
		}
		if ( -1 !== $php && null !== $wp && ( -1 === $wp || $wp > $php ) ) {
			$status  = Finding::FAIL === $status ? $status : Finding::WARN;
			$notes[] = 'WP_MEMORY_LIMIT is higher than the effective memory_limit, so WordPress could not raise it (the host may lock memory_limit).';
		}
		if ( null !== $wp && null !== $wpMax && -1 !== $wp && -1 !== $wpMax && $wpMax < $wp ) {
			$status  = Finding::FAIL === $status ? $status : Finding::WARN;
			$notes[] = 'WP_MAX_MEMORY_LIMIT (admin and heavy tasks) is lower than WP_MEMORY_LIMIT.';
		}
		$evidence['notes'] = $notes;

		$summary = sprintf( 'memory_limit %s (%s); WP_MEMORY_LIMIT %s; WP_MAX_MEMORY_LIMIT %s.',
			-1 === $php ? 'unlimited' : Bytes::human( $php ), $sapi, $wpLimit ?? 'not defined', $wpMaxLimit ?? 'not defined' );

		$next = Finding::OK === $status
			? $sapiNote
			: 'Raise memory_limit in the PHP-FPM pool or php.ini to at least 128M and keep WP_MEMORY_LIMIT <= memory_limit <= WP_MAX_MEMORY_LIMIT. ' . $sapiNote;

		return new Finding( 'memory_limits', 'PHP memory limits', $status, $summary, $evidence, $thresholds, $next );
	}
}
