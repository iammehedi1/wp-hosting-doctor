<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Bytes;
use HostingDoctor\Checks\ActionSchedulerChecks;
use HostingDoctor\Checks\TransientsCheck;
use HostingDoctor\Probe\SystemCron;
use HostingDoctor\WebSnapshot;
use PHPUnit\Framework\TestCase;

/**
 * Property tests with a fixed seed: the parsers that see untrusted input (snapshot files, crontabs,
 * ini shorthand, option names, translated message formats) must never crash or leak.
 */
final class ParserFuzzTest extends TestCase {
	private const RUNS = 2000;

	private function noise( int $max ): string {
		$alphabet = "{}[]\":,0123456789abcdefKMGkmg -_%\$#\r\n\t\\/sd.wp-cron.phpaction-scheduler run";
		$len      = mt_rand( 0, $max );
		$s        = '';
		for ( $i = 0; $i < $len; $i++ ) {
			$s .= mt_rand( 0, 9 ) ? $alphabet[ mt_rand( 0, strlen( $alphabet ) - 1 ) ] : chr( mt_rand( 0, 255 ) );
		}
		return $s;
	}

	protected function setUp(): void {
		mt_srand( 20261216 );
	}

	public function test_snapshot_parser_only_throws_invalid_argument(): void {
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			try {
				WebSnapshot::fromJson( $this->noise( 200 ) );
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
		}
		$this->addToAssertionCount( 1 );
	}

	public function test_snapshot_accepts_fastcgi_headers_and_rejects_cli(): void {
		$body = json_encode( array( 'wp_hosting_doctor_snapshot' => 1, 'php_version' => '8.3.14', 'sapi' => 'fpm-fcgi', 'memory_limit' => '256M', 'opcache_loaded' => true, 'opcache_config' => array( 'opcache.enable' => true ), 'opcache_status' => array( 'cache_full' => false ) ) );
		$s    = WebSnapshot::fromJson( "Content-type: application/json\r\n\r\n" . $body );
		$this->assertSame( array( '8.3.14', 'fpm-fcgi', '256M', true ), array( $s->phpVersion, $s->sapi, $s->memoryLimit, $s->opcacheLoaded ) );
		$this->expectException( \InvalidArgumentException::class );
		WebSnapshot::fromJson( (string) json_encode( array( 'wp_hosting_doctor_snapshot' => 1, 'php_version' => '8.3.14', 'sapi' => 'cli' ) ) );
	}

	public function test_bytes_parse_round_trips_and_rejects_noise(): void {
		foreach ( array( '' => 1, 'k' => 1024, 'm' => 1048576, 'g' => 1073741824 ) as $suffix => $mult ) {
			for ( $i = 0; $i < 200; $i++ ) {
				$n = mt_rand( 0, 4096 );
				$this->assertSame( $n * $mult, Bytes::parse( $n . strtoupper( $suffix ) ) );
				$this->assertSame( $n * $mult, Bytes::parse( " $n$suffix " ) );
			}
		}
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$v = Bytes::parse( $this->noise( 12 ) );
			$this->assertTrue( null === $v || $v >= -1 );
		}
	}

	public function test_crontab_scanner_returns_known_kinds_only(): void {
		$kinds = array( 'wp-cron.php', 'wp cron event run', 'wp action-scheduler run' );
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$found = SystemCron::kinds( $this->noise( 300 ) );
			$this->assertSame( array_values( array_intersect( $found, $kinds ) ), $found );
		}
	}

	public function test_transient_stem_is_never_empty_and_never_longer(): void {
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$name = '_transient_' . $this->noise( 60 );
			$stem = TransientsCheck::stem( $name );
			$this->assertNotSame( '', $stem );
			$this->assertLessThanOrEqual( strlen( $name ), strlen( $stem ) );
		}
	}

	public function test_snapshot_rejects_malformed_field_types(): void {
		$base = array( 'wp_hosting_doctor_snapshot' => 1, 'php_version' => '8.3.14', 'sapi' => 'fpm-fcgi' );
		$bad  = array(
			'memory_limit array'  => $base + array( 'memory_limit' => array( '256M' ) ),
			'generated_at object' => $base + array( 'generated_at' => array( 'when' => 1 ) ),
		);
		foreach ( $bad as $name => $data ) {
			try {
				WebSnapshot::fromJson( (string) json_encode( $data ) );
				$this->fail( "$name was accepted" );
			} catch ( \InvalidArgumentException $e ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	public function test_like_pattern_never_has_an_unescaped_wildcard_from_literal_text(): void {
		$esc = static function ( string $s ): string {
			return addcslashes( $s, '_%\\' );
		};
		for ( $i = 0; $i < self::RUNS; $i++ ) {
			$literal = str_replace( array( '%s', '%d', '$' ), '', $this->noise( 40 ) );
			$pattern = ActionSchedulerChecks::likeFromFormat( $literal, $esc );
			// Remove escaped characters; what is left must contain no wildcard at all.
			$this->assertDoesNotMatchRegularExpression( '/(?<!\\\\)[%_]/', (string) preg_replace( '/\\\\./s', '', $pattern ), $literal );
		}
	}
}
