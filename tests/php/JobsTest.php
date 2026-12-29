<?php
/** Background jobs, with a small PHP script in place of WP-CLI. */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * Separate processes, because TERMINAL_WP_CLI_PHAR is a constant.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class JobsTest extends PluginTestCase {

	/** Prints what it was given; `exit <n>` ends with that code, `sleep` runs until it is stopped. */
	const WP_CLI = <<<'PHP'
#!/usr/bin/env php
<?php
array_shift( $argv );
if ( 'exit' === $argv[0] ) {
	fwrite( STDERR, "Error: failed\n" );
	exit( (int) $argv[1] );
}
if ( 'sleep' === $argv[0] ) {
	passthru( 'sleep 30' );
}
echo json_encode( [ 'args' => $argv, 'dir' => getcwd(), 'shell_pipe' => getenv( 'SHELL_PIPE' ), 'columns' => getenv( 'COLUMNS' ) ] );
PHP;

	protected function setUp(): void {
		parent::setUp();
		define( 'TERMINAL_WP_CLI_PHAR', $this->create( SANDBOX . '/wp-cli.phar', self::WP_CLI ) );
	}

	/**
	 * Starts a command and returns the folder with its output.
	 *
	 * @param string ...$args Arguments as typed.
	 * @return string
	 */
	private function start( ...$args ) {
		$job = $this->call( 'start_job', $args );
		$this->assertTrue( $job['ok'], $job['error'] );
		$_REQUEST = [ 'job' => $job['job'], '_wpnonce' => 'nonce-terminal_wp_cli_job' ];
		return $this->call( 'job_dir', $job['job'] );
	}

	/**
	 * Sends one of the requests the page's script sends.
	 *
	 * @param string $method ajax_poll or ajax_stop.
	 * @param array  $fields Request fields besides the job and the nonce.
	 * @return Response
	 */
	private function request( $method, array $fields = [] ) {
		$_REQUEST = $fields + $_REQUEST;
		$level    = ob_get_level();
		try {
			$this->call( $method );
		} catch ( Response $response ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			return $response;
		}
		$this->fail( $method . '() sent no response.' );
	}

	/** Waits for the end of the command. */
	private function wait_for_exit( $dir ) {
		$this->wait_until( function () use ( $dir ) {
			return is_file( $dir . '/exit' );
		} );
	}

	public function test_output_arguments_and_terminal_settings() {
		$dir = $this->start( 'option', 'update', 'a', "it's; <b>" );
		$this->wait_for_exit( $dir );
		$sent = $this->request( 'ajax_poll', [ 'out' => '0', 'err' => '0' ] )->data;
		$this->assertSame(
			[
				'args'       => [ 'option', 'update', 'a', "it's; <b>", '--path=' . rtrim( ABSPATH, '/' ) ],
				'dir'        => rtrim( ABSPATH, '/' ),
				'shell_pipe' => '0',
				'columns'    => '120',
			],
			json_decode( substr( $sent['out'], strpos( $sent['out'], '{' ) ), true )
		);
		$this->assertTrue( $sent['done'] );
		$this->assertSame( 0, $sent['exit'] );
		$this->assertStringContainsString( 'terminal-wp-cli-files', $sent['files'] );
	}

	public function test_only_new_output_is_sent() {
		$dir = $this->start( 'x' );
		$this->wait_for_exit( $dir );
		file_put_contents( $dir . '/stdout', 'first second' );
		$sent = $this->request( 'ajax_poll', [ 'out' => '6', 'err' => '0' ] )->data;
		$this->assertSame( [ 'second', 12 ], [ $sent['out'], $sent['out_off'] ] );
	}

	public function test_failed_command() {
		$dir = $this->start( 'exit', '7' );
		$this->wait_for_exit( $dir );
		$sent = $this->request( 'ajax_poll' )->data;
		$this->assertSame( 7, $sent['exit'] );
		$this->assertStringContainsString( 'Error: failed', $sent['err'] );
		$this->request( 'ajax_poll' );
		$this->assertCount( 1, preg_grep( '/event="run_end".*exit=7/', $this->log_lines() ) );
	}

	public function test_stop_ends_the_command_and_the_programs_it_started() {
		$dir = $this->start( 'sleep' );
		$pid = (int) file_get_contents( $dir . '/pid' );
		$children = function () use ( $pid ) {
			return trim( (string) shell_exec( 'ps -A -o ppid= -o pid= | awk \'$1 == ' . $pid . ' { print $2 }\'' ) );
		};
		$this->wait_until( function () use ( $children ) {
			return '' !== $children();
		} );
		$child = strtok( $children(), "\n" );
		$this->assertSame( 200, $this->request( 'ajax_stop' )->getCode() );
		$this->wait_for_exit( $dir );
		$this->assertSame( '143', file_get_contents( $dir . '/exit' ) );
		$this->wait_until( function () use ( $child ) {
			return '' === trim( (string) shell_exec( 'ps -o pid= -p ' . (int) $child ) );
		} );
		$this->assertSame( 'The job is not running.', $this->request( 'ajax_stop' )->getMessage() );
	}

	public function test_output_is_private_and_deleted_once_the_page_has_it() {
		$dir = $this->start( 'x', '--user_pass=secret' );
		$this->assertSame( 0700, fileperms( $dir ) & 0777 );
		$this->assertSame( 0700, fileperms( dirname( $dir ) ) & 0777 );
		$this->assertStringNotContainsString( 'secret', file_get_contents( $dir . '/args.json' ) );
		$this->wait_for_exit( $dir );
		$this->request( 'ajax_poll', [ 'received' => '1' ] );
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertSame( 404, $this->request( 'ajax_poll' )->getCode() );
	}

	public function test_a_running_command_keeps_its_output() {
		$dir = $this->start( 'sleep' );
		$this->request( 'ajax_poll', [ 'received' => '1' ] );
		$this->assertDirectoryExists( $dir );
		touch( $dir, time() - 2 * DAY_IN_SECONDS );
		$this->call( 'cleanup_jobs' );
		$this->assertDirectoryExists( $dir );
		$this->request( 'ajax_stop' );
		$this->wait_for_exit( $dir );
	}

	public function test_clean_up_deletes_only_old_output() {
		$old = $this->start( 'x' );
		$new = $this->start( 'x' );
		$this->wait_for_exit( $old );
		$this->wait_for_exit( $new );
		usleep( 300000 );   // The runner releases its lock when it ends, just after writing "exit".
		touch( $old, time() - 2 * DAY_IN_SECONDS );
		$this->call( 'cleanup_jobs' );
		$this->assertDirectoryDoesNotExist( $old );
		$this->assertDirectoryExists( $new );
		$this->assertArrayHasKey( 'terminal_wp_cli_cleanup', $GLOBALS['wp']['scheduled'] );
	}

	/** In a shared /tmp another account could put a symlink where the plugin keeps its output. */
	public function test_does_not_use_a_folder_that_is_not_its_own() {
		$victim = SANDBOX . '/victim/' . str_repeat( 'a', 32 );
		$this->create( $victim . '/file' );
		touch( $victim, time() - 2 * DAY_IN_SECONDS );
		$this->create_link( dirname( $victim ), $this->call( 'jobs_dir' ) );

		$this->assertFalse( $this->call( 'start_job', [ 'x' ] )['ok'] );
		$this->assertSame( '', $this->call( 'job_dir', str_repeat( 'a', 32 ) ) );
		$this->call( 'cleanup_jobs' );
		$this->call( 'uninstall' );
		$this->assertFileExists( $victim . '/file' );
	}

	public function test_job_names_cannot_leave_the_folder() {
		$dir = $this->start( 'x' );
		foreach ( [ '', '..', '../' . basename( dirname( $dir ) ), strtoupper( basename( $dir ) ), basename( $dir ) . '/.' ] as $id ) {
			$this->assertSame( '', $this->call( 'job_dir', $id ), $id );
		}
		$this->wait_for_exit( $dir );
	}

	/** Used when no background job can be started. */
	public function test_command_inside_the_request() {
		$run = $this->call( 'run_proc_open', $this->call( 'build_argv', [ 'exit', '5' ] ) );
		$this->assertSame( 5, $run['code'] );
		$this->assertStringContainsString( 'Error: failed', $run['stderr'] );
	}
}
