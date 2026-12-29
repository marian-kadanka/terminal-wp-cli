<?php
/** Files listed on the page: which can be downloaded and which can be deleted. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class FilesTest extends PluginTestCase {

	public function test_accepts_only_files_directly_in_the_wordpress_folder() {
		$file = $this->create( ABSPATH . 'backup.sql' );
		$this->create( SANDBOX . '/site/secret.txt' );
		$this->create_link( SANDBOX . '/site/secret.txt', ABSPATH . 'outside.txt' );
		$this->create_link( $file, ABSPATH . 'inside.sql' );

		$this->assertSame( $file, $this->call( 'resolve_file', 'backup.sql' ) );
		$this->assertSame( $file, $this->call( 'resolve_file', 'inside.sql' ) );
		foreach ( [ '', '.', '..', '../secret.txt', 'wp-content/../backup.sql', ABSPATH . 'backup.sql', 'wp-content', 'missing.sql', "backup.sql\0", 'outside.txt' ] as $name ) {
			$this->assertFalse( $this->call( 'resolve_file', $name ), json_encode( $name ) );
		}
	}

	public function test_protects_wordpress_and_server_files() {
		foreach ( [ 'index.php', 'xmlrpc.php', 'license.txt', 'readme.html', '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config', 'wordfence-waf.php', 'wp-config.php', 'wp-login.php', 'WP-Config.PHP', 'Index.php' ] as $name ) {
			$this->assertTrue( $this->call( 'is_protected', $name ), $name );
		}
		foreach ( [ 'backup.sql', 'wp-cli.phar', 'wp-config.php.bak', 'my-wp-config.php', 'info.php' ] as $name ) {
			$this->assertFalse( $this->call( 'is_protected', $name ), $name );
		}
	}

	public function test_list_is_newest_first_and_marks_protected_files() {
		touch( $this->create( ABSPATH . 'wp-config.php' ), 1000 );
		touch( $this->create( ABSPATH . 'new.sql', '12345' ), 3000 );
		touch( $this->create( ABSPATH . 'old.sql' ), 2000 );
		$this->create( SANDBOX . '/site/secret.txt' );
		$this->create_link( SANDBOX . '/site/secret.txt', ABSPATH . 'outside.txt' );

		$this->assertSame(
			[
				[ 'name' => 'new.sql', 'size' => 5, 'mtime' => 3000, 'protected' => false ],
				[ 'name' => 'old.sql', 'size' => 1, 'mtime' => 2000, 'protected' => false ],
				[ 'name' => 'wp-config.php', 'size' => 1, 'mtime' => 1000, 'protected' => true ],
			],
			$this->call( 'list_files' )
		);
	}

	public function test_a_symlink_to_a_protected_file_is_protected() {
		$this->create( ABSPATH . 'wp-config.php' );
		$this->create_link( ABSPATH . 'wp-config.php', ABSPATH . 'innocent.txt' );
		foreach ( $this->call( 'list_files' ) as $file ) {
			$this->assertTrue( $file['protected'], $file['name'] );
		}
	}
}
