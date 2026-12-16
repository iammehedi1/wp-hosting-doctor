<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\ObjectCacheCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\TestCase;

final class ObjectCacheCheckTest extends TestCase {
	/** @param array<string,mixed> $over */
	private function in( array $over = array() ): array {
		return $over + array(
			'in_use'          => true,
			'dropin'          => true,
			'class'           => 'WP_Object_Cache',
			'header'          => array( 'name' => 'Redis Object Cache Drop-In', 'version' => '2.7.0' ),
			'plugin'          => array( 'name' => 'Redis Object Cache', 'version' => '2.7.0', 'active' => true ),
			'connected'       => true,
			'backend_version' => 'Redis 7.4.1',
			'autoload_bytes'  => 500000,
			'key_salt'        => true,
		);
	}

	public function test_healthy_redis_dropin_is_ok(): void {
		$f = ObjectCacheCheck::evaluate( $this->in() );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertSame( 'redis-cache', $f->evidence['provider'] );
		$this->assertStringContainsString( 'backend connected, server Redis 7.4.1', $f->summary );
	}

	public function test_disconnected_backend_fails(): void {
		$this->assertSame( Finding::FAIL, ObjectCacheCheck::evaluate( $this->in( array( 'connected' => false ) ) )->status );
	}

	public function test_dropin_older_than_plugin_warns(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'header' => array( 'name' => 'Redis Object Cache Drop-In', 'version' => '2.5.0' ) ) ) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'Drop-in version 2.5.0 differs', $f->summary );
	}

	public function test_dropin_without_its_plugin_warns(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'plugin' => null ) ) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'plugin is not installed', $f->summary );
	}

	public function test_memcached_with_alloptions_over_item_limit_warns(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'header' => array( 'name' => 'Memcached', 'version' => '' ), 'plugin' => null, 'connected' => null, 'autoload_bytes' => 2000000 ) ) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( '1 MiB item size', $f->summary );
	}

	public function test_missing_key_salt_is_a_note_not_a_warning(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'key_salt' => false ) ) );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertStringContainsString( 'WP_CACHE_KEY_SALT', $f->evidence['notes'][0] );
	}

	public function test_dropin_present_but_not_in_use_warns(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'in_use' => false ) ) );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'not using an external cache', $f->summary );
	}

	public function test_no_cache_warns(): void {
		$this->assertSame( Finding::WARN, ObjectCacheCheck::evaluate( $this->in( array( 'in_use' => false, 'dropin' => false, 'header' => null ) ) )->status );
	}

	public function test_unknown_state_is_unavailable(): void {
		$f = ObjectCacheCheck::evaluate( $this->in( array( 'in_use' => null ) ) );
		$this->assertSame( Finding::UNAVAILABLE, $f->status );
	}
}
