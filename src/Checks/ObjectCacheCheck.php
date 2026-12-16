<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Bytes;
use HostingDoctor\Finding;

/**
 * Persistent object cache state and drop-in health. Probes only read state (no test key is written).
 */
final class ObjectCacheCheck {
	/** Memcached's default item size limit. alloptions larger than this cannot be cached as one key. */
	public const MEMCACHED_ITEM_LIMIT = 1048576;

	/**
	 * Recognised drop-ins: header "Plugin Name" substring => [provider id, plugin directory that ships it].
	 */
	public const PROVIDERS = array(
		'Redis Object Cache' => array( 'redis-cache', 'redis-cache' ),
		'Object Cache Pro'   => array( 'object-cache-pro', 'object-cache-pro' ),
		'LiteSpeed'          => array( 'litespeed', 'litespeed-cache' ),
		'W3 Total Cache'     => array( 'w3tc', 'w3-total-cache' ),
		'Docket Cache'       => array( 'docket-cache', 'docket-cache' ),
		'SQLite Object Cache' => array( 'sqlite-object-cache', 'sqlite-object-cache' ),
		'Memcached'          => array( 'memcached', '' ),
		'APCu'               => array( 'apcu', '' ),
		'WP Redis'           => array( 'wp-redis', 'wp-redis' ),
	);

	/**
	 * @param array{
	 *   in_use: bool|null,
	 *   dropin: bool|null,
	 *   class: string|null,
	 *   header: array{name:string,version:string}|null,
	 *   plugin: array{name:string,version:string,active:bool}|null,
	 *   connected: bool|null,
	 *   backend_version: string|null,
	 *   autoload_bytes: int|null,
	 *   key_salt: bool|null
	 * } $in
	 */
	public static function evaluate( array $in ): Finding {
		$thresholds = array(
			'ok'   => 'an external object cache is in use and its backend reports connected (when the drop-in exposes that)',
			'warn' => 'no persistent cache; drop-in present but unused; drop-in version differs from its plugin; drop-in without its plugin; Memcached with alloptions > 1 MiB',
			'fail' => 'drop-in loaded but its backend reports not connected',
		);
		$provider = self::provider( $in['header']['name'] ?? '' );
		$evidence = array(
			'external_object_cache' => $in['in_use'],
			'dropin_present'        => $in['dropin'],
			'dropin_name'           => $in['header']['name'] ?? null,
			'dropin_version'        => $in['header']['version'] ?? null,
			'provider'              => $provider,
			'provider_plugin'       => null === $in['plugin'] ? null : $in['plugin']['name'] . ' ' . $in['plugin']['version'] . ( $in['plugin']['active'] ? '' : ' (inactive)' ),
			'cache_class'           => $in['class'],
			'backend_connected'     => $in['connected'],
			'backend_version'       => $in['backend_version'],
			'key_salt_defined'      => $in['key_salt'],
			'notes'                 => array(),
		);

		if ( null === $in['in_use'] ) {
			return new Finding( 'object_cache', 'Persistent object cache', Finding::UNAVAILABLE, 'Could not read object cache state.', $evidence, $thresholds,
				'Run `wp cache type` and check whether wp-content/object-cache.php exists.' );
		}

		if ( ! $in['in_use'] ) {
			if ( $in['dropin'] ) {
				return new Finding( 'object_cache', 'Persistent object cache', Finding::WARN,
					sprintf( 'object-cache.php (%s) exists, but WordPress is not using an external cache.', $evidence['dropin_name'] ?? 'unknown drop-in' ), $evidence, $thresholds,
					'The drop-in may be failing to connect and falling back, or be disabled by a constant (e.g. WP_REDIS_DISABLED). Check the cache plugin status page, `wp cache type`, and the PHP error log.' );
			}
			return new Finding( 'object_cache', 'Persistent object cache', Finding::WARN,
				'No persistent object cache. Every request rebuilds options and query caches from the database.', $evidence, $thresholds,
				'Acceptable on low-traffic sites. For busy, logged-in or WooCommerce traffic, ask the host whether Redis or Memcached is available, then install a matching object-cache drop-in.' );
		}

		$status = Finding::OK;
		$notes  = array();
		if ( false === $in['connected'] ) {
			$status  = Finding::FAIL;
			$notes[] = 'The drop-in reports its backend as not connected: requests fall back to a per-request memory cache while still paying the connection attempt.';
		}
		if ( null !== $in['plugin'] && null !== $in['header'] && '' !== $in['header']['version'] && '' !== $in['plugin']['version']
			&& $in['header']['version'] !== $in['plugin']['version'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Drop-in version %s differs from the installed plugin %s: the plugin was updated but the drop-in was not refreshed.', $in['header']['version'], $in['plugin']['version'] );
		}
		$key = self::providerKey( $in['header']['name'] ?? '' );
		$dir = null === $key ? '' : self::PROVIDERS[ $key ][1];
		if ( '' !== $dir && null === $in['plugin'] ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'The %s drop-in is present but its plugin is not installed, so nothing will update it.', (string) $evidence['dropin_name'] );
		}
		if ( 'memcached' === $provider && null !== $in['autoload_bytes'] && $in['autoload_bytes'] > self::MEMCACHED_ITEM_LIMIT ) {
			$status  = Finding::worse( $status, Finding::WARN );
			$notes[] = sprintf( 'Autoloaded options total %s, above Memcached\'s default 1 MiB item size: alloptions cannot be stored and is read from the database on every request.', Bytes::human( $in['autoload_bytes'] ) );
		}
		if ( false === $in['key_salt'] ) {
			$notes[] = 'WP_CACHE_KEY_SALT is not defined. Harmless on a dedicated cache; on a Redis or Memcached instance shared by several sites, keys can collide.';
		}
		$evidence['notes'] = $notes;

		$summary = sprintf( 'Persistent object cache in use (%s%s).', $evidence['dropin_name'] ?? ( $in['class'] ?? 'unknown' ),
			null === $in['connected'] ? ', connection not probed' : ( $in['connected'] ? ', backend connected' : ', backend NOT connected' ) );
		if ( null !== $in['backend_version'] ) {
			$summary = substr( $summary, 0, -2 ) . ', server ' . $in['backend_version'] . ').';
		}
		$summary .= $notes ? ' ' . implode( ' ', $notes ) : '';

		$next = Finding::OK === $status
			? 'Confirm the backend is not evicting under memory pressure: `redis-cli info stats | grep -E "keyspace_(hits|misses)|evicted_keys"` (or `echo stats | nc 127.0.0.1 11211` for Memcached) on the cache host.'
			: 'Open the cache plugin status page (e.g. `wp redis status` for Redis Object Cache), refresh the drop-in from the plugin (`wp redis update-dropin`), and check the backend service and its maxmemory policy.';

		return new Finding( 'object_cache', 'Persistent object cache', $status, $summary, $evidence, $thresholds, $next );
	}

	public static function provider( string $headerName ): ?string {
		$key = self::providerKey( $headerName );
		return null === $key ? null : self::PROVIDERS[ $key ][0];
	}

	private static function providerKey( string $headerName ): ?string {
		foreach ( self::PROVIDERS as $needle => $unused ) {
			if ( '' !== $headerName && false !== stripos( $headerName, $needle ) ) {
				return $needle;
			}
		}
		return null;
	}
}
