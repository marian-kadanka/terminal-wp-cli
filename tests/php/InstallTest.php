<?php
/** The "Download WP-CLI" button and the clean-up when the plugin is deleted. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class InstallTest extends PluginTestCase {

	/** Stands for the official file; prints a version, as `wp --version` does. */
	const PHAR = "#!/usr/bin/env php\n<?php echo 'WP-CLI 9.9';\n";

	const FOLDER = ABSPATH . 'wp-content/uploads/terminal-wp-cli';

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['wp']['download'] = self::PHAR;
		$GLOBALS['wp']['checksum'] = [ 'code' => 200, 'body' => hash( 'sha512', self::PHAR ) . "  wp-cli.phar\n" ];
	}

	protected function tearDown(): void {
		remove_folder( self::FOLDER );
		parent::tearDown();
	}

	public function test_installs_a_file_with_the_right_checksum() {
		$result = $this->call( 'install_phar' );
		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertStringContainsString( 'WP-CLI 9.9', $result['message'] );
		$this->assertStringEqualsFile( self::FOLDER . '/wp-cli.phar', self::PHAR );
		$this->assertSame( [ '.', '..', 'index.php', 'wp-cli.phar' ], scandir( self::FOLDER ) );
		$this->assertSame( [ '.', '..' ], scandir( SANDBOX . '/tmp' ) );
	}

	/**
	 * @dataProvider failures
	 * @param string $message Part of the message shown to the user.
	 * @param array  $wp      What differs from a correct download.
	 */
	public function test_keeps_the_old_file_when_something_is_wrong( $message, array $wp ) {
		$this->create( self::FOLDER . '/wp-cli.phar', 'old' );
		$GLOBALS['wp'] = $wp + $GLOBALS['wp'];
		$result        = $this->call( 'install_phar' );
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( $message, $result['message'] );
		$this->assertStringEqualsFile( self::FOLDER . '/wp-cli.phar', 'old' );
		$this->assertSame( [ '.', '..' ], scandir( SANDBOX . '/tmp' ) );
	}

	public function failures() {
		return [
			'no connection'             => [ 'No connection', [ 'download' => null ] ],
			'changed file'              => [ 'does not match', [ 'download' => self::PHAR . '#' ] ],
			'no checksum'               => [ 'Could not get', [ 'checksum' => [ 'code' => 404, 'body' => 'Not Found' ] ] ],
			'checksum in an error page' => [ 'Could not get', [ 'checksum' => [ 'code' => 500, 'body' => hash( 'sha512', self::PHAR ) ] ] ],
			'empty checksum'            => [ 'Could not get', [ 'checksum' => [ 'code' => 200, 'body' => '' ] ] ],
		];
	}

	public function test_uninstall_deletes_its_folders_and_follows_no_symlinks() {
		$other = $this->create( SANDBOX . '/other/file' );
		$this->create( self::FOLDER . '/wp-cli.phar' );
		$this->create( self::FOLDER . '/sub/file' );
		$this->create_link( dirname( $other ), self::FOLDER . '/link' );
		$jobs = $this->call( 'jobs_dir' );
		$this->create( $jobs . '/' . str_repeat( 'a', 32 ) . '/stdout' );
		$GLOBALS['wp']['scheduled']['terminal_wp_cli_cleanup'] = 1;

		$this->call( 'uninstall' );
		$this->assertDirectoryDoesNotExist( self::FOLDER );
		$this->assertDirectoryDoesNotExist( $jobs );
		$this->assertFileExists( $other );
		$this->assertSame( [], $GLOBALS['wp']['scheduled'] );
	}
}
