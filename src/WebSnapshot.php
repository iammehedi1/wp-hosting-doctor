<?php
namespace HostingDoctor;

/**
 * Runtime facts captured inside the web SAPI by bin/web-snapshot.php (run through PHP-FPM with
 * cgi-fcgi). The CLI cannot see PHP-FPM's OPcache, PHP version or memory_limit on its own.
 */
final class WebSnapshot {
	public const MARKER = 'wp_hosting_doctor_snapshot';

	/** @var string */
	public $phpVersion;
	/** @var string */
	public $sapi;
	/** @var string|null */
	public $memoryLimit;
	/** @var bool */
	public $opcacheLoaded;
	/** @var array<string,mixed> */
	public $opcacheConfig;
	/** @var array<string,mixed>|null */
	public $opcacheStatus;
	/** @var int */
	public $generatedAt;

	/**
	 * Accepts the raw FastCGI response too: anything before the first "{" (CGI headers) is ignored.
	 *
	 * @throws \InvalidArgumentException When the input is not a snapshot.
	 */
	public static function fromJson( string $raw ): self {
		$start = strpos( $raw, '{' );
		$data  = false === $start ? null : json_decode( substr( $raw, $start ), true );
		if ( ! is_array( $data ) || 1 !== ( $data[ self::MARKER ] ?? null ) ) {
			throw new \InvalidArgumentException( 'Not a wp-hosting-doctor web snapshot (missing "' . self::MARKER . '": 1). Create one with bin/web-snapshot.php.' );
		}
		if ( ! isset( $data['php_version'], $data['sapi'] ) || ! is_string( $data['php_version'] ) || ! is_string( $data['sapi'] ) ) {
			throw new \InvalidArgumentException( 'Web snapshot is missing php_version or sapi.' );
		}
		if ( 'cli' === $data['sapi'] ) {
			throw new \InvalidArgumentException( 'This snapshot was taken by the CLI, not the web SAPI. Run bin/web-snapshot.php through PHP-FPM (see README).' );
		}
		$s              = new self();
		$s->phpVersion  = $data['php_version'];
		$s->sapi        = $data['sapi'];
		$s->memoryLimit = null;
		if ( array_key_exists( 'memory_limit', $data ) && null !== $data['memory_limit'] ) {
			if ( ! is_scalar( $data['memory_limit'] ) ) {
				throw new \InvalidArgumentException( 'Web snapshot memory_limit must be a string.' );
			}
			$s->memoryLimit = (string) $data['memory_limit'];
		}
		$s->opcacheLoaded = ! empty( $data['opcache_loaded'] );
		$s->opcacheConfig = isset( $data['opcache_config'] ) && is_array( $data['opcache_config'] ) ? $data['opcache_config'] : array();
		$s->opcacheStatus = isset( $data['opcache_status'] ) && is_array( $data['opcache_status'] ) ? $data['opcache_status'] : null;
		if ( isset( $data['generated_at'] ) && ! is_scalar( $data['generated_at'] ) ) {
			throw new \InvalidArgumentException( 'Web snapshot generated_at must be a timestamp.' );
		}
		$s->generatedAt = isset( $data['generated_at'] ) ? (int) $data['generated_at'] : 0;
		return $s;
	}
}
