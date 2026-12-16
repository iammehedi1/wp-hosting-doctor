<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Attribution;
use HostingDoctor\Checks\CronRunnerCheck;
use HostingDoctor\Checks\DebugCheck;
use HostingDoctor\Checks\SiteUrlCheck;
use HostingDoctor\Checks\TableHealthCheck;
use HostingDoctor\Checks\TransientsCheck;
use HostingDoctor\Collector;
use HostingDoctor\Finding;
use HostingDoctor\Probe\SystemCron;
use PHPUnit\Framework\TestCase;

final class MiscChecksTest extends TestCase {
	public function test_attribution_prefers_core_then_slug_then_known_prefix(): void {
		$a = new Attribution( array(
			'woocommerce'          => array( 'name' => 'WooCommerce', 'active' => true ),
			'woocommerce-payments' => array( 'name' => 'WooPayments', 'active' => false ),
		) );
		$this->assertSame( 'WordPress core', $a->owner( 'rewrite_rules' )['owner'] );
		$this->assertSame( 'WordPress core', $a->owner( 'wp_user_roles' )['owner'] );
		$this->assertSame( 'WooCommerce', $a->owner( 'woocommerce_permalinks' )['owner'] );
		$this->assertSame( 'WooPayments (inactive)', $a->owner( 'woocommerce_payments_account' )['owner'] );
		$this->assertSame( array( 'owner' => 'Yoast SEO (not installed)', 'source' => 'known prefix', 'installed' => false ), $a->owner( 'wpseo_titles' ) );
		$this->assertSame( 'WooCommerce', $a->owner( '_transient_wc_report_sales' )['owner'] );
		$this->assertSame( 'transients (core API)', $a->owner( '_transient_feed_abc' )['owner'] );
		$this->assertSame( 'unknown', $a->owner( 'zz_custom' )['owner'] );
	}

	public function test_transient_thresholds_and_stems(): void {
		$s = array( 'expired' => 999, 'expired_bytes' => 1048575, 'expired_autoloaded' => 0, 'total' => 2000, 'total_bytes' => 2000000, 'top_prefixes' => array() );
		$this->assertSame( Finding::OK, TransientsCheck::evaluate( $s, false )->status );
		$this->assertSame( Finding::WARN, TransientsCheck::evaluate( array( 'expired' => 1000 ) + $s, false )->status );
		$this->assertSame( Finding::FAIL, TransientsCheck::evaluate( array( 'expired_bytes' => 33554432 ) + $s, false )->status );
		$this->assertStringContainsString( 'leftovers', TransientsCheck::evaluate( $s, true )->summary );
		$this->assertSame( Finding::UNAVAILABLE, TransientsCheck::evaluate( null, false )->status );
		$this->assertSame( 'wc_report_orders', TransientsCheck::stem( '_transient_wc_report_orders_1700000000' ) );
		$this->assertSame( 'feed', TransientsCheck::stem( '_site_transient_feed_9b2c3d4e5f60718293a4b5c6d7e8f901' ) );
		$this->assertSame( 'hd_fixture_feed', TransientsCheck::stem( '_transient_timeout_hd_fixture_feed_c4ca4238a0b923820dcc509a6f75849b' ) );
		$this->assertSame( '12345', TransientsCheck::stem( '_transient_12345' ) );
	}

	/** @return array{name:string,engine:string|null,rows:int,data:int,index:int,free:int,collation:string|null} */
	private function table( string $name, string $engine = 'InnoDB', string $coll = 'utf8mb4_unicode_520_ci', int $data = 1000, int $free = 0 ): array {
		return array( 'name' => $name, 'engine' => $engine, 'rows' => 10, 'data' => $data, 'index' => 0, 'free' => $free, 'collation' => $coll );
	}

	public function test_table_health_engines_collations_and_fragmentation(): void {
		$ok = array( $this->table( 'wp_posts' ), $this->table( 'wp_options' ) );
		$this->assertSame( Finding::OK, TableHealthCheck::evaluate( $ok, 'wp_' )->status );
		$this->assertSame( Finding::FAIL, TableHealthCheck::evaluate( array( $this->table( 'wp_options', 'MyISAM' ) ), 'wp_' )->status );
		$this->assertSame( Finding::FAIL, TableHealthCheck::evaluate( array( $this->table( 'wp_3_posts', 'MyISAM' ) ), 'wp_' )->status, 'multisite core table' );
		$this->assertSame( Finding::WARN, TableHealthCheck::evaluate( array_merge( $ok, array( $this->table( 'wp_plugin_log', 'MyISAM' ) ) ), 'wp_' )->status );
		$f = TableHealthCheck::evaluate( array_merge( $ok, array( $this->table( 'wp_legacy', 'InnoDB', 'latin1_swedish_ci' ) ) ), 'wp_' );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'latin1_swedish_ci', $f->summary );
		$frag = TableHealthCheck::evaluate( array( $this->table( 'wp_postmeta', 'InnoDB', 'utf8mb4_unicode_520_ci', 200000000, 150000000 ) ), 'wp_' );
		$this->assertSame( 1, count( $frag->evidence['fragmented'] ) );
		$this->assertSame( 1, TableHealthCheck::evaluate( array( $this->table( 'other_app' ) ), 'wp_' )->evidence['other_tables'] );
	}

	public function test_shared_tablespace_free_space_is_ignored(): void {
		$t = array();
		foreach ( array( 'posts', 'postmeta', 'options', 'users' ) as $n ) {
			$t[] = $this->table( "wp_$n", 'InnoDB', 'utf8mb4_unicode_520_ci', 1000, 500000000 );
		}
		$f = TableHealthCheck::evaluate( $t, 'wp_' );
		$this->assertTrue( $f->evidence['shared_tablespace'] );
		$this->assertSame( Finding::OK, $f->status );
	}

	public function test_cron_runner_liveness_and_modes(): void {
		$none = array( 'refs' => array(), 'checked' => array( 'crontab -l' ) );
		$this->assertSame( Finding::OK, CronRunnerCheck::evaluate( false, false, 0, $none )->status );
		$this->assertSame( Finding::WARN, CronRunnerCheck::evaluate( false, false, 900, $none )->status );
		$this->assertSame( Finding::FAIL, CronRunnerCheck::evaluate( true, false, 3600, $none )->status );
		$alive = CronRunnerCheck::evaluate( true, false, 30, $none );
		$this->assertSame( Finding::WARN, $alive->status, 'disabled with no entry found warns even when on time' );
		$this->assertStringContainsString( 'host panel scheduler', $alive->nextCheck );
		$found = array( 'refs' => array( array( 'source' => '/etc/cron.d/wp', 'kind' => 'wp cron event run' ) ), 'checked' => array( '/etc/cron.d/wp' ) );
		$this->assertSame( Finding::OK, CronRunnerCheck::evaluate( true, false, 30, $found )->status );
		$late = CronRunnerCheck::evaluate( true, false, 7200, $found );
		$this->assertSame( Finding::FAIL, $late->status );
		$this->assertStringContainsString( 'entry exists but cron is late', $late->nextCheck );
		$this->assertSame( Finding::UNAVAILABLE, CronRunnerCheck::evaluate( false, false, null, $none )->status );
	}

	public function test_system_cron_parser_ignores_comments_and_never_returns_lines(): void {
		$tab = "# */5 * * * * wp cron event run --due-now\n*/5 * * * * cd /srv/www && wp cron event run --due-now --quiet\n* * * * * curl -s https://example.test/wp-cron.php?doing_wp_cron >/dev/null\n* * * * * wp action-scheduler run --quiet\n";
		$this->assertSame( array( 'wp cron event run', 'wp-cron.php', 'wp action-scheduler run' ), SystemCron::kinds( $tab ) );
		$this->assertSame( array(), SystemCron::kinds( "#only comments\n\n  # indented comment wp-cron.php" ) );
	}

	/** @param array<string,mixed> $over */
	private function debug( array $over = array() ): array {
		return $over + array( 'environment' => 'production', 'environment_source' => 'default', 'WP_DEBUG' => false, 'WP_DEBUG_DISPLAY' => null, 'WP_DEBUG_LOG' => false, 'SCRIPT_DEBUG' => false, 'SAVEQUERIES' => false, 'log_path' => null, 'log_bytes' => null, 'log_in_webroot' => null );
	}

	public function test_debug_display_rules(): void {
		$this->assertSame( Finding::OK, DebugCheck::evaluate( $this->debug() )->status );
		$this->assertSame( Finding::FAIL, DebugCheck::evaluate( $this->debug( array( 'WP_DEBUG' => true ) ) )->status, 'display defaults to true' );
		$this->assertSame( Finding::OK, DebugCheck::evaluate( $this->debug( array( 'WP_DEBUG' => true, 'WP_DEBUG_DISPLAY' => false ) ) )->status );
		$this->assertSame( Finding::OK, DebugCheck::evaluate( $this->debug( array( 'WP_DEBUG' => true, 'environment' => 'staging' ) ) )->status );
		$this->assertSame( Finding::WARN, DebugCheck::evaluate( $this->debug( array( 'SAVEQUERIES' => true ) ) )->status );
		$this->assertSame( Finding::WARN, DebugCheck::evaluate( $this->debug( array( 'log_path' => '/x/wp-content/debug.log', 'log_bytes' => 10, 'log_in_webroot' => true ) ) )->status );
		$this->assertSame( Finding::WARN, DebugCheck::evaluate( $this->debug( array( 'log_path' => '/var/log/d.log', 'log_bytes' => 104857600, 'log_in_webroot' => false ) ) )->status );
		$this->assertSame( Finding::OK, DebugCheck::evaluate( $this->debug( array( 'log_path' => '/var/log/d.log', 'log_bytes' => 10, 'log_in_webroot' => false ) ) )->status );
	}

	/** @param array<string,mixed> $over */
	private function urls( array $over = array() ): array {
		return $over + array( 'home_option' => 'https://example.test', 'siteurl_option' => 'https://example.test', 'WP_HOME' => null, 'WP_SITEURL' => null, 'FORCE_SSL_ADMIN' => false, 'https_detection_errors' => array(), 'environment' => 'production' );
	}

	public function test_site_url_rules(): void {
		$this->assertSame( Finding::OK, SiteUrlCheck::evaluate( $this->urls() )->status );
		$this->assertSame( Finding::FAIL, SiteUrlCheck::evaluate( $this->urls( array( 'siteurl_option' => 'http://example.test' ) ) )->status );
		$this->assertSame( Finding::WARN, SiteUrlCheck::evaluate( $this->urls( array( 'home_option' => 'http://example.test' ) ) )->status );
		$this->assertSame( Finding::FAIL, SiteUrlCheck::evaluate( $this->urls( array( 'siteurl_option' => 'https://www.example.test' ) ) )->status );
		$this->assertSame( Finding::OK, SiteUrlCheck::evaluate( $this->urls( array( 'siteurl_option' => 'https://example.test/wp' ) ) )->status, 'subdirectory install' );
		$masked = SiteUrlCheck::evaluate( $this->urls( array( 'WP_HOME' => 'https://example.test', 'home_option' => 'https://old.example.test' ) ) );
		$this->assertSame( Finding::WARN, $masked->status );
		$this->assertSame( 'WP_HOME constant', $masked->evidence['home_from'] );
		$this->assertSame( Finding::WARN, SiteUrlCheck::evaluate( $this->urls( array( 'home_option' => 'https://example.test/' ) ) )->status );
		$this->assertSame( Finding::WARN, SiteUrlCheck::evaluate( $this->urls( array( 'home_option' => 'http://example.test', 'siteurl_option' => 'http://example.test' ) ) )->status );
		$this->assertSame( Finding::OK, SiteUrlCheck::evaluate( $this->urls( array( 'home_option' => 'http://example.test', 'siteurl_option' => 'http://example.test', 'environment' => 'local' ) ) )->status );
		$this->assertSame( Finding::WARN, SiteUrlCheck::evaluate( $this->urls( array( 'https_detection_errors' => array( 'bad_response_code' ) ) ) )->status );
		$this->assertSame( Finding::UNAVAILABLE, SiteUrlCheck::evaluate( $this->urls( array( 'home_option' => null ) ) )->status );
	}

	public function test_check_selection_by_id_and_group(): void {
		$this->assertSame( array_keys( Collector::CHECKS ), Collector::select( array() ) );
		$this->assertSame( array( 'php_version', 'memory_limits', 'opcache', 'cron_runner' ), Collector::select( array( 'cron_runner', 'PHP' ) ) );
		$this->assertCount( 6, Collector::select( array( 'action_scheduler' ) ) );
		$this->expectException( \InvalidArgumentException::class );
		Collector::select( array( 'nope' ) );
	}

	public function test_check_selection_rejects_empty_selector_list(): void {
		$this->expectException( \InvalidArgumentException::class );
		Collector::select( array( '' ) );
	}
}
