<?php
/** Environment variables of the programs the plugin starts. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

class EnvironmentTest extends PluginTestCase {

	/** Variables set for this test. */
	const VARIABLES = [ 'PHPRC=/site/php.ini', 'HTTP_COOKIE=wordpress_sec_x=secret', 'HTTP_HOST=example.com', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION=x', 'MY_HTTP_PROXY=kept' ];

	protected function setUp(): void {
		parent::setUp();
		array_map( 'putenv', self::VARIABLES );
	}

	protected function tearDown(): void {
		foreach ( self::VARIABLES as $variable ) {
			putenv( strtok( $variable, '=' ) );
		}
		parent::tearDown();
	}

	public function test_commands_get_no_request_headers_and_no_phprc() {
		$env = $this->call( 'child_env' );
		$this->assertSame( [], preg_grep( '/COOKIE|HTTP_HOST|AUTHORIZATION|PHPRC/', array_keys( $env ) ) );
		$this->assertSame( 'kept', $env['MY_HTTP_PROXY'] );
		$this->assertStringEndsWith( ':' . rtrim( ABSPATH, '/' ), $env['PATH'] );
	}

	/** proc_open() and popen() must give a command the same folder, PATH and exit code. */
	public function test_both_ways_of_starting_a_program() {
		$program = [ '/bin/sh', '-c', 'pwd; echo "$PATH"; echo "[$PHPRC]"; echo "$1"; exit 3', 'sh', "it's \$HOME;" ];
		$path    = getenv( 'PATH' );
		$folder  = getcwd();
		$expected = rtrim( ABSPATH, '/' ) . "\n" . $this->call( 'child_env' )['PATH'] . "\n[]\nit's \$HOME;\n";
		foreach ( [ 'run_proc_open', 'run_popen' ] as $method ) {
			$run = $this->call( $method, $program );
			$this->assertSame( $expected, $run['stdout'], $method );
			$this->assertSame( 3, $run['code'], $method );
		}
		$this->assertSame( $path, getenv( 'PATH' ) );
		$this->assertSame( '/site/php.ini', getenv( 'PHPRC' ) );
		$this->assertSame( $folder, getcwd() );
	}

	public function test_a_program_that_does_not_exist() {
		$run = $this->call( 'run_proc_open', [ '/missing/program' ] );
		// PHP 8.3 and later report the failure, older versions end with exit code 127.
		$this->assertTrue( ! $run['started'] || 127 === $run['code'] );
	}
}
