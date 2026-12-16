<?php
namespace HostingDoctor\Probe;

/**
 * Looks for scheduler entries that run WordPress cron, in places the current user can read.
 * Only the source and the kind of match are returned: crontab lines can hold tokens or paths.
 */
final class SystemCron {
	/** @var array{refs:list<array{source:string,kind:string}>,checked:list<string>}|null */
	private static $cache;

	/** @return array{refs:list<array{source:string,kind:string}>,checked:list<string>}|null */
	public static function scan(): ?array {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$refs    = array();
		$checked = array();

		$crontab = self::userCrontab();
		if ( null !== $crontab ) {
			$checked[] = 'crontab -l';
			foreach ( self::kinds( $crontab ) as $kind ) {
				$refs[] = array( 'source' => 'crontab -l', 'kind' => $kind );
			}
		}

		$files = array_merge(
			array( '/etc/crontab' ),
			self::glob( '/etc/cron.d/*' ),
			self::glob( '/var/spool/cron/crontabs/*' ),
			self::glob( '/var/spool/cron/*' ),
			self::glob( '/etc/systemd/system/*.service' )
		);
		foreach ( $files as $file ) {
			if ( ! is_file( $file ) || ! is_readable( $file ) ) {
				continue;
			}
			$checked[] = $file;
			$content   = @file_get_contents( $file, false, null, 0, 262144 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			foreach ( self::kinds( (string) $content ) as $kind ) {
				$refs[] = array( 'source' => $file, 'kind' => $kind );
			}
		}

		self::$cache = $checked ? array( 'refs' => $refs, 'checked' => $checked ) : null;
		return self::$cache;
	}

	/**
	 * Which WordPress runners a crontab or unit file mentions. Comment lines are ignored.
	 *
	 * @return list<string>
	 */
	public static function kinds( string $content ): array {
		$found = array();
		foreach ( preg_split( '/\R/', $content ) ?: array() as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			if ( false !== strpos( $line, 'wp-cron.php' ) ) {
				$found['wp-cron.php'] = true;
			}
			if ( preg_match( '/\bcron\s+event\s+run\b/', $line ) ) {
				$found['wp cron event run'] = true;
			}
			if ( preg_match( '/\baction-scheduler\s+run\b/', $line ) ) {
				$found['wp action-scheduler run'] = true;
			}
		}
		return array_keys( $found );
	}

	private static function userCrontab(): ?string {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'proc_open' ) || in_array( 'proc_open', $disabled, true ) ) {
			return null;
		}
		$pipes = array();
		$proc  = @proc_open( array( 'crontab', '-l' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! is_resource( $proc ) ) {
			return null;
		}
		$out = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$code = proc_close( $proc );
		// "no crontab for user" exits 1: that is a readable, empty answer.
		return 0 === $code || 1 === $code ? $out : null;
	}

	/** @return list<string> */
	private static function glob( string $pattern ): array {
		$g = @glob( $pattern ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $g ) ? $g : array();
	}
}
