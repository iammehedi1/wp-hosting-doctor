<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\OpcacheCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\TestCase;

final class OpcacheCheckTest extends TestCase {
	private const NOW = 1800000000;

	/** @param array<string,mixed> $stats */
	private function web( array $stats = array(), array $config = array(), ?int $files = 9000 ): array {
		return array(
			'source'           => 'web snapshot',
			'loaded'           => true,
			'enabled'          => true,
			'config'           => $config + array(
				'opcache.memory_consumption'      => 268435456,
				'opcache.interned_strings_buffer' => 16,
				'opcache.max_accelerated_files'   => 20000,
				'opcache.max_wasted_percentage'   => 0.05,
				'opcache.validate_timestamps'     => true,
			),
			'status'           => array_replace_recursive( array(
				'cache_full'             => false,
				'memory_usage'           => array( 'used_memory' => 100000000, 'free_memory' => 160000000, 'wasted_memory' => 1000000, 'current_wasted_percentage' => 0.4 ),
				'interned_strings_usage' => array( 'buffer_size' => 16777216, 'used_memory' => 8000000 ),
				'opcache_statistics'     => array( 'num_cached_scripts' => 8000, 'num_cached_keys' => 9000, 'max_cached_keys' => 32531, 'hits' => 990000, 'misses' => 10000, 'oom_restarts' => 0, 'hash_restarts' => 0, 'manual_restarts' => 0, 'start_time' => self::NOW - 86400 ),
			), $stats ),
			'php_files'        => $files,
			'php_files_capped' => false,
			'now'              => self::NOW,
		);
	}

	public function test_slots_round_up_to_php_primes(): void {
		$this->assertSame( 16229, OpcacheCheck::slots( 10000 ) );
		$this->assertSame( 7963, OpcacheCheck::slots( 7963 ) );
		$this->assertSame( 32531, OpcacheCheck::slots( 20000 ) );
		$this->assertSame( 1048793, OpcacheCheck::slots( 5000000 ) );
	}

	public function test_healthy_web_snapshot_is_ok(): void {
		$f = OpcacheCheck::evaluate( $this->web() );
		$this->assertSame( Finding::OK, $f->status, $f->summary );
		$this->assertSame( 'runtime', $f->evidence['scope'] );
		$this->assertSame( 99.0, $f->evidence['hit_rate_percent'] );
	}

	public function test_restarts_and_full_cache_fail(): void {
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $this->web( array( 'opcache_statistics' => array( 'oom_restarts' => 3 ) ) ) )->status );
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $this->web( array( 'opcache_statistics' => array( 'hash_restarts' => 1 ) ) ) )->status );
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $this->web( array( 'cache_full' => true ) ) )->status );
	}

	public function test_hit_rate_judged_only_after_warmup(): void {
		$low = array( 'opcache_statistics' => array( 'hits' => 70000, 'misses' => 30000 ) );
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $this->web( $low ) )->status );
		$young = array_replace_recursive( $low, array( 'opcache_statistics' => array( 'start_time' => self::NOW - 600 ) ) );
		$f     = OpcacheCheck::evaluate( $this->web( $young ) );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertStringContainsString( 'not judged', $f->summary );
		$this->assertSame( Finding::WARN, OpcacheCheck::evaluate( $this->web( array( 'opcache_statistics' => array( 'hits' => 93000, 'misses' => 7000 ) ) ) )->status );
	}

	public function test_memory_waste_keys_and_interned_strings_warn(): void {
		$this->assertSame( Finding::WARN, OpcacheCheck::evaluate( $this->web( array( 'memory_usage' => array( 'free_memory' => 1000000 ) ) ) )->status );
		$this->assertSame( Finding::WARN, OpcacheCheck::evaluate( $this->web( array( 'memory_usage' => array( 'current_wasted_percentage' => 5.0 ) ) ) )->status );
		$this->assertSame( Finding::WARN, OpcacheCheck::evaluate( $this->web( array( 'opcache_statistics' => array( 'num_cached_keys' => 30000 ) ) ) )->status );
		$this->assertSame( Finding::WARN, OpcacheCheck::evaluate( $this->web( array( 'interned_strings_usage' => array( 'used_memory' => 16000000 ) ) ) )->status );
	}

	public function test_more_php_files_than_slots_warns_from_config_alone(): void {
		$f = OpcacheCheck::evaluate( $this->web( array(), array( 'opcache.max_accelerated_files' => 10000 ), 21000 ) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertSame( 16229, $f->evidence['key_slots'] );
		$this->assertStringContainsString( '21,000 PHP files', $f->summary );
	}

	public function test_web_snapshot_with_opcache_off_fails(): void {
		$in            = $this->web();
		$in['enabled'] = false;
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $in )->status );
		$in['loaded'] = false;
		$this->assertSame( Finding::FAIL, OpcacheCheck::evaluate( $in )->status );
	}

	public function test_cli_without_enable_cli_checks_config_only(): void {
		$f = OpcacheCheck::evaluate( array(
			'source' => 'cli', 'loaded' => true, 'enabled' => false,
			'config' => array( 'opcache.memory_consumption' => '64', 'opcache.max_accelerated_files' => '10000' ),
			'status' => null, 'php_files' => 4000, 'php_files_capped' => false, 'now' => self::NOW,
		) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertSame( 'config', $f->evidence['scope'] );
		$this->assertSame( 67108864, $f->evidence['memory_consumption'] );
		$this->assertStringContainsString( 'web-snapshot', $f->nextCheck );
	}

	public function test_cli_small_max_wasted_percentage_is_not_multiplied_as_a_fraction(): void {
		$f = OpcacheCheck::evaluate( array(
			'source'           => 'cli',
			'loaded'           => true,
			'enabled'          => true,
			'config'           => array(
				'opcache.memory_consumption'      => '128',
				'opcache.interned_strings_buffer' => '16',
				'opcache.max_accelerated_files'   => '10000',
				'opcache.max_wasted_percentage'   => '0.5',
				'opcache.validate_timestamps'     => '1',
			),
			'status'           => array(
				'cache_full'             => false,
				'memory_usage'           => array( 'used_memory' => 90000000, 'free_memory' => 100000000, 'wasted_memory' => 500000, 'current_wasted_percentage' => 0.6 ),
				'interned_strings_usage' => array( 'buffer_size' => 16777216, 'used_memory' => 1000000 ),
				'opcache_statistics'     => array( 'num_cached_scripts' => 100, 'max_cached_keys' => 32531, 'hits' => 10000, 'misses' => 0, 'oom_restarts' => 0, 'hash_restarts' => 0, 'manual_restarts' => 0, 'start_time' => self::NOW - 7200 ),
			),
			'php_files'        => 100,
			'php_files_capped' => false,
			'now'              => self::NOW,
		) );
		$this->assertSame( 0.5, $f->evidence['max_wasted_percent'] );
		$this->assertSame( Finding::WARN, $f->status );
	}

	public function test_cli_without_extension_is_unavailable(): void {
		$f = OpcacheCheck::evaluate( array( 'source' => 'cli', 'loaded' => false, 'enabled' => null, 'config' => array(), 'status' => null, 'php_files' => null, 'php_files_capped' => false, 'now' => self::NOW ) );
		$this->assertSame( Finding::UNAVAILABLE, $f->status );
	}
}
