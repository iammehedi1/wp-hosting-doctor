<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\AutoloadCheck;
use HostingDoctor\Checks\CronCheck;
use HostingDoctor\Checks\MemoryCheck;
use HostingDoctor\Checks\ObjectCacheCheck;
use HostingDoctor\Finding;
use HostingDoctor\Report;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase {
	private function finding( string $status ): Finding {
		return new Finding( 'x', 'X', $status, 's', array(), array(), 'n' );
	}

	public function test_overall_is_worst_status(): void {
		$this->assertSame( 'fail', Report::build( array( $this->finding( 'ok' ), $this->finding( 'warn' ), $this->finding( 'fail' ) ), 't' )['overall_status'] );
		$this->assertSame( 'warn', Report::build( array( $this->finding( 'unavailable' ), $this->finding( 'warn' ) ), 't' )['overall_status'] );
	}

	public function test_unavailable_never_rolls_up_to_ok(): void {
		$r = Report::build( array( $this->finding( 'ok' ), $this->finding( 'unavailable' ) ), 't' );
		$this->assertSame( 'unavailable', $r['overall_status'] );
		$this->assertSame( array( 'ok' => 1, 'warn' => 0, 'fail' => 0, 'unavailable' => 1 ), $r['counts'] );
	}

	public function test_json_shape_is_stable(): void {
		$r = Report::build( array(
			AutoloadCheck::evaluate( 900000, 10, array( 'a' => 1 ) ),
			ObjectCacheCheck::evaluate( false, false, 'WP_Object_Cache' ),
			CronCheck::evaluate( array(), 0 ),
			MemoryCheck::evaluate( '256M', '256M', '512M' ),
		), '2026-01-01T00:00:00Z' );
		$decoded = json_decode( Report::toJson( $r ), true );

		$this->assertSame( array( 'schema_version', 'tool', 'tool_version', 'generated_at', 'read_only', 'overall_status', 'counts', 'findings' ), array_keys( $decoded ) );
		$this->assertSame( '1.0.0', $decoded['schema_version'] );
		$this->assertSame( array( 'autoload_size', 'object_cache', 'cron_overdue', 'memory_limits' ), array_column( $decoded['findings'], 'id' ) );
		foreach ( $decoded['findings'] as $f ) {
			$this->assertSame( array( 'id', 'title', 'status', 'summary', 'evidence', 'thresholds', 'next_check' ), array_keys( $f ) );
			$this->assertContains( $f['status'], array( 'ok', 'warn', 'fail', 'unavailable' ) );
		}
	}

	public function test_text_output_shows_status_evidence_and_next_check(): void {
		$text = Report::toText( Report::build( array(
			AutoloadCheck::evaluate( null, null ),
			CronCheck::evaluate( array( array( 'hook' => 'late_hook', 'timestamp' => 0 ) ), 7200 ),
		), 't' ) );
		$this->assertStringContainsString( '[UNAVAILABLE] Autoloaded options', $text );
		$this->assertStringContainsString( 'total_bytes: unavailable', $text );
		$this->assertStringContainsString( '[FAIL] Overdue cron events', $text );
		$this->assertStringContainsString( 'late_hook (2h 0m late)', $text );
		$this->assertStringContainsString( 'Next check:', $text );
	}
}
