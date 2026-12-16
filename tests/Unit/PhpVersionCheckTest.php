<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\PhpVersionCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpVersionCheckTest extends TestCase {
	public static function versions(): array {
		return array(
			'7.4 long past EOL'                => array( '7.4.33', '2026-12-16', Finding::FAIL ),
			'8.1 EOL the day after its end'    => array( '8.1.31', '2026-01-01', Finding::FAIL ),
			'8.1 on its last supported day'    => array( '8.1.31', '2025-12-31', Finding::WARN ),
			'8.2 security-only, 15 days left'  => array( '8.2.29', '2026-12-16', Finding::WARN ),
			'8.3 security-only, > 180 days'    => array( '8.3.20', '2026-06-30', Finding::OK ),
			'8.3 at 180 days left'             => array( '8.3.20', '2027-07-04', Finding::WARN ),
			'8.5 active'                       => array( '8.5.1', '2026-12-16', Finding::OK ),
			'9.0 newer than the calendar'      => array( '9.0.0', '2026-12-16', Finding::OK ),
			'5.4 older than the calendar'      => array( '5.4.45', '2026-12-16', Finding::FAIL ),
		);
	}

	/** @dataProvider versions */
	#[DataProvider( 'versions' )]
	public function test_support_calendar( string $version, string $today, string $expected ): void {
		$this->assertSame( $expected, PhpVersionCheck::evaluate( $version, null, $today )->status );
	}

	public function test_days_left_are_counted_to_end_of_day(): void {
		$f = PhpVersionCheck::evaluate( '8.2.29', null, '2026-12-16' );
		$this->assertSame( 15, $f->evidence['days_of_security_left'] );
		$this->assertSame( '2026-12-31', $f->evidence['security_support_until'] );
		$this->assertSame( Finding::IMPACT_HIGH, $f->impact );
	}

	public function test_web_snapshot_version_wins_and_branch_mismatch_warns(): void {
		$f = PhpVersionCheck::evaluate( '8.4.1', '8.4.3', '2026-12-16' );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertSame( 'web snapshot', $f->evidence['source'] );

		$f = PhpVersionCheck::evaluate( '8.5.1', '8.3.20', '2026-12-16' );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'WP-CLI and system cron run PHP 8.5 but web requests run PHP 8.3', $f->summary );
	}

	public function test_garbage_version_is_unavailable(): void {
		$this->assertSame( Finding::UNAVAILABLE, PhpVersionCheck::evaluate( 'unknown', null, '2026-12-16' )->status );
	}

	public function test_calendar_is_ordered_and_consistent(): void {
		$prev = null;
		foreach ( PhpVersionCheck::BRANCHES as $branch => $dates ) {
			$this->assertLessThan( $dates[1], $dates[0], "$branch active before security end" );
			if ( null !== $prev ) {
				$this->assertTrue( version_compare( (string) $branch, $prev, '>' ) );
			}
			$prev = (string) $branch;
		}
	}
}
