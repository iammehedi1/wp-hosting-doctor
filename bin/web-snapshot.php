<?php
/**
 * Prints the web SAPI's PHP version, memory_limit and OPcache state as JSON for
 * `wp hosting doctor --web-snapshot=<file>`. Run it through PHP-FPM, never from a web root:
 *
 *   SCRIPT_FILENAME=/abs/path/bin/web-snapshot.php REQUEST_METHOD=GET \
 *     cgi-fcgi -bind -connect /run/php/php8.3-fpm.sock > web.json
 *
 * Read-only: opcache_get_status(false) excludes the per-script list, and only ini directives are
 * copied from opcache_get_configuration() (the blacklist of paths is dropped).
 */
// Refuse HTTP requests: this file is meant for a local FastCGI call, not a public URL.
if ( isset( $_SERVER['REMOTE_ADDR'] ) ) {
	http_response_code( 403 );
	exit;
}
header( 'Content-Type: application/json' );
$loaded = extension_loaded( 'Zend OPcache' );
$config = $loaded && function_exists( 'opcache_get_configuration' ) ? opcache_get_configuration() : false;
$status = $loaded && function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false;
echo json_encode(
	array(
		'wp_hosting_doctor_snapshot' => 1,
		'generated_at'               => time(),
		'php_version'                => PHP_VERSION,
		'sapi'                       => PHP_SAPI,
		'memory_limit'               => ini_get( 'memory_limit' ),
		'opcache_loaded'             => $loaded,
		'opcache_config'             => is_array( $config ) ? $config['directives'] : null,
		'opcache_status'             => is_array( $status ) ? $status : null,
	),
	JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
), "\n";
