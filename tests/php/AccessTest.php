<?php
/** Who may use the plugin. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class AccessTest extends PluginTestCase {

	/**
	 * @dataProvider users
	 * @param bool  $expected Whether the user may use the plugin.
	 * @param array $user     What differs from a logged-in administrator of a single site.
	 */
	public function test_who_is_allowed( $expected, array $user ) {
		$GLOBALS['wp'] = $user + $GLOBALS['wp'];
		$this->assertSame( $expected, $this->call( 'allowed' ) );
	}

	public function users() {
		return [
			'administrator'                                => [ true, [] ],
			'visitor'                                      => [ false, [ 'logged_in' => false ] ],
			'editor given the capabilities'                => [ false, [ 'roles' => [ 'editor' ] ] ],
			'administrator who may not install plugins'    => [ false, [ 'capabilities' => [ 'manage_options' ] ] ],
			'administrator who may not change settings'    => [ false, [ 'capabilities' => [ 'install_plugins' ] ] ],
			'multisite: administrator of a site'           => [ false, [ 'multisite' => true ] ],
			'multisite: super administrator'               => [ true, [ 'multisite' => true, 'super_admin' => true, 'roles' => [] ] ],
			'multisite: super administrator, no installing' => [ false, [ 'multisite' => true, 'super_admin' => true, 'capabilities' => [] ] ],
		];
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_nobody_when_file_changes_are_disabled() {
		define( 'DISALLOW_FILE_MODS', true );
		$this->assertFalse( $this->call( 'allowed' ) );
	}

	public function test_refused_requests_are_stopped_and_logged() {
		$GLOBALS['wp']['logged_in'] = false;
		foreach ( [ 'page', 'download', 'ajax_poll', 'ajax_stop' ] as $method ) {
			try {
				$this->call( $method );
				$this->fail( $method . '() let a visitor in.' );
			} catch ( Response $response ) {
				$this->assertSame( 403, $response->getCode(), $method );
			}
		}
		$this->assertCount( 4, preg_grep( '/event="forbidden"/', $this->log_lines() ) );
	}

	public function test_requests_without_a_valid_nonce_are_stopped_and_logged() {
		$this->create( ABSPATH . 'backup.sql' );
		$requests = [
			[ 'page', [ 'wpcli_command' => 'plugin list' ] ],
			[ 'page', [ 'wpcli_delete' => 'backup.sql' ] ],
			[ 'page', [ 'terminal_wp_cli_install' => '1' ] ],
			[ 'download', [ 'file' => 'backup.sql' ] ],
			[ 'ajax_poll', [] ],
			[ 'ajax_stop', [] ],
		];
		foreach ( $requests as list( $method, $fields ) ) {
			$_GET     = $fields;
			$_POST    = $fields;
			$_REQUEST = $fields + [ '_wpnonce' => 'nonce-another_action' ];
			$level    = ob_get_level();
			try {
				ob_start();
				$this->call( $method );
				$this->fail( $method . '() accepted a wrong nonce.' );
			} catch ( Response $response ) {
				$this->assertSame( 403, $response->getCode(), $method );
			} finally {
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
			}
		}
		$this->assertCount( count( $requests ), preg_grep( '/event="bad_nonce"/', $this->log_lines() ) );
		$this->assertFileExists( ABSPATH . 'backup.sql' );
	}
}
