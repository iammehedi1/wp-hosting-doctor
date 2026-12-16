<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\AutoloadCheck;
use HostingDoctor\Checks\CronCheck;
use HostingDoctor\Checks\MemoryCheck;
use HostingDoctor\Collector;
use HostingDoctor\Finding;
use HostingDoctor\Report;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase {
	private function finding( string $status, string $impact = Finding::IMPACT_MEDIUM, string $id = 'x' ): Finding {
		return new Finding( $id, 'X', $status, 's', array(), array(), 'n', $impact );
	}

	public function test_overall_is_worst_status_and_maps_to_nagios_exit_codes(): void {
		$r = Report::build( array( $this->finding( 'ok' ), $this->finding( 'warn' ), $this->finding( 'fail' ) ), 't' );
		$this->assertSame( array( 'fail', 2 ), array( $r['overall_status'], $r['exit_code'] ) );
		$r = Report::build( array( $this->finding( 'unavailable' ), $this->finding( 'warn' ) ), 't' );
		$this->assertSame( array( 'warn', 1 ), array( $r['overall_status'], $r['exit_code'] ) );
		$r = Report::build( array( $this->finding( 'ok' ) ), 't' );
		$this->assertSame( array( 'ok', 0 ), array( $r['overall_status'], $r['exit_code'] ) );
	}

	public function test_unavailable_never_rolls_up_to_ok(): void {
		$r = Report::build( array( $this->finding( 'ok' ), $this->finding( 'unavailable' ) ), 't' );
		$this->assertSame( array( 'unavailable', 3 ), array( $r['overall_status'], $r['exit_code'] ) );
	}

	public function test_skipped_checks_do_not_affect_overall(): void {
		$r = Report::build( array( $this->finding( 'ok' ), $this->finding( 'skip' ) ), 't' );
		$this->assertSame( 'ok', $r['overall_status'] );
		$this->assertSame( 1, $r['counts']['skip'] );
	}

	public function test_severity_matrix(): void {
		$cases = array(
			array( 'fail', 'high', 'critical' ), array( 'fail', 'medium', 'high' ), array( 'fail', 'low', 'medium' ),
			array( 'warn', 'high', 'medium' ), array( 'warn', 'medium', 'low' ), array( 'warn', 'low', 'low' ),
			array( 'unavailable', 'high', 'unknown' ), array( 'ok', 'high', 'none' ), array( 'skip', 'high', 'none' ),
		);
		foreach ( $cases as list( $status, $impact, $expected ) ) {
			$this->assertSame( $expected, $this->finding( $status, $impact )->severity(), "$status x $impact" );
		}
	}

	public function test_ranked_sorts_by_severity_then_report_order(): void {
		$r = Report::build( array(
			$this->finding( 'warn', 'low', 'a' ),
			$this->finding( 'fail', 'high', 'b' ),
			$this->finding( 'ok', 'high', 'c' ),
			$this->finding( 'warn', 'low', 'd' ),
		), 't' );
		$this->assertSame( array( 'b', 'a', 'd', 'c' ), array_column( Report::ranked( $r ), 'id' ) );
	}

	public function test_json_shape_is_stable(): void {
		$r       = Report::build( array(
			AutoloadCheck::evaluate( 900000, 10 ),
			CronCheck::evaluate( array(), 0 ),
			MemoryCheck::evaluate( '256M', '256M', '512M' ),
		), '2026-01-01T00:00:00Z', Collector::CHECKS, array( 'wordpress' => '7.2' ) );
		$decoded = json_decode( Report::toJson( $r ), true );

		$this->assertSame( array( 'schema_version', 'tool', 'tool_version', 'generated_at', 'read_only', 'environment', 'overall_status', 'exit_code', 'counts', 'findings' ), array_keys( $decoded ) );
		$this->assertSame( '2.0.0', $decoded['schema_version'] );
		$this->assertSame( array( 'autoload_size', 'cron_overdue', 'memory_limits' ), array_column( $decoded['findings'], 'id' ) );
		$this->assertSame( array( 'database', 'cron', 'php' ), array_column( $decoded['findings'], 'group' ) );
		foreach ( $decoded['findings'] as $f ) {
			$this->assertSame( array( 'id', 'group', 'title', 'status', 'severity', 'impact', 'summary', 'evidence', 'thresholds', 'next_check' ), array_keys( $f ) );
		}
	}

	public function test_table_output_has_summary_rows_and_details_for_problems_only(): void {
		$text = Report::toTable( Report::build( array(
			AutoloadCheck::evaluate( null, null ),
			CronCheck::evaluate( array( array( 'hook' => 'late_hook', 'timestamp' => 0, 'interval' => 3600 ) ), 7200 ),
			MemoryCheck::evaluate( '256M', null, null ),
		), 't', Collector::CHECKS ), 100 );
		$this->assertStringContainsString( 'Overall: FAIL (exit 2)', $text );
		$this->assertMatchesRegularExpression( '/^high\s+fail\s+cron_overdue/m', $text );
		$this->assertStringContainsString( '[UNAVAILABLE] Autoloaded options', $text );
		$this->assertStringContainsString( 'total_bytes: n/a', $text );
		$this->assertMatchesRegularExpression( '/late_hook\s+7200\s+1h 0m\s+2/', $text );
		$this->assertStringNotContainsString( '[OK] PHP memory limits', $text );
		foreach ( explode( "\n", $text ) as $line ) {
			$this->assertLessThanOrEqual( 100, strlen( $line ), $line );
		}
	}

	public function test_markdown_escapes_pipes_and_links_findings(): void {
		$md = Report::toMarkdown( Report::build( array( new Finding( 'x_y', 'T', 'warn', 'a | b', array( 'k' => 'v|w' ), array(), 'n' ) ), 't' ) );
		$this->assertStringContainsString( '| low | warn | [`x_y`](#x-y) | a \\| b |', $md );
		$this->assertStringContainsString( '| `k` | v\\|w |', $md );
		$this->assertStringContainsString( '<a id="x-y"></a>', $md );
	}

	public function test_table_output_keeps_multibyte_text_valid(): void {
		$long = str_repeat( 'あ', 100 );
		$f    = new Finding(
			'unicode_check',
			'Unicode',
			Finding::FAIL,
			$long,
			array(
				'notes' => array( $long ),
				'items' => array( array( 'name' => $long ) ),
			),
			array( 'warn' => $long ),
			$long
		);
		$text = Report::toTable( Report::build( array( $f ), 't', array( 'unicode_check' => 'test' ), array() ), 100 );
		$this->assertSame( 1, preg_match( '//u', $text ) );
		$this->assertStringContainsString( 'あああ', $text );
	}
}
