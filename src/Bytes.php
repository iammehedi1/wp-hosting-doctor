<?php
namespace HostingDoctor;

final class Bytes {
	/**
	 * Parses PHP shorthand ("128M", "1G", "-1"). Returns -1 for unlimited, null when unparsable.
	 * Mirrors wp_convert_hr_to_bytes() for K/M/G suffixes.
	 */
	public static function parse( ?string $value ): ?int {
		if ( null === $value ) {
			return null;
		}
		$value = strtolower( trim( $value ) );
		if ( '-1' === $value ) {
			return -1;
		}
		if ( ! preg_match( '/^(\d+)\s*([kmg]?)b?$/', $value, $m ) ) {
			return null;
		}
		$mult = array( 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, '' => 1 );
		$n    = (int) $m[1];
		if ( $n > intdiv( PHP_INT_MAX, $mult[ $m[2] ] ) ) {
			return PHP_INT_MAX;
		}
		return $n * $mult[ $m[2] ];
	}

	public static function human( int $bytes ): string {
		if ( $bytes < 0 ) {
			return 'unlimited';
		}
		if ( $bytes >= 1024 * 1024 * 1024 ) {
			return sprintf( '%.1f GiB', $bytes / 1073741824 );
		}
		if ( $bytes >= 1024 * 1024 ) {
			return sprintf( '%.1f MiB', $bytes / 1048576 );
		}
		if ( $bytes >= 1024 ) {
			return sprintf( '%.1f KiB', $bytes / 1024 );
		}
		return $bytes . ' B';
	}

	public static function duration( int $seconds ): string {
		if ( $seconds >= 86400 ) {
			return sprintf( '%dd %dh', intdiv( $seconds, 86400 ), intdiv( $seconds % 86400, 3600 ) );
		}
		if ( $seconds >= 3600 ) {
			return sprintf( '%dh %dm', intdiv( $seconds, 3600 ), intdiv( $seconds % 3600, 60 ) );
		}
		if ( $seconds >= 60 ) {
			return sprintf( '%dm %ds', intdiv( $seconds, 60 ), $seconds % 60 );
		}
		return $seconds . 's';
	}
}
