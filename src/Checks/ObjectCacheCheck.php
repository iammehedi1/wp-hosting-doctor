<?php
namespace HostingDoctor\Checks;

use HostingDoctor\Finding;

final class ObjectCacheCheck {
	/**
	 * @param bool|null   $inUse         wp_using_ext_object_cache(), null if it could not be called.
	 * @param bool|null   $dropinPresent wp-content/object-cache.php exists.
	 * @param string|null $cacheClass    Class of $wp_object_cache.
	 */
	public static function evaluate( ?bool $inUse, ?bool $dropinPresent, ?string $cacheClass ): Finding {
		$thresholds = array(
			'ok'   => 'an external (persistent) object cache is in use',
			'warn' => 'no persistent cache, or a drop-in exists but is not in use',
		);
		$evidence   = array(
			'external_object_cache' => $inUse,
			'dropin_present'        => $dropinPresent,
			'cache_class'           => $cacheClass,
		);

		if ( null === $inUse ) {
			return new Finding( 'object_cache', 'Persistent object cache', Finding::UNAVAILABLE, 'Could not read object cache state.', $evidence, $thresholds,
				'Run `wp cache type` and check whether wp-content/object-cache.php exists.' );
		}

		if ( $inUse ) {
			return new Finding( 'object_cache', 'Persistent object cache', Finding::OK,
				sprintf( 'Persistent object cache in use (%s).', $cacheClass ?? 'unknown class' ), $evidence, $thresholds,
				'Confirm the cache backend is healthy and not evicting under memory pressure (e.g. `redis-cli info stats` hit rate on the cache host).' );
		}

		if ( $dropinPresent ) {
			return new Finding( 'object_cache', 'Persistent object cache', Finding::WARN,
				'object-cache.php drop-in exists, but WordPress is not using an external cache.', $evidence, $thresholds,
				'The drop-in may be failing to connect and falling back. Check the cache plugin status page and the backend service (`wp cache type`, PHP error log).' );
		}

		return new Finding( 'object_cache', 'Persistent object cache', Finding::WARN,
			'No persistent object cache. Every request rebuilds options and query caches from the database.', $evidence, $thresholds,
			'Acceptable on low-traffic sites. For busy or logged-in traffic, ask the host whether Redis or Memcached is available, then install a matching object-cache drop-in.' );
	}
}
