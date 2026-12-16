<?php
namespace HostingDoctor\Probe;

/**
 * Read-only query helpers. Errors are suppressed and turned into null, so a missing table or a
 * denied information_schema read becomes an "unavailable" finding instead of output noise.
 */
final class Db {
	/**
	 * @param array<int,scalar> $args
	 * @return list<array<string,mixed>>|null
	 */
	public static function rows( string $sql, array $args = array() ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return null;
		}
		$prev = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( $args ? $wpdb->prepare( $sql, $args ) : $sql, ARRAY_A );
		$err  = $wpdb->last_error;
		$wpdb->suppress_errors( $prev );
		return ( '' !== $err || ! is_array( $rows ) ) ? null : array_values( $rows );
	}

	/**
	 * @param array<int,scalar> $args
	 * @return array<string,mixed>|null
	 */
	public static function row( string $sql, array $args = array() ): ?array {
		$rows = self::rows( $sql, $args );
		return null === $rows ? null : ( $rows[0] ?? array() );
	}

	/** "Y-m-d H:i:s" in UTC, the format of Action Scheduler and core *_gmt columns. */
	public static function gmt( int $ts ): string {
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/** Seconds since a *_gmt column value; null for empty or zero dates. */
	public static function ageOf( ?string $gmt, int $now ): ?int {
		if ( null === $gmt || '' === $gmt || 0 === strpos( $gmt, '0000' ) ) {
			return null;
		}
		$ts = strtotime( $gmt . ' UTC' );
		return false === $ts ? null : max( 0, $now - $ts );
	}

	/**
	 * Table sizes from information_schema (estimates for InnoDB rows).
	 *
	 * @param list<string> $names Full table names.
	 * @return list<array{table:string,rows:int,bytes:int}>|null
	 */
	public static function tableSizes( array $names ): ?array {
		if ( ! $names ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $names ), '%s' ) );
		$rows = self::rows( "SELECT TABLE_NAME AS t, COALESCE(TABLE_ROWS, 0) AS r, COALESCE(DATA_LENGTH, 0) + COALESCE(INDEX_LENGTH, 0) AS b FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ($in)", $names );
		if ( null === $rows ) {
			return null;
		}
		return array_map( static function ( $r ) {
			return array( 'table' => (string) $r['t'], 'rows' => (int) $r['r'], 'bytes' => (int) $r['b'] );
		}, $rows );
	}
}
