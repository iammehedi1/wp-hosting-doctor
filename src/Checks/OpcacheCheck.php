<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * OPcache configuration and, when runtime statistics are available, memory, interned strings,
 * key slots, restarts and hit rate.
 *
 * The CLI has its own OPcache (usually disabled by opcache.enable_cli=0) and often its own php.ini,
 * so CLI numbers say nothing about PHP-FPM. Runtime rules only run on a web SAPI snapshot
 * (--web-snapshot) or a CLI with opcache.enable_cli=1, and the evidence always names the source.
 */
final class OpcacheCheck {
	/** PHP rounds opcache.max_accelerated_files up to the first of these primes (zend_accelerator_hash.c). */
	public const PRIMES = array( 223, 463, 983, 1979, 3907, 7963, 16229, 32531, 65407, 130987, 262237, 524521, 1048793 );

	public const MIN_MEMORY_BYTES   = 134217728; // 128 MiB
	public const MIN_INTERNED_MB    = 8;
	public const HIT_RATE_WARN      = 95.0;
	public const HIT_RATE_FAIL      = 80.0;
	/** Hit rate is noise right after a restart; judge it only after this much uptime and traffic. */
	public const MIN_UPTIME_SECONDS = 3600;
	public const MIN_REQUESTS       = 10000;

	/**
	 * @param array{
	 *   source: string,
	 *   loaded: bool,
	 *   enabled: bool|null,
	 *   config: array<string,mixed>,
	 *   status: array<string,mixed>|null,
	 *   php_files: int|null,
	 *   php_files_capped: bool,
	 *   now: int
	 * } $in
	 */
	public static function evaluate( array $in ): Finding {
		$thresholds = array(
			'fail' => 'OPcache off on the web SAPI; oom or hash restarts > 0; cache_full; hit rate < 80% after 1 h uptime',
			'warn' => 'memory_consumption < 128 MiB; PHP files on disk > max_accelerated_files slots; free memory < 5%; wasted >= max_wasted_percentage; keys >= 90% of slots; interned strings >= 95% used; hit rate < 95%',
		);
		$web    = 'web snapshot' === $in['source'];
		$config = $in['config'];

		$evidence = array(
			'source'  => $in['source'],
			'scope'   => null,
			'loaded'  => $in['loaded'],
			'enabled' => $in['enabled'],
		);

		if ( ! $in['loaded'] ) {
			$evidence['scope'] = 'none';
			return $web
				? new Finding( 'opcache', 'OPcache', Finding::FAIL, 'The OPcache extension is not loaded in the web SAPI. Every request compiles every PHP file.', $evidence, $thresholds,
					'Install and enable the opcache extension for the PHP-FPM pool (zend_extension=opcache), then restart PHP-FPM.', Finding::IMPACT_HIGH )
				: new Finding( 'opcache', 'OPcache', Finding::UNAVAILABLE, 'The OPcache extension is not loaded in this CLI, so nothing can be said about the web SAPI.', $evidence, $thresholds,
					self::snapshotHint(), Finding::IMPACT_HIGH );
		}

		$memory   = self::int( $config, 'opcache.memory_consumption' );
		$interned = self::int( $config, 'opcache.interned_strings_buffer' );
		$maxFiles = self::int( $config, 'opcache.max_accelerated_files' );
		$slots    = null === $maxFiles ? null : self::slots( $maxFiles );
		// opcache_get_configuration() reports memory_consumption in bytes; ini_get() in MiB.
		if ( null !== $memory && $memory < 1048576 ) {
			$memory *= 1048576;
		}
		$evidence += array(
			'memory_consumption'        => $memory,
			'interned_strings_buffer_mb' => $interned,
			'max_accelerated_files'     => $maxFiles,
			'key_slots'                 => $slots,
			'php_files_on_disk'         => $in['php_files'],
			'validate_timestamps'       => self::bool( $config, 'opcache.validate_timestamps' ),
			'revalidate_freq'           => self::int( $config, 'opcache.revalidate_freq' ),
			'jit'                       => isset( $config['opcache.jit'] ) ? (string) $config['opcache.jit'] : null,
			'jit_buffer_size'           => isset( $config['opcache.jit_buffer_size'] ) ? (string) $config['opcache.jit_buffer_size'] : null,
		);

		if ( $web && false === $in['enabled'] ) {
			$evidence['scope'] = 'config';
			return new Finding( 'opcache', 'OPcache', Finding::FAIL, 'OPcache is loaded but opcache.enable is off for the web SAPI.', $evidence, $thresholds,
				'Set opcache.enable=1 in the PHP-FPM pool or php.ini and restart PHP-FPM.', Finding::IMPACT_HIGH );
		}

		$status = Finding::OK;
		$notes  = array();

		if ( null !== $memory && $memory < self::MIN_MEMORY_BYTES ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( 'memory_consumption is %s; WordPress sites with a page builder or WooCommerce usually need 128-256 MiB.', Bytes::human( $memory ) );
		}
		if ( null !== $interned && $interned < self::MIN_INTERNED_MB ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( 'interned_strings_buffer is %d MiB (default 8).', $interned );
		}
		if ( null !== $slots && null !== $in['php_files'] && $in['php_files'] > $slots ) {
			$status  = Finding::WARN;
			$notes[] = sprintf( '%s%s PHP files under the WordPress root but only %s key slots (max_accelerated_files %s). Not every file is loaded on every request, but large plugin sets will churn the cache.',
				$in['php_files_capped'] ? 'at least ' : '', number_format( $in['php_files'] ), number_format( $slots ), number_format( (int) $maxFiles ) );
		}
		if ( false === $evidence['validate_timestamps'] ) {
			$notes[] = 'validate_timestamps is off: deploys and plugin updates need an OPcache reset (PHP-FPM reload) to take effect.';
		}

		$stats = $in['status'];
		if ( ! is_array( $stats ) || ( ! $web && false === $in['enabled'] ) ) {
			$evidence['scope'] = 'config';
			$evidence['notes'] = $notes;
			$summary           = $web
				? 'OPcache is enabled but opcache_get_status() returned nothing (opcache.restrict_api may block it). Configuration checked only.'
				: 'Runtime statistics are not visible from the CLI (opcache.enable_cli is off). Configuration from the CLI php.ini checked only; PHP-FPM may use a different php.ini.';
			$summary          .= $notes ? ' ' . implode( ' ', $notes ) : '';
			return new Finding( 'opcache', 'OPcache', $status, $summary, $evidence, $thresholds,
				$web ? 'Check opcache.restrict_api for the pool, then take the snapshot again.' : self::snapshotHint(), Finding::IMPACT_HIGH );
		}

		$evidence['scope'] = 'runtime';
		$mem      = isset( $stats['memory_usage'] ) && is_array( $stats['memory_usage'] ) ? $stats['memory_usage'] : array();
		$used     = self::int( $mem, 'used_memory' );
		$free     = self::int( $mem, 'free_memory' );
		$wasted   = self::int( $mem, 'wasted_memory' );
		$total    = ( null !== $used && null !== $free && null !== $wasted ) ? $used + $free + $wasted : null;
		$wastePct = isset( $mem['current_wasted_percentage'] ) ? (float) $mem['current_wasted_percentage'] : null;
		$maxWaste = 5.0;
		if ( isset( $config['opcache.max_wasted_percentage'] ) ) {
			$maxWaste = (float) $config['opcache.max_wasted_percentage'];
			// opcache_get_configuration() reports max_wasted_percentage as a fraction (0.05); ini_get() as a percent.
			if ( $web ) {
				$maxWaste *= 100;
			}
		}

		$is       = isset( $stats['interned_strings_usage'] ) && is_array( $stats['interned_strings_usage'] ) ? $stats['interned_strings_usage'] : array();
		$isSize   = self::int( $is, 'buffer_size' );
		$isUsed   = self::int( $is, 'used_memory' );
		$st       = isset( $stats['opcache_statistics'] ) && is_array( $stats['opcache_statistics'] ) ? $stats['opcache_statistics'] : array();
		$hits     = self::int( $st, 'hits' ) ?? 0;
		$misses   = self::int( $st, 'misses' ) ?? 0;
		$keys     = self::int( $st, 'num_cached_keys' );
		$maxKeys  = self::int( $st, 'max_cached_keys' );
		$oom      = self::int( $st, 'oom_restarts' ) ?? 0;
		$hashR    = self::int( $st, 'hash_restarts' ) ?? 0;
		$manual   = self::int( $st, 'manual_restarts' ) ?? 0;
		$start    = self::int( $st, 'start_time' );
		$uptime   = null === $start ? null : max( 0, $in['now'] - $start );
		$requests = $hits + $misses;
		$hitRate  = $requests > 0 ? round( 100 * $hits / $requests, 2 ) : null;
		$full     = ! empty( $stats['cache_full'] );

		$evidence += array(
			'memory_used'              => $used,
			'memory_free'              => $free,
			'memory_wasted'            => $wasted,
			'wasted_percent'           => null === $wastePct ? null : round( $wastePct, 2 ),
			'max_wasted_percent'       => $maxWaste,
			'interned_strings_used'    => $isUsed,
			'interned_strings_size'    => $isSize,
			'cached_scripts'           => self::int( $st, 'num_cached_scripts' ),
			'cached_keys'              => $keys,
			'max_cached_keys'          => $maxKeys,
			'hits'                     => $hits,
			'misses'                   => $misses,
			'hit_rate_percent'         => $hitRate,
			'oom_restarts'             => $oom,
			'hash_restarts'            => $hashR,
			'manual_restarts'          => $manual,
			'cache_full'               => $full,
			'uptime_seconds'           => $uptime,
		);

		if ( $oom > 0 ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( '%d out-of-memory restart(s): the cache filled up and was flushed. Raise memory_consumption.', $oom );
		}
		if ( $hashR > 0 ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( '%d hash restart(s): key slots ran out. Raise max_accelerated_files above the PHP file count.', $hashR );
		}
		if ( $full ) {
			$status  = Finding::FAIL;
			$notes[] = 'cache_full is true: new scripts are no longer cached until a restart.';
		}
		if ( null !== $total && $total > 0 && $free / $total < 0.05 ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Only %s of %s OPcache memory is free.', Bytes::human( $free ), Bytes::human( $total ) );
		}
		if ( null !== $wastePct && $wastePct >= $maxWaste ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Wasted memory is %.1f%%, at or above max_wasted_percentage (%.0f%%): OPcache will restart when it next runs out of memory.', $wastePct, $maxWaste );
		}
		if ( null !== $keys && null !== $maxKeys && $maxKeys > 0 && $keys >= 0.9 * $maxKeys ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( '%s of %s key slots used.', number_format( $keys ), number_format( $maxKeys ) );
		}
		if ( null !== $isSize && $isSize > 0 && null !== $isUsed && $isUsed / $isSize >= 0.95 ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Interned strings buffer is %d%% full; strings beyond it are duplicated per process.', (int) round( 100 * $isUsed / $isSize ) );
		}
		$judgeHitRate = null !== $hitRate && $requests >= self::MIN_REQUESTS && ( null === $uptime || $uptime >= self::MIN_UPTIME_SECONDS );
		if ( $judgeHitRate && $hitRate < self::HIT_RATE_FAIL ) {
			$status  = Finding::FAIL;
			$notes[] = sprintf( 'Hit rate %.2f%% after %s of uptime.', $hitRate, null === $uptime ? 'unknown time' : Bytes::duration( $uptime ) );
		} elseif ( $judgeHitRate && $hitRate < self::HIT_RATE_WARN ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Hit rate %.2f%% after %s of uptime.', $hitRate, null === $uptime ? 'unknown time' : Bytes::duration( $uptime ) );
		} elseif ( null !== $hitRate && ! $judgeHitRate ) {
			$notes[] = sprintf( 'Hit rate %.2f%% not judged: needs %s requests and 1 h uptime.', $hitRate, number_format( self::MIN_REQUESTS ) );
		}
		$evidence['notes'] = $notes;

		$head = sprintf( 'OPcache %s: %s used of %s, hit rate %s.', $in['source'],
			null === $used ? '?' : Bytes::human( $used ), null === $total ? '?' : Bytes::human( $total ), null === $hitRate ? 'n/a' : $hitRate . '%' );
		$next = Finding::OK === $status
			? 'No action needed. Re-check after adding plugins; watch oom_restarts and hash_restarts, which should stay at 0.'
			: 'Size the pool from these numbers: memory_consumption above used+wasted with 25% headroom, max_accelerated_files above the PHP file count, interned_strings_buffer 16-32 MiB for large plugin sets. Apply in the PHP-FPM pool ini and reload PHP-FPM, then take a new snapshot after an hour of traffic.';
		return new Finding( 'opcache', 'OPcache', $status, $head . ( $notes ? ' ' . implode( ' ', $notes ) : '' ), $evidence, $thresholds, $next, Finding::IMPACT_HIGH );
	}

	/** First prime >= $n, which is the real number of key slots PHP allocates. */
	public static function slots( int $n ): int {
		foreach ( self::PRIMES as $p ) {
			if ( $p >= $n ) {
				return $p;
			}
		}
		return self::PRIMES[ count( self::PRIMES ) - 1 ];
	}

	private static function snapshotHint(): string {
		return 'Take a snapshot from PHP-FPM itself and pass it in: `SCRIPT_FILENAME=$(wp package path iammehedi1/wp-hosting-doctor)/bin/web-snapshot.php REQUEST_METHOD=GET cgi-fcgi -bind -connect /run/php/php-fpm.sock | sed \'1,/^\r$/d\' > web.json`, then `wp hosting doctor --web-snapshot=web.json`. See README "Web SAPI snapshot".';
	}

	/** @param array<string,mixed> $a */
	private static function int( array $a, string $k ): ?int {
		return isset( $a[ $k ] ) && is_numeric( $a[ $k ] ) ? (int) $a[ $k ] : null;
	}

	/** @param array<string,mixed> $a */
	private static function bool( array $a, string $k ): ?bool {
		if ( ! array_key_exists( $k, $a ) ) {
			return null;
		}
		$v = $a[ $k ];
		return is_bool( $v ) ? $v : in_array( strtolower( (string) $v ), array( '1', 'on', 'yes', 'true' ), true );
	}
}
