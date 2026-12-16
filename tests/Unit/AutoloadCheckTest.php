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

	/** @dataProvider boundaries */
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
		$largest = array( array( 'option_name' => 'big_option', 'bytes' => 800000, 'owner' => 'unknown', 'matched_by' => 'unknown' ) );
		$f       = AutoloadCheck::evaluate( 900000, 3, $largest );
		$this->assertSame( $largest, $f->evidence['largest_options'] );
		$this->assertStringContainsString( 'size_bytes', $f->nextCheck );
	}

	public function test_summary_names_largest_owner_and_orphans(): void {
		$owners = array(
			array( 'owner' => 'Yoast SEO (not installed)', 'options' => 3, 'bytes' => 600000, 'installed' => false ),
			array( 'owner' => 'WordPress core', 'options' => 90, 'bytes' => 300000, 'installed' => true ),
		);
		$f = AutoloadCheck::evaluate( 900000, 93, array(), $owners );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'Largest owner: Yoast SEO (not installed) with 585.9 KiB (67%)', $f->summary );
		$this->assertStringContainsString( 'belongs to plugins that are not installed', $f->summary );
		$this->assertSame( Finding::IMPACT_HIGH, $f->impact );
	}
}
