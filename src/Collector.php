<?php
namespace HostingDoctor;

use HostingDoctor\Checks\ActionSchedulerChecks;
use HostingDoctor\Checks\AutoloadCheck;
use HostingDoctor\Checks\CronCheck;
use HostingDoctor\Checks\CronRunnerCheck;
use HostingDoctor\Checks\DebugCheck;
use HostingDoctor\Checks\MemoryCheck;
use HostingDoctor\Checks\ObjectCacheCheck;
use HostingDoctor\Checks\OpcacheCheck;
use HostingDoctor\Checks\PhpVersionCheck;
use HostingDoctor\Checks\SiteUrlCheck;
use HostingDoctor\Checks\TableHealthCheck;
use HostingDoctor\Checks\TransientsCheck;
use HostingDoctor\Probe\ActionSchedulerProbe;
use HostingDoctor\Probe\Db;
use HostingDoctor\Probe\SystemCron;

/**
 * The only WordPress-aware code: reads evidence from a booted WordPress and hands plain values to
 * the pure check classes. SELECTs, getters, file stats and header reads only: no writes, and no
 * option values, cron or action arguments, or log messages are selected.
 */
final class Collector {
	/** id => group, in report order. */
	public const CHECKS = array(
		'php_version'        => 'php',
		'memory_limits'      => 'php',
		'opcache'            => 'php',
		'autoload_size'      => 'database',
		'expired_transients' => 'database',
		'table_health'       => 'database',
		'object_cache'       => 'cache',
		'cron_overdue'       => 'cron',
		'cron_runner'        => 'cron',
		'debug_display'      => 'config',
		'site_urls'          => 'config',
		'as_past_due'        => 'action_scheduler',
		'as_stale_claims'    => 'action_scheduler',
		'as_failures'        => 'action_scheduler',
		'as_storms'          => 'action_scheduler',
		'as_retention'       => 'action_scheduler',
		'as_runner'          => 'action_scheduler',
	);

	/** Stop counting PHP files after this many, or after this many seconds. */
	private const FILE_SCAN_CAP     = 300000;
	private const FILE_SCAN_SECONDS = 10.0;

	/** @var WebSnapshot|null */
	private $web;
	/** @var int */
	private $now;
	/** @var array<string,mixed>|null */
	private $autoloadTotals;
	/** @var array<string,array{name:string,active:bool,version:string}>|null */
	private $plugins;

	public function __construct( ?WebSnapshot $web = null, ?int $now = null ) {
		$this->web = $web;
		$this->now = $now ?? time();
	}

	/**
	 * Expands ids and group names into check ids in report order.
	 *
	 * @param list<string> $selectors Empty means all.
	 * @return list<string>
	 * @throws \InvalidArgumentException On an unknown id or group.
	 */
	public static function select( array $selectors ): array {
		if ( ! $selectors ) {
			return array_keys( self::CHECKS );
		}
		$want = array();
		foreach ( $selectors as $s ) {
			$s = strtolower( trim( $s ) );
			if ( isset( self::CHECKS[ $s ] ) ) {
				$want[ $s ] = true;
			} elseif ( in_array( $s, self::CHECKS, true ) ) {
				foreach ( array_keys( self::CHECKS, $s, true ) as $id ) {
					$want[ $id ] = true;
				}
			} elseif ( '' !== $s ) {
				throw new \InvalidArgumentException( sprintf( 'Unknown check "%s". Checks: %s. Groups: %s.', $s, implode( ', ', array_keys( self::CHECKS ) ), implode( ', ', array_unique( self::CHECKS ) ) ) );
			}
		}
		if ( ! $want ) {
			throw new \InvalidArgumentException( 'No checks selected. Provide check ids or group names, or omit --check to run every check.' );
		}
		return array_values( array_filter( array_keys( self::CHECKS ), static function ( $id ) use ( $want ) {
			return isset( $want[ $id ] );
		} ) );
	}

	/**
	 * @param list<string> $ids From select().
	 * @return list<Finding>
	 */
	public function run( array $ids ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( 0 === strpos( $id, 'as_' ) ) {
				$as    = ActionSchedulerProbe::collect( $this->now );
				$out[] = ActionSchedulerChecks::{self::AS_METHODS[ $id ]}( $as );
				continue;
			}
			$method = lcfirst( str_replace( '_', '', ucwords( $id, '_' ) ) );
			$out[]  = $this->{$method}();
		}
		return $out;
	}

	private const AS_METHODS = array(
		'as_past_due'     => 'pastDue',
		'as_stale_claims' => 'staleClaims',
		'as_failures'     => 'failures',
		'as_storms'       => 'storms',
		'as_retention'    => 'retention',
		'as_runner'       => 'runner',
	);

	/** @return array<string,mixed> */
	public function environment(): array {
		global $wpdb, $wp_version;
		$as = class_exists( 'ActionScheduler_Versions' ) ? (string) \ActionScheduler_Versions::instance()->latest_version() : null;
		return array(
			'wordpress'        => isset( $wp_version ) ? (string) $wp_version : null,
			'php_cli'          => PHP_VERSION,
			'php_web'          => null === $this->web ? null : $this->web->phpVersion,
			'database'         => isset( $wpdb ) && $wpdb instanceof \wpdb ? (string) $wpdb->db_server_info() : null,
			'multisite'        => function_exists( 'is_multisite' ) ? is_multisite() : null,
			'action_scheduler' => $as,
			'wp_cli'           => defined( 'WP_CLI_VERSION' ) ? WP_CLI_VERSION : null,
		);
	}

	private function phpVersion(): Finding {
		return PhpVersionCheck::evaluate( PHP_VERSION, null === $this->web ? null : $this->web->phpVersion, gmdate( 'Y-m-d', $this->now ) );
	}

	private function memoryLimits(): Finding {
		$php  = null === $this->web ? ( ini_get( 'memory_limit' ) ?: null ) : $this->web->memoryLimit;
		$sapi = null === $this->web ? PHP_SAPI : $this->web->sapi . ' (web snapshot)';
		return MemoryCheck::evaluate(
			$php,
			defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : null,
			defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : null,
			$sapi
		);
	}

	private function opcache(): Finding {
		list( $files, $capped ) = $this->countPhpFiles();
		if ( null !== $this->web ) {
			$cfg = $this->web->opcacheConfig;
			return OpcacheCheck::evaluate( array(
				'source'           => 'web snapshot',
				'loaded'           => $this->web->opcacheLoaded,
				'enabled'          => array_key_exists( 'opcache.enable', $cfg ) ? (bool) $cfg['opcache.enable'] : null,
				'config'           => $cfg,
				'status'           => $this->web->opcacheStatus,
				'php_files'        => $files,
				'php_files_capped' => $capped,
				'now'              => $this->now,
			) );
		}
		$loaded = extension_loaded( 'Zend OPcache' );
		$config = array();
		foreach ( array( 'opcache.enable', 'opcache.enable_cli', 'opcache.memory_consumption', 'opcache.interned_strings_buffer', 'opcache.max_accelerated_files', 'opcache.validate_timestamps', 'opcache.revalidate_freq', 'opcache.max_wasted_percentage', 'opcache.jit', 'opcache.jit_buffer_size' ) as $k ) {
			$v = ini_get( $k );
			if ( false !== $v ) {
				$config[ $k ] = $v;
			}
		}
		$enabledCli = $loaded ? (bool) ini_get( 'opcache.enable_cli' ) : null;
		$status     = $loaded && $enabledCli && function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return OpcacheCheck::evaluate( array(
			'source'           => 'cli',
			'loaded'           => $loaded,
			'enabled'          => $enabledCli,
			'config'           => $config,
			'status'           => is_array( $status ) ? $status : null,
			'php_files'        => $files,
			'php_files_capped' => $capped,
			'now'              => $this->now,
		) );
	}

	/** @return array{0:int|null,1:bool} */
	private function countPhpFiles(): array {
		if ( ! defined( 'ABSPATH' ) ) {
			return array( null, false );
		}
		$roots = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) && 0 !== strpos( wp_normalize_path( WP_CONTENT_DIR ), wp_normalize_path( ABSPATH ) ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		$n     = 0;
		$start = microtime( true );
		foreach ( $roots as $root ) {
			try {
				$it = new \RecursiveIteratorIterator(
					new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
					\RecursiveIteratorIterator::LEAVES_ONLY,
					\RecursiveIteratorIterator::CATCH_GET_CHILD
				);
				foreach ( $it as $file ) {
					if ( 'php' === strtolower( $file->getExtension() ) ) {
						++$n;
					}
					if ( $n >= self::FILE_SCAN_CAP || ( 0 === $n % 2000 && microtime( true ) - $start > self::FILE_SCAN_SECONDS ) ) {
						return array( $n, true );
					}
				}
			} catch ( \Throwable $e ) {
				return array( $n > 0 ? $n : null, $n > 0 );
			}
		}
		return array( $n, false );
	}

	/** @return array<string,array{name:string,active:bool,version:string}> */
	private function plugins(): array {
		if ( null !== $this->plugins ) {
			return $this->plugins;
		}
		$this->plugins = array();
		if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			return $this->plugins;
		}
		$active = array_merge( (array) get_option( 'active_plugins', array() ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		foreach ( get_plugins() as $file => $data ) {
			$slug                   = false === strpos( $file, '/' ) ? basename( $file, '.php' ) : dirname( $file );
			$this->plugins[ $slug ] = array(
				'name'    => (string) ( $data['Name'] ?? $slug ),
				'active'  => in_array( $file, $active, true ),
				'version' => (string) ( $data['Version'] ?? '' ),
			);
		}
		return $this->plugins;
	}

	private function attribution(): Attribution {
		return new Attribution( $this->plugins() );
	}

	/** @return list<string> */
	private static function autoloadValues(): array {
		// WordPress 6.6+ stores 'on', 'auto-on', 'auto' as well as legacy 'yes'.
		return function_exists( 'wp_autoload_values_to_autoload' ) ? array_values( wp_autoload_values_to_autoload() ) : array( 'yes' );
	}

	private function autoloadSize(): Finding {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return AutoloadCheck::evaluate( null, null );
		}
		$values = self::autoloadValues();
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$totals = Db::row( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in)", $values );
		$rows   = Db::rows( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC LIMIT 50000", $values );
		if ( null === $totals || null === $rows ) {
			return AutoloadCheck::evaluate( null, null );
		}
		$this->autoloadTotals = $totals;

		$attr    = $this->attribution();
		$largest = array();
		$owners  = array();
		foreach ( $rows as $i => $r ) {
			$o   = $attr->owner( (string) $r['option_name'], $wpdb->prefix );
			$key = $o['owner'];
			if ( ! isset( $owners[ $key ] ) ) {
				$owners[ $key ] = array( 'owner' => $key, 'options' => 0, 'bytes' => 0, 'installed' => $o['installed'] );
			}
			++$owners[ $key ]['options'];
			$owners[ $key ]['bytes'] += (int) $r['bytes'];
			if ( $i < 10 ) {
				$largest[] = array( 'option_name' => (string) $r['option_name'], 'bytes' => (int) $r['bytes'], 'owner' => $o['owner'], 'matched_by' => $o['source'] );
			}
		}
		usort( $owners, static function ( $a, $b ) {
			return $b['bytes'] <=> $a['bytes'];
		} );
		return AutoloadCheck::evaluate( (int) $totals['bytes'], (int) $totals['n'], $largest, array_slice( $owners, 0, 8 ) );
	}

	private function expiredTransients(): Finding {
		global $wpdb;
		$ext = function_exists( 'wp_using_ext_object_cache' ) ? (bool) wp_using_ext_object_cache() : null;
		if ( ! isset( $wpdb ) ) {
			return TransientsCheck::evaluate( null, $ext );
		}
		$values = self::autoloadValues();
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );
		$o      = $wpdb->options;
		// The timeout row's value is compared in SQL and never returned.
		$expiredSql = "SELECT v.option_name, LENGTH(v.option_value) AS bytes, v.autoload IN ($in) AS al FROM $o t JOIN $o v ON v.option_name = CONCAT(%s, SUBSTRING(t.option_name, %d))
			WHERE t.option_name LIKE %s AND CAST(t.option_value AS UNSIGNED) < %d";
		$expired    = array();
		foreach ( array( array( '_transient_', 20, '\_transient\_timeout\_%' ), array( '_site_transient_', 25, '\_site\_transient\_timeout\_%' ) ) as $k ) {
			$rows = Db::rows( $expiredSql, array_merge( $values, array( $k[0], $k[1], $k[2], $this->now ) ) );
			if ( null === $rows ) {
				return TransientsCheck::evaluate( null, $ext );
			}
			$expired = array_merge( $expired, $rows );
		}
		$total = Db::row( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS b FROM $o WHERE option_name LIKE %s OR option_name LIKE %s", array( '\_transient\_%', '\_site\_transient\_%' ) );
		if ( null === $total ) {
			return TransientsCheck::evaluate( null, $ext );
		}
		$stems = array();
		$bytes = 0;
		$al    = 0;
		foreach ( $expired as $r ) {
			$bytes += (int) $r['bytes'];
			$al    += (int) $r['al'];
			$s      = TransientsCheck::stem( (string) $r['option_name'] );
			if ( ! isset( $stems[ $s ] ) ) {
				$stems[ $s ] = array( 'prefix' => $s, 'count' => 0, 'bytes' => 0 );
			}
			++$stems[ $s ]['count'];
			$stems[ $s ]['bytes'] += (int) $r['bytes'];
		}
		usort( $stems, static function ( $a, $b ) {
			return $b['bytes'] <=> $a['bytes'];
		} );
		return TransientsCheck::evaluate( array(
			'expired'            => count( $expired ),
			'expired_bytes'      => $bytes,
			'expired_autoloaded' => $al,
			'total'              => (int) $total['n'],
			'total_bytes'        => (int) $total['b'],
			'top_prefixes'       => array_slice( $stems, 0, 5 ),
		), $ext );
	}

	private function tableHealth(): Finding {
		global $wpdb;
		$rows = isset( $wpdb ) ? Db::rows( "SELECT TABLE_NAME AS name, ENGINE AS engine, COALESCE(TABLE_ROWS, 0) AS r, COALESCE(DATA_LENGTH, 0) AS d, COALESCE(INDEX_LENGTH, 0) AS i, COALESCE(DATA_FREE, 0) AS f, TABLE_COLLATION AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'" ) : null;
		if ( null === $rows ) {
			return TableHealthCheck::evaluate( null, '' );
		}
		$prefix = (string) $wpdb->base_prefix;
		$attr   = $this->attribution();
		$tables = array();
		foreach ( $rows as $r ) {
			$name  = (string) $r['name'];
			$short = (string) preg_replace( '/^\d+_/', '', substr( $name, strlen( $prefix ) ) );
			$owner = in_array( $short, TableHealthCheck::CORE, true ) || in_array( $short, array( 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log' ), true )
				? array( 'owner' => 'WordPress core' ) : $attr->owner( $short );
			$tables[] = array(
				'name'      => $name,
				'engine'    => null === $r['engine'] ? null : (string) $r['engine'],
				'rows'      => (int) $r['r'],
				'data'      => (int) $r['d'],
				'index'     => (int) $r['i'],
				'free'      => (int) $r['f'],
				'collation' => null === $r['c'] ? null : (string) $r['c'],
				'owner'     => $owner['owner'],
			);
		}
		return TableHealthCheck::evaluate( $tables, $prefix );
	}

	private function objectCache(): Finding {
		$inUse  = function_exists( 'wp_using_ext_object_cache' ) ? (bool) wp_using_ext_object_cache() : null;
		$path   = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/object-cache.php' : null;
		$dropin = null === $path ? null : file_exists( $path );
		$header = null;
		if ( $dropin && function_exists( 'get_file_data' ) ) {
			$h      = get_file_data( (string) $path, array( 'name' => 'Plugin Name', 'version' => 'Version' ) );
			$header = array( 'name' => (string) $h['name'], 'version' => (string) $h['version'] );
		}
		$cache     = $GLOBALS['wp_object_cache'] ?? null;
		$connected = null;
		$backend   = null;
		// Redis Object Cache exposes its connection state; both calls read memory only.
		if ( is_object( $cache ) && method_exists( $cache, 'redis_status' ) ) {
			$connected = (bool) $cache->redis_status();
			$backend   = method_exists( $cache, 'redis_version' ) && $connected ? 'Redis ' . (string) $cache->redis_version() : null;
		}
		$plugin   = null;
		$provider = ObjectCacheCheck::provider( $header['name'] ?? '' );
		if ( null !== $provider ) {
			foreach ( ObjectCacheCheck::PROVIDERS as $p ) {
				if ( $p[0] === $provider && '' !== $p[1] && isset( $this->plugins()[ $p[1] ] ) ) {
					$info   = $this->plugins()[ $p[1] ];
					$plugin = array( 'name' => $info['name'], 'version' => $info['version'], 'active' => $info['active'] );
				}
			}
		}
		if ( null === $this->autoloadTotals && 'memcached' === $provider ) {
			$this->autoloadSize();
		}
		return ObjectCacheCheck::evaluate( array(
			'in_use'          => $inUse,
			'dropin'          => $dropin,
			'class'           => is_object( $cache ) ? get_class( $cache ) : null,
			'header'          => $header,
			'plugin'          => $plugin,
			'connected'       => $connected,
			'backend_version' => $backend,
			'autoload_bytes'  => null === $this->autoloadTotals ? null : (int) $this->autoloadTotals['bytes'],
			'key_salt'        => $inUse ? ( defined( 'WP_CACHE_KEY_SALT' ) || defined( 'WP_REDIS_PREFIX' ) ) : null,
		) );
	}

	/** @return list<array{hook:string,timestamp:int,interval:int|null,sig:string}>|null */
	private function cronEvents(): ?array {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : null;
		if ( ! is_array( $crons ) ) {
			return null;
		}
		$events = array();
		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $instances ) {
				foreach ( (array) $instances as $sig => $event ) {
					// The instance key is WordPress's own md5(serialize(args)); the args themselves are dropped.
					$events[] = array(
						'hook'      => (string) $hook,
						'timestamp' => (int) $timestamp,
						'interval'  => is_array( $event ) && ! empty( $event['interval'] ) ? (int) $event['interval'] : null,
						'sig'       => (string) $sig,
					);
				}
			}
		}
		return $events;
	}

	private function cronOverdue(): Finding {
		$disable   = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$alternate = defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON;
		$events    = $this->cronEvents();
		$bytes     = null;
		if ( null !== $events ) {
			$raw   = Db::row( 'SELECT LENGTH(option_value) AS b FROM ' . $GLOBALS['wpdb']->options . " WHERE option_name = 'cron'" );
			$bytes = isset( $raw['b'] ) ? (int) $raw['b'] : null;
		}
		return CronCheck::evaluate( $events, $this->now, $disable, $alternate, $bytes );
	}

	private function cronRunner(): Finding {
		$events = $this->cronEvents();
		$lag    = null;
		foreach ( (array) $events as $e ) {
			if ( null !== $e['interval'] && $e['interval'] <= 86400 ) {
				$lag = max( (int) $lag, $this->now - $e['timestamp'] );
			}
		}
		return CronRunnerCheck::evaluate(
			defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON,
			null === $lag ? null : max( 0, $lag ),
			SystemCron::scan()
		);
	}

	private function debugDisplay(): Finding {
		$log     = defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false;
		$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : null;
		$path    = is_string( $log ) && '' !== $log && ! in_array( strtolower( $log ), array( 'true', 'false', '1', '0' ), true )
			? $log : ( null === $content ? null : $content . '/debug.log' );
		$exists  = null !== $path && is_file( $path );
		$root    = defined( 'ABSPATH' ) ? wp_normalize_path( ABSPATH ) : null;
		return DebugCheck::evaluate( array(
			'environment'        => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
			'environment_source' => defined( 'WP_ENVIRONMENT_TYPE' ) ? 'WP_ENVIRONMENT_TYPE constant' : ( false !== getenv( 'WP_ENVIRONMENT_TYPE' ) ? 'environment variable' : 'default' ),
			'WP_DEBUG'           => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'WP_DEBUG_DISPLAY'   => defined( 'WP_DEBUG_DISPLAY' ) ? ( null === WP_DEBUG_DISPLAY ? null : (bool) WP_DEBUG_DISPLAY ) : null,
			'WP_DEBUG_LOG'       => is_bool( $log ) ? $log : (string) $log,
			'SCRIPT_DEBUG'       => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
			'SAVEQUERIES'        => defined( 'SAVEQUERIES' ) && SAVEQUERIES,
			'log_path'           => $exists ? $path : null,
			'log_bytes'          => $exists ? (int) filesize( (string) $path ) : null,
			'log_in_webroot'     => $exists && null !== $root ? 0 === strpos( wp_normalize_path( (string) realpath( (string) $path ) ), rtrim( wp_normalize_path( (string) realpath( $root ) ), '/' ) . '/' ) : null,
		) );
	}

	private function siteUrls(): Finding {
		global $wpdb;
		// Raw rows, because get_option('home') is filtered by the WP_HOME constant.
		$rows = isset( $wpdb ) ? Db::rows( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ('home', 'siteurl')" ) : null;
		$opt  = array();
		foreach ( (array) $rows as $r ) {
			$opt[ $r['option_name'] ] = (string) $r['option_value'];
		}
		$errors = function_exists( 'get_option' ) ? get_option( 'https_detection_errors', array() ) : array();
		return SiteUrlCheck::evaluate( array(
			'home_option'            => $opt['home'] ?? null,
			'siteurl_option'         => $opt['siteurl'] ?? null,
			'WP_HOME'                => defined( 'WP_HOME' ) ? (string) WP_HOME : null,
			'WP_SITEURL'             => defined( 'WP_SITEURL' ) ? (string) WP_SITEURL : null,
			'FORCE_SSL_ADMIN'        => defined( 'FORCE_SSL_ADMIN' ) && FORCE_SSL_ADMIN,
			'https_detection_errors' => is_array( $errors ) ? array_map( 'strval', array_keys( $errors ) ) : array(),
			'environment'            => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
		) );
	}
}
