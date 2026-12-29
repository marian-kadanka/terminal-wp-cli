<?php
/**
 * Base of all PHP tests: resets the stand-ins and the temporary WordPress folder, and calls the
 * plugin's private methods.
 */

use PHPUnit\Framework\TestCase;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * Deletes a folder with everything in it. Symlinks are deleted, not followed.
 *
 * @param string $dir Folder; one that does not exist is ignored.
 */
function remove_folder( $dir ) {
	foreach ( is_dir( $dir ) ? array_diff( scandir( $dir ), [ '.', '..' ] ) : [] as $name ) {
		$path = $dir . '/' . $name;
		is_dir( $path ) && ! is_link( $path ) ? remove_folder( $path ) : unlink( $path );
	}
	if ( is_dir( $dir ) ) {
		rmdir( $dir );
	}
}

abstract class PluginTestCase extends TestCase {

	/** The plugin's folder in the temporary WordPress. */
	const PLUGIN = ABSPATH . 'wp-content/plugins/terminal-wp-cli';

	/** @var string[] Files and folders to delete after the test. */
	private $created = [];

	/** @var string|false PHP's error_log setting before the test. */
	private $error_log;

	protected function setUp(): void {
		$GLOBALS['wp']   = wp_defaults();
		$this->error_log = ini_get( 'error_log' );
		ini_set( 'error_log', SANDBOX . '/php.log' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', (string) $this->error_log );
		foreach ( array_merge( $this->created, [ SANDBOX . '/php.log' ] ) as $path ) {
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				remove_folder( $path );
			} elseif ( is_file( $path ) || is_link( $path ) ) {
				unlink( $path );
			}
		}
		remove_folder( SANDBOX . '/tmp' );
		mkdir( SANDBOX . '/tmp' );
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
	}

	/**
	 * Calls a private or public method of the plugin.
	 *
	 * @param string $method  Name of the method.
	 * @param mixed  ...$args Its arguments.
	 * @return mixed What the method returns.
	 */
	protected function call( $method, ...$args ) {
		$call = function () use ( $method, $args ) {
			return Terminal_WP_CLI::$method( ...$args );
		};
		return Closure::bind( $call, null, Terminal_WP_CLI::class )();
	}

	/**
	 * Creates a file that is deleted after the test.
	 *
	 * @param string $path    Absolute path; missing folders are created and stay.
	 * @param string $content Content of the file.
	 * @param int    $mode    Permissions, 0755 for a program.
	 * @return string The path.
	 */
	protected function create( $path, $content = 'x', $mode = 0644 ) {
		if ( ! is_dir( dirname( $path ) ) ) {
			mkdir( dirname( $path ), 0755, true );
		}
		file_put_contents( $path, $content );
		chmod( $path, $mode );
		$this->created[] = $path;
		return $path;
	}

	/**
	 * Creates a symlink that is deleted after the test.
	 *
	 * @param string $target Path it points to.
	 * @param string $path   Absolute path of the symlink.
	 */
	protected function create_link( $target, $path ) {
		symlink( $target, $path );
		$this->created[] = $path;
	}

	/** Lines the plugin has written to the log during the test. */
	protected function log_lines() {
		return is_file( SANDBOX . '/php.log' ) ? file( SANDBOX . '/php.log', FILE_IGNORE_NEW_LINES ) : [];
	}

	/**
	 * Waits until a condition is met, for at most 10 seconds.
	 *
	 * @param callable $condition Returns true when the wait is over.
	 */
	protected function wait_until( callable $condition ) {
		for ( $i = 0; $i < 200 && ! $condition(); $i++ ) {
			usleep( 50000 );
			clearstatcache();
		}
		$this->assertTrue( $condition(), 'Nothing happened within 10 seconds.' );
	}
}
