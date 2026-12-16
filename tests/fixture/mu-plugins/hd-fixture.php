<?php
/**
 * Plugin Name: HD Fixture callbacks
 * Description: Action Scheduler callbacks for the disposable CI fixture. Never install on a real site.
 */
// Fails like a real webhook integration. The message carries a sentinel that must never reach doctor output.
add_action( 'hd_fixture_webhook_delivery', static function () {
	throw new Exception( 'HD-FIXTURE-SECRET delivery to customer@example.test returned HTTP 500' );
} );
add_action( 'hd_fixture_recurring_report', static function () {
	throw new Exception( 'HD-FIXTURE-SECRET report export failed' );
} );
add_action( 'hd_fixture_ok_job', '__return_null' );
// hd_fixture_removed_plugin_hook deliberately has no callback: it models a deactivated plugin.
