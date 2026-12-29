<?php
/** The page in wp-admin. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class PageTest extends PluginTestCase {

	/**
	 * Returns the page's HTML.
	 *
	 * @param array  $post   Fields of the submitted form; none when the page is only opened.
	 * @param string $action Action the form's nonce was made for.
	 * @return string
	 */
	private function page( array $post = [], $action = '' ) {
		$_POST    = $post;
		$_REQUEST = $post + [ '_wpnonce' => 'nonce-' . $action ];
		ob_start();
		$this->call( 'page' );
		return ob_get_clean();
	}

	public function test_warns_about_a_public_log() {
		$this->assertStringNotContainsString( 'notice-warning', $this->page() );

		ini_set( 'error_log', SANDBOX . '/site/<b>.log' );
		$_SERVER['DOCUMENT_ROOT'] = SANDBOX . '/site';
		$html                     = $this->page();
		unset( $_SERVER['DOCUMENT_ROOT'] );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( '<code>' . SANDBOX . '/site/&lt;b&gt;.log</code>', $html );
	}

	public function test_deletes_a_file() {
		$file = $this->create( ABSPATH . 'a b.sql' );
		$html = $this->page( [ 'wpcli_delete' => 'a%20b.sql' ], 'terminal_wp_cli_delete' );
		$this->assertStringContainsString( 'Deleted: a b.sql', $html );
		$this->assertFileDoesNotExist( $file );
		$this->assertCount( 1, preg_grep( '/event="delete".*file="a b.sql" result="deleted"/', $this->log_lines() ) );
	}

	public function test_does_not_delete_protected_files() {
		$config = $this->create( ABSPATH . 'wp-config.php' );
		$this->create_link( $config, ABSPATH . 'innocent.txt' );
		foreach ( [ 'wp-config.php', 'innocent.txt' ] as $name ) {
			$html = $this->page( [ 'wpcli_delete' => $name ], 'terminal_wp_cli_delete' );
			$this->assertStringContainsString( 'Protected file, not deleted: ' . $name, $html );
		}
		$this->assertFileExists( $config );
		$this->assertTrue( is_link( ABSPATH . 'innocent.txt' ) );
	}

	public function test_file_names_and_commands_cannot_add_html() {
		$this->create( ABSPATH . 'wp-cli.phar', '<?php' );
		$this->create( ABSPATH . '<img src=x onerror=alert(1)>\'".txt' );
		$html = $this->page( [ 'wpcli_command' => '"><script>alert(1)</script> \'' ], 'terminal_wp_cli_run' );
		$this->assertStringContainsString( 'Unbalanced', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}
}
