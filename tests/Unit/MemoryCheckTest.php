<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Bytes;
use HostingDoctor\Checks\MemoryCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MemoryCheckTest extends TestCase {
	public static function limits(): array {
		return array(
			'63M fails'           => array( '63M', Finding::FAIL ),
			'64M warns (boundary)' => array( '64M', Finding::WARN ),
			'131071K warns'       => array( '131071K', Finding::WARN ),
			'128M ok (boundary)'  => array( '128M', Finding::OK ),
			'1G ok'               => array( '1G', Finding::OK ),
			'unlimited ok'        => array( '-1', Finding::OK ),
		);
	}

	/** @dataProvider limits */
	#[DataProvider( 'limits' )]
	public function test_memory_limit_boundaries( string $limit, string $expected ): void {
		$this->assertSame( $expected, MemoryCheck::evaluate( $limit, null, null )->status );
	}

	public function test_missing_or_garbage_limit_is_unavailable(): void {
		$this->assertSame( Finding::UNAVAILABLE, MemoryCheck::evaluate( null, '256M', '512M' )->status );
		$this->assertSame( Finding::UNAVAILABLE, MemoryCheck::evaluate( 'lots', '256M', '512M' )->status );
	}

	public function test_missing_wp_constants_do_not_make_check_unavailable(): void {
		$f = MemoryCheck::evaluate( '256M', null, null );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertStringContainsString( 'not defined', $f->summary );
	}

	public function test_wp_limit_above_effective_limit_warns(): void {
		$f = MemoryCheck::evaluate( '256M', '512M', '512M' );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'could not raise', $f->evidence['notes'][0] );
	}

	public function test_max_below_wp_limit_warns(): void {
		$this->assertSame( Finding::WARN, MemoryCheck::evaluate( '512M', '256M', '128M' )->status );
	}

	public function test_fail_is_not_downgraded_by_extra_warnings(): void {
		$this->assertSame( Finding::FAIL, MemoryCheck::evaluate( '32M', '256M', '128M' )->status );
	}

	public function test_sapi_note_always_present(): void {
		$this->assertStringContainsString( 'fpm-fcgi process', MemoryCheck::evaluate( '256M', '256M', '512M', 'fpm-fcgi' )->nextCheck );
	}

	public function test_bytes_parse(): void {
		$this->assertSame( 134217728, Bytes::parse( '128M' ) );
		$this->assertSame( 1073741824, Bytes::parse( '1g' ) );
		$this->assertSame( 2048, Bytes::parse( '2K' ) );
		$this->assertSame( 500, Bytes::parse( '500' ) );
		$this->assertSame( -1, Bytes::parse( '-1' ) );
		$this->assertNull( Bytes::parse( '' ) );
		$this->assertNull( Bytes::parse( '12X' ) );
		$this->assertSame( PHP_INT_MAX, Bytes::parse( '99999999999999999999G' ) );
		$this->assertSame( PHP_INT_MAX, Bytes::parse( '9223372036854775808M' ) );
	}
}
