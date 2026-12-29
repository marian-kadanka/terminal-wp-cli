<?php
/** Where WP-CLI, PHP and mysqldump are looked for, and the command line made from them. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * TERMINAL_WP_CLI_PATH replaces the server's PATH with an empty folder, so that programs installed
 * on this computer are not found. Constants cannot be removed, hence the separate processes.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class SearchTest extends PluginTestCase {

	const PHP_FILE = "#!/usr/bin/env php\n<?php\n";

	/** Hides the programs of this computer and returns the only folder on the PATH. */
	private function empty_path() {
		$account = function_exists( 'posix_getpwuid' ) ? posix_getpwuid( posix_geteuid() )['dir'] : getenv( 'HOME' );
		if ( is_file( $account . '/bin/wp' ) ) {
			$this->markTestSkipped( 'The plugin would find ' . $account . '/bin/wp.' );
		}
		define( 'TERMINAL_WP_CLI_PATH', SANDBOX . '/path' );
		mkdir( TERMINAL_WP_CLI_PATH );
		return TERMINAL_WP_CLI_PATH;
	}

	public function test_order_in_which_wp_cli_is_found() {
		$path  = $this->empty_path();
		$above = SANDBOX . '/site';
		$found = [];
		// From the last place to the first: each new file must win over all the others.
		$places = [
			ABSPATH . 'wp',
			ABSPATH . 'wp-cli.phar',
			$above . '/wp-cli.phar',
			self::PLUGIN . '/wp-cli.phar',
			$above . '/bin/wp',
			$path . '/wp',
			ABSPATH . 'wp-content/uploads/terminal-wp-cli/wp-cli.phar',
		];
		$this->assertSame( '', $this->call( 'wpcli' )['path'] );
		foreach ( $places as $place ) {
			$this->create( $place, self::PHP_FILE, 0755 );
			$found[] = $this->call( 'wpcli' )['path'];
		}
		$this->assertSame( $places, $found );

		define( 'TERMINAL_WP_CLI_PHAR', '/set/in/wp-config' );
		$this->assertSame( '/set/in/wp-config', $this->call( 'wpcli' )['path'] );
	}

	public function test_a_manually_placed_file_must_be_a_php_file() {
		$this->empty_path();
		$this->create( ABSPATH . 'wp', "#!/bin/sh\necho no\n", 0755 );
		$this->create( ABSPATH . 'wp-cli.phar', 'not PHP' );
		$this->assertSame( '', $this->call( 'wpcli' )['path'] );
	}

	public function test_the_wp_command_of_the_host_must_be_executable() {
		$path = $this->empty_path();
		$this->create( $path . '/wp', self::PHP_FILE, 0644 );
		$next = $this->create( SANDBOX . '/site/bin/wp', self::PHP_FILE, 0755 );
		$this->assertSame( $next, $this->call( 'wpcli' )['path'] );
	}

	public function test_a_wp_command_only_the_shell_can_see() {
		$this->empty_path();
		$GLOBALS['wp']['transients']['terminal_wp_cli_host_wp'] = '/hidden/by/open_basedir/wp';
		$this->assertSame( '/hidden/by/open_basedir/wp', $this->call( 'wpcli' )['path'] );
	}

	public function test_php_files_are_recognised_by_their_first_line() {
		$cases = [
			"#!/usr/bin/env php\n<?php"      => true,
			'<?php echo 1;'                  => true,
			"#!/usr/local/bin/php8.3\n<?php" => true,
			"#!/usr/bin/env php"             => true,
			"#!/bin/sh\nphp wp-cli.phar"     => false,
			"#!/bin/sh /home/php/x\n"        => false,
			"\x7fELF"                        => false,
			''                               => false,
		];
		foreach ( $cases as $content => $expected ) {
			$this->assertSame( $expected, $this->call( 'is_php_file', $this->create( SANDBOX . '/tmp/file', $content ) ), $content );
		}
		$this->assertFalse( $this->call( 'is_php_file', SANDBOX . '/missing' ) );
	}

	public function test_php_program() {
		$path     = $this->empty_path();
		$own      = '/usr/php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/bin/php';
		$fallback = is_executable( PHP_BINDIR . '/php' ) ? PHP_BINDIR . '/php' : 'php';
		$this->assertSame( is_file( $own ) ? $own : $fallback, $this->call( 'php_bin' ) );

		$this->create( $path . '/php', '', 0755 );
		$this->assertSame( is_file( $own ) ? $own : $path . '/php', $this->call( 'php_bin' ) );

		define( 'TERMINAL_WP_CLI_PHP', '/set/in/wp-config' );
		$this->assertSame( '/set/in/wp-config', $this->call( 'php_bin' ) );
	}

	public function test_search_path() {
		$standard = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
		$this->assertSame( $standard, $this->call( 'child_path', '' ) );
		$this->assertSame( '/opt/x:/usr/bin:/usr/local/sbin:/usr/local/bin:/usr/sbin:/sbin:/bin', $this->call( 'child_path', '/opt/x::/usr/bin' ) );
		$this->assertSame( $standard . ':' . rtrim( ABSPATH, '/' ), $this->call( 'child_path', '', true ) );
	}

	public function test_command_line() {
		define( 'TERMINAL_WP_CLI_PHP', '/the/php' );
		define( 'TERMINAL_WP_CLI_PHAR', $this->create( SANDBOX . '/tmp/wp-cli.phar', self::PHP_FILE ) );
		$start = [ '/the/php', '-d', 'memory_limit=-1', TERMINAL_WP_CLI_PHAR ];
		$strip = function ( array $argv ) {   // Added only on PHP built with --enable-sigchild.
			return array_values( array_diff( $argv, [ '--require=' . self::PLUGIN . '/runner.php' ] ) );
		};
		$this->assertSame(
			array_merge( $start, [ 'plugin', 'list', '--path=' . rtrim( ABSPATH, '/' ) ] ),
			$strip( $this->call( 'build_argv', [ 'plugin', 'list' ] ) )
		);
		$this->assertSame(
			array_merge( $start, [ 'plugin', 'list', '--path=/other' ] ),
			$strip( $this->call( 'build_argv', [ 'plugin', 'list', '--path=/other' ] ) )
		);
	}

	public function test_a_wp_command_that_is_not_php_is_started_directly() {
		$wrapper = $this->create( SANDBOX . '/tmp/wp', "#!/bin/sh\n", 0755 );
		$this->assertSame( $wrapper, $this->call( 'wpcli_prefix', $wrapper )[0] );
	}

	public function test_mysqldump_replaces_a_missing_mariadb_dump() {
		$path    = $this->empty_path();
		$require = '--require=' . self::PLUGIN . '/use-mysqldump.php';
		define( 'TERMINAL_WP_CLI_PHAR', '/some/wp' );
		$this->assertContains( $require, $this->call( 'build_argv', [ 'db', 'export' ] ) );
		$this->assertNotContains( $require, $this->call( 'build_argv', [ 'plugin', 'list' ] ) );

		$this->create( $path . '/mariadb-dump', "#!/bin/sh\nexit 0\n", 0755 );
		$this->assertNotContains( $require, $this->call( 'build_argv', [ 'db', 'export' ] ) );
	}

	public function test_wp_cli_does_not_see_mariadb() {
		define( 'WP_CLI', true );
		require self::PLUGIN . '/use-mysqldump.php';
		$this->assertFalse( \WP_CLI\Utils\strpos( 'mysql Ver 15.1 Distrib 10.3-MariaDB', 'MariaDB' ) );
		$this->assertSame( 6, \WP_CLI\Utils\strpos( 'mysql Ver', 'Ver' ) );
		$this->assertSame( 2, \WP_CLI\Utils\strpos( 'aaa', 'a', 2 ) );
	}
}
