<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\CronCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CronCheckTest extends TestCase {
	private const NOW = 1_800_000_000;

	public static function lags(): array {
		return array(
			'on time'            => array( 0, Finding::OK ),
			'just inside grace'  => array( 899, Finding::OK ),
			'at grace (15 min)'  => array( 900, Finding::WARN ),
			'just below fail'    => array( 3599, Finding::WARN ),
			'at fail (1 hour)'   => array( 3600, Finding::FAIL ),
			'future event'       => array( -86400, Finding::OK ),
		);
	}

	/** @dataProvider lags */
	#[DataProvider( 'lags' )]
	public function test_lag_boundaries( int $lag, string $expected ): void {
		$events = array( array( 'hook' => 'h', 'timestamp' => self::NOW - $lag ) );
		$this->assertSame( $expected, CronCheck::evaluate( $events, self::NOW )->status );
	}

	public function test_missing_schedule_is_unavailable(): void {
		$f = CronCheck::evaluate( null, self::NOW, true, false );
		$this->assertSame( Finding::UNAVAILABLE, $f->status );
		$this->assertNull( $f->evidence['total_events'] );
	}

	public function test_empty_schedule_is_ok(): void {
		$this->assertSame( Finding::OK, CronCheck::evaluate( array(), self::NOW )->status );
	}

	public function test_most_overdue_sorted_and_capped(): void {
		$events = array();
		foreach ( range( 1, 8 ) as $i ) {
			$events[] = array( 'hook' => "hook_$i", 'timestamp' => self::NOW - 1000 * $i );
		}
		$events[] = array( 'hook' => 'future', 'timestamp' => self::NOW + 60 );
		$f        = CronCheck::evaluate( $events, self::NOW );
		$this->assertSame( 8, $f->evidence['overdue_events'] );
		$this->assertSame( 9, $f->evidence['total_events'] );
		$this->assertCount( 5, $f->evidence['most_overdue'] );
		$this->assertSame( 'hook_8', $f->evidence['most_overdue'][0]['hook'] );
		$this->assertSame( 8000, $f->evidence['oldest_overdue_seconds'] );
	}

	public function test_next_check_depends_on_disable_wp_cron(): void {
		$events = array( array( 'hook' => 'h', 'timestamp' => self::NOW - 7200 ) );
		$this->assertStringContainsString( 'system scheduler', CronCheck::evaluate( $events, self::NOW, true )->nextCheck );
		$this->assertStringContainsString( 'page visits', CronCheck::evaluate( $events, self::NOW, false )->nextCheck );
	}

	public function test_large_cron_option_without_duplicates_gets_option_next_check(): void {
		$f = CronCheck::evaluate( array(), self::NOW, false, false, 1048576 );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'cron option', $f->nextCheck );
		$this->assertStringNotContainsString( 'duplicated hook', $f->nextCheck );
	}
}
