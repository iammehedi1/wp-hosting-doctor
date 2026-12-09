<?php
// Registers `wp hosting doctor` when loaded by WP-CLI; a no-op anywhere else (e.g. PHPUnit).
if ( ! class_exists( 'WP_CLI' ) ) {
	return;
}

WP_CLI::add_command( 'hosting doctor', \HostingDoctor\Command::class );
