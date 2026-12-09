<?php
namespace HostingDoctor;

use HostingDoctor\Checks\AutoloadCheck;
use HostingDoctor\Checks\CronCheck;
use HostingDoctor\Checks\MemoryCheck;
use HostingDoctor\Checks\ObjectCacheCheck;

/**
 * Reads evidence from a booted WordPress. SELECTs and getters only: no writes, no option values selected.
 */
final class Collector {
	/** @return list<Finding> */
	public function run(): array {
		return array( $this->autoload(), $this->objectCache(), $this->cron(), $this->memory() );
	}

	private function autoload(): Finding {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return AutoloadCheck::evaluate( null, null );
		}
		// WordPress 6.6+ stores 'on', 'auto-on', 'auto' as well as legacy 'yes'.
		$values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
		$in     = implode( ',', array_fill( 0, count( $values ), '%s' ) );

		$totals = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in)", $values ), ARRAY_A );
		if ( ! is_array( $totals ) || '' !== $wpdb->last_error ) {
			return AutoloadCheck::evaluate( null, null );
		}
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC LIMIT 5", $values ), ARRAY_A );
		$largest = array();
		foreach ( (array) $rows as $row ) {
			$largest[ $row['option_name'] ] = (int) $row['bytes'];
		}
		return AutoloadCheck::evaluate( (int) $totals['bytes'], (int) $totals['n'], $largest );
	}

	private function objectCache(): Finding {
		$inUse  = function_exists( 'wp_using_ext_object_cache' ) ? (bool) wp_using_ext_object_cache() : null;
		$dropin = defined( 'WP_CONTENT_DIR' ) ? file_exists( WP_CONTENT_DIR . '/object-cache.php' ) : null;
		$class  = isset( $GLOBALS['wp_object_cache'] ) && is_object( $GLOBALS['wp_object_cache'] ) ? get_class( $GLOBALS['wp_object_cache'] ) : null;
		return ObjectCacheCheck::evaluate( $inUse, $dropin, $class );
	}

	private function cron(): Finding {
		$disable   = defined( 'DISABLE_WP_CRON' ) ? (bool) DISABLE_WP_CRON : false;
		$alternate = defined( 'ALTERNATE_WP_CRON' ) ? (bool) ALTERNATE_WP_CRON : false;
		$crons     = function_exists( '_get_cron_array' ) ? _get_cron_array() : null;
		if ( ! is_array( $crons ) ) {
			return CronCheck::evaluate( null, time(), $disable, $alternate );
		}
		$events = array();
		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_numeric( $timestamp ) || ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( $hooks as $hook => $instances ) {
				// Args are deliberately dropped: they can contain user data.
				foreach ( (array) $instances as $unused ) {
					$events[] = array( 'hook' => (string) $hook, 'timestamp' => (int) $timestamp );
				}
			}
		}
		return CronCheck::evaluate( $events, time(), $disable, $alternate );
	}

	private function memory(): Finding {
		$php = ini_get( 'memory_limit' );
		return MemoryCheck::evaluate(
			false === $php ? null : $php,
			defined( 'WP_MEMORY_LIMIT' ) ? (string) WP_MEMORY_LIMIT : null,
			defined( 'WP_MAX_MEMORY_LIMIT' ) ? (string) WP_MAX_MEMORY_LIMIT : null,
			PHP_SAPI
		);
	}
}
