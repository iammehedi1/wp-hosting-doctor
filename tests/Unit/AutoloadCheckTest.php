<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\AutoloadCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AutoloadCheckTest extends TestCase {
	public static function boundaries(): array {
		return array(
			'zero'              => array( 0, Finding::OK ),
			'just below warn'   => array( 819199, Finding::OK ),
			'at warn (800 KiB)' => array( 819200, Finding::WARN ),
			'just below fail'   => array( 3145727, Finding::WARN ),
			'at fail (3 MiB)'   => array( 3145728, Finding::FAIL ),
		);
	}

	#[DataProvider( 'boundaries' )]
	public function test_threshold_boundaries( int $bytes, string $expected ): void {
		$this->assertSame( $expected, AutoloadCheck::evaluate( $bytes, 10 )->status );
	}

	public function test_missing_size_is_unavailable_not_ok(): void {
		$f = AutoloadCheck::evaluate( null, null );
		$this->assertSame( Finding::UNAVAILABLE, $f->status );
		$this->assertNull( $f->evidence['total_bytes'] );
		$this->assertStringContainsString( 'wp db check', $f->nextCheck );
	}

	public function test_evidence_lists_names_and_sizes_only(): void {
		$f = AutoloadCheck::evaluate( 900000, 3, array( 'big_option' => 800000, 'small' => 100000 ) );
		$this->assertSame( array( 'option_name' => 'big_option', 'bytes' => 800000 ), $f->evidence['largest_options'][0] );
		$this->assertSame( array( 'option_name', 'bytes' ), array_keys( $f->evidence['largest_options'][1] ) );
		$this->assertStringContainsString( 'size_bytes', $f->nextCheck );
	}
}
