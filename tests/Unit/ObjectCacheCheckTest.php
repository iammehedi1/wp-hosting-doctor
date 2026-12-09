<?php
namespace HostingDoctor\Tests;

use HostingDoctor\Checks\ObjectCacheCheck;
use HostingDoctor\Finding;
use PHPUnit\Framework\TestCase;

final class ObjectCacheCheckTest extends TestCase {
	public function test_in_use_is_ok(): void {
		$f = ObjectCacheCheck::evaluate( true, true, 'Redis_Object_Cache' );
		$this->assertSame( Finding::OK, $f->status );
		$this->assertStringContainsString( 'Redis_Object_Cache', $f->summary );
	}

	public function test_dropin_present_but_not_in_use_warns(): void {
		$f = ObjectCacheCheck::evaluate( false, true, 'WP_Object_Cache' );
		$this->assertSame( Finding::WARN, $f->status );
		$this->assertStringContainsString( 'drop-in exists', $f->summary );
	}

	public function test_no_cache_warns(): void {
		$this->assertSame( Finding::WARN, ObjectCacheCheck::evaluate( false, false, 'WP_Object_Cache' )->status );
	}

	public function test_unknown_state_is_unavailable(): void {
		$f = ObjectCacheCheck::evaluate( null, null, null );
		$this->assertSame( Finding::UNAVAILABLE, $f->status );
		$this->assertNull( $f->evidence['external_object_cache'] );
	}
}
