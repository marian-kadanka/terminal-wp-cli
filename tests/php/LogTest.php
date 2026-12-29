<?php
/** The log: hidden passwords, one line per event, and where the lines go. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class LogTest extends PluginTestCase {

	/**
	 * @dataProvider secrets
	 * @param string[] $args     Arguments as typed.
	 * @param string[] $expected Arguments in the log.
	 */
	public function test_hides_passwords( array $args, array $expected ) {
		$this->assertSame( $expected, $this->call( 'redact', $args ) );
	}

	public function secrets() {
		$cases = [
			'config set'                     => [ [ 'config', 'set', 'DB_PASSWORD', 'secret' ], [ 'config', 'set', 'DB_PASSWORD', '***' ] ],
			'config set with options'        => [ [ '--skip-plugins', 'config', '--raw', 'set', 'A', '--type=constant', 'secret' ], [ '--skip-plugins', 'config', '--raw', 'set', 'A', '--type=constant', '***' ] ],
			'config set without a value'     => [ [ 'config', 'set', 'A' ], [ 'config', 'set', 'A' ] ],
			'config get'                     => [ [ 'config', 'get', 'A', 'B' ], [ 'config', 'get', 'A', 'B' ] ],
			'password with a line break'     => [ [ "--user_pass=a\nb" ], [ '--user_pass=***' ] ],
			'capital letters'                => [ [ '--USER_PASS=a' ], [ '--USER_PASS=***' ] ],
			'an option that is not a secret' => [ [ '--post_password_note=a', '--url=b' ], [ '--post_password_note=a', '--url=b' ] ],
		];
		foreach ( [ 'user_pass', 'user-pass', 'password', 'pass', 'dbpass', 'db_pass', 'admin_password' ] as $name ) {
			$cases[ $name ] = [ [ 'x', "--$name=secret" ], [ 'x', "--$name=***" ] ];
		}
		return $cases;
	}

	public function test_a_line_break_cannot_start_a_new_line() {
		$this->call( 'log', 'delete', [ 'file' => "a\nTerminal for WP-CLI: event=\"fake\"" ] );
		$lines = $this->log_lines();
		$this->assertCount( 1, $lines );
		$this->assertStringContainsString( 'event="delete" user="admin" user_id=1', $lines[0] );
		$this->assertStringContainsString( 'file="a\nTerminal for WP-CLI: event=\"fake\""', $lines[0] );
	}

	/** Such a file, for example wp-content/debug.log, can often be opened in a browser. */
	public function test_does_not_write_to_a_log_in_the_wordpress_folder() {
		$log  = $this->create( ABSPATH . 'wp-content/debug.log', '' );
		// The web server's log is STDERR on the command line, so this needs a process of its own.
		$code = <<<'PHP'
define( 'ABSPATH', $argv[1] );
require $argv[2];
require ABSPATH . 'wp-content/plugins/terminal-wp-cli/terminal-wp-cli.php';
ini_set( 'error_log', ABSPATH . 'wp-content/debug.log' );
Closure::bind( function () {
	Terminal_WP_CLI::log( 'run' );
}, null, Terminal_WP_CLI::class )();
PHP;
		$run  = $this->call( 'run_proc_open', [ PHP_BINARY, '-r', $code, '--', ABSPATH, __DIR__ . '/wordpress.php' ] );
		$this->assertStringContainsString( 'Terminal for WP-CLI: event="run"', $run['stderr'] );
		$this->assertSame( '', file_get_contents( $log ) );
	}

	/**
	 * @dataProvider logs
	 * @param string $error_log PHP's error_log setting; SITE stands for the folder above WordPress.
	 * @param string $web       The web server's public folder.
	 * @param string $expected  File named in the warning, '' for no warning.
	 */
	public function test_finds_a_log_in_the_public_folder( $error_log, $web, $expected ) {
		$site = SANDBOX . '/site';
		$cwd  = getcwd();
		chdir( ABSPATH . 'wp-admin' );   // Where the plugin's page runs.
		ini_set( 'error_log', str_replace( 'SITE', $site, $error_log ) );
		$_SERVER['DOCUMENT_ROOT'] = str_replace( 'SITE', $site, $web );
		$found                    = $this->call( 'public_log' );
		unset( $_SERVER['DOCUMENT_ROOT'] );
		chdir( $cwd );
		$this->assertSame( str_replace( 'SITE', $site, $expected ), $found );
	}

	public function logs() {
		return [
			'no setting'                              => [ '', 'SITE/public', '' ],
			'system log'                              => [ 'syslog', 'SITE/public', '' ],
			'name without a folder'                   => [ 'error_log', 'SITE/public', 'SITE/public/wp-admin/error_log' ],
			'name without a folder, no public folder' => [ 'error_log', '', 'SITE/public/wp-admin/error_log' ],
			'in the WordPress folder'                 => [ 'SITE/public/wp-content/debug.log', 'SITE/public', '' ],
			'next to WordPress in a subfolder'        => [ 'SITE/error.log', 'SITE', 'SITE/error.log' ],
			'above the public folder'                 => [ 'SITE/error.log', 'SITE/public', '' ],
			'public folder unknown'                   => [ 'SITE/error.log', '', '' ],
		];
	}

	public function test_is_inside() {
		$this->create( SANDBOX . '/site/www/file' );
		$this->create( SANDBOX . '/site/www-old/file' );
		$www = SANDBOX . '/site/www';
		$this->assertTrue( $this->call( 'is_inside', $www . '/missing.log', $www . '/' ) );
		$this->assertTrue( $this->call( 'is_inside', $www . '/file', SANDBOX ) );
		$this->assertFalse( $this->call( 'is_inside', SANDBOX . '/site/www-old/file', $www ), 'folder with a similar name' );
		$this->assertFalse( $this->call( 'is_inside', $www . '/../www-old/file', $www ), 'path with ..' );
		$this->assertFalse( $this->call( 'is_inside', getcwd() . '/file', '' ), 'unknown folder' );
		$this->assertFalse( $this->call( 'is_inside', '', $www ), 'no file' );
	}
}
