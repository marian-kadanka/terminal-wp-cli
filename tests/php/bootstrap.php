<?php
/**
 * Prepares the PHP tests: builds a temporary WordPress folder, copies the plugin into it and
 * loads it with the stand-ins from wordpress.php. Neither WordPress nor a database is needed.
 *
 *   cd tests && composer install && composer test
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

// Tests that define constants run in a PHP process of their own, which loads this file again.
$sandbox = realpath( sys_get_temp_dir() ) . '/twpcli-tests-' . bin2hex( random_bytes( 6 ) );
$plugin  = $sandbox . '/site/public/wp-content/plugins/terminal-wp-cli';
mkdir( $plugin, 0700, true );
mkdir( $sandbox . '/site/public/wp-admin' );
mkdir( $sandbox . '/tmp' );
foreach ( [ 'terminal-wp-cli.php', 'runner.php', 'use-mysqldump.php' ] as $file ) {
	copy( dirname( __DIR__, 2 ) . '/' . $file, $plugin . '/' . $file );
}

define( 'SANDBOX', $sandbox );
define( 'ABSPATH', $sandbox . '/site/public/' );

register_shutdown_function( function () use ( $sandbox ) {
	remove_folder( $sandbox );
} );

require __DIR__ . '/wordpress.php';
require __DIR__ . '/PluginTestCase.php';
require $plugin . '/terminal-wp-cli.php';
