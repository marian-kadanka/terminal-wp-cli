<?php
/**
 * Terminal for WP-CLI – background job runner (command line only).
 *
 * Started by the plugin with the PHP CLI binary, so a long WP-CLI command is not
 * limited by the web server's request timeout:
 *
 *   php runner.php spawn <job dir> -- <wp-cli command line...>
 *
 * "spawn" starts a second copy of this script in "run" mode and exits at once. The
 * plugin waits for that quick exit, so no zombie process is left behind, and the "run"
 * copy carries on independently of the web request.
 *
 * "run" starts the WP-CLI command with its output going to files in the job folder:
 *   pid     process ID of the WP-CLI command (used by the Stop button)
 *   stdout  standard output
 *   stderr  error output
 *   exit    exit code, written when the command has finished
 *   lock    locked while the command runs, so that the plugin does not delete the folder
 *
 * On PHP built with --enable-sigchild, the plugin also has WP-CLI load this file before
 * the command (its --require option), only for the exit code fix below.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit; // Never runs from a web request.
}

/*
 * Makes exit codes work on PHP built with --enable-sigchild (e.g. OVH shared hosting).
 *
 * The problem: when a program started by PHP ends, the system keeps its exit code until
 * PHP asks for it, and it can be asked for only once. The system also sends PHP the signal
 * SIGCHLD, which does nothing by default; PHP asks for the exit code later, in proc_close()
 * or proc_get_status(). PHP built with --enable-sigchild instead runs a function of its own
 * on that signal (sigchld_handler() in php-src main/main.c). It asks for the exit codes of
 * all ended programs and throws them away: waitpid( -1, NULL, WNOHANG ), where NULL means
 * "do not return the exit code". proc_close() and proc_get_status() then find nothing and
 * report -1, even when the program succeeded.
 *
 * What breaks: WP-CLI 3 runs `which mysqldump` and `mysqldump --version` and accepts only
 * exit code 0, so `wp db export` stops with "The mysqldump or mariadb-dump binary is not
 * available" although the program is there. WP-CLI 2.12 does not check this, but takes
 * MariaDB's tools for MySQL's. This runner would report exit code -1 for commands that
 * succeeded.
 *
 * The fix: give SIGCHLD back its default handling, as on any other PHP. PHP has no setting
 * for this. pcntl_signal() can do it, but pcntl is an optional extension; where it is
 * missing, the C function behind it, signal(), is called through the FFI extension. FFI is
 * by default allowed on the command line and refused in normal web requests. With neither
 * extension, everything stays as it was. PHP's own exec() does the same around each program
 * it starts (php-src ext/standard/exec.c); proc_open() does not.
 *
 * What it affects: only this command line process, which is this runner or WP-CLI, never
 * the web server's PHP. PHP's function exists to clear ended programs nobody asks about
 * from the process list, which matters in a web server running for weeks. Here the system
 * clears them when this process ends.
 */
( function () {
	if ( ! function_exists( 'phpinfo' ) ) {
		return;
	}
	// The build options are shown only by phpinfo().
	ob_start();
	phpinfo( INFO_GENERAL );
	if ( false === strpos( (string) ob_get_clean(), '--enable-sigchild' ) ) {
		return;
	}
	if ( function_exists( 'pcntl_signal' ) ) {
		pcntl_signal( SIGCHLD, SIG_DFL );
	} elseif ( 'Linux' === PHP_OS_FAMILY && class_exists( 'FFI' ) ) {
		try {
			// 17 is SIGCHLD on Linux (the PHP constant belongs to pcntl), null is SIG_DFL.
			FFI::cdef( 'void *signal( int, void * );' )->signal( 17, null );
		} catch ( Throwable $e ) {
			// FFI is switched off (ffi.enable): exit codes stay unreliable.
		}
	}
} )();

// Loaded by WP-CLI: the rest of this file is only for running it as the job runner.
if ( defined( 'WP_CLI_VERSION' ) ) {
	return;
}

$mode = isset( $argv[1] ) ? $argv[1] : '';
$dir  = isset( $argv[2] ) ? rtrim( $argv[2], '/' ) : '';
$sep  = array_search( '--', $argv, true );
$cmd  = false === $sep ? [] : array_slice( $argv, $sep + 1 );

if ( ! in_array( $mode, [ 'spawn', 'run' ], true ) || '' === $dir || ! is_dir( $dir ) || ! $cmd ) {
	fwrite( STDERR, "Usage: php runner.php spawn|run <job dir> -- <command...>\n" );
	exit( 2 );
}

/** Writes a file in the job folder via a temporary name, so readers never see half a file. */
function terminal_wp_cli_job_write( $dir, $name, $data ) {
	file_put_contents( "$dir/$name.tmp", $data );
	rename( "$dir/$name.tmp", "$dir/$name" );
}

if ( 'spawn' === $mode ) {
	// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Starts this file again as a separate process, so that the page need not wait for the command.
	$child = proc_open(
		array_merge( [ PHP_BINARY, __FILE__, 'run', $dir, '--' ], $cmd ),
		[ 0 => [ 'pipe', 'r' ], 1 => [ 'file', "$dir/runner.log", 'a' ], 2 => [ 'file', "$dir/runner.log", 'a' ] ],
		$pipes
	);
	if ( ! is_resource( $child ) ) {
		terminal_wp_cli_job_write( $dir, 'stderr', "Could not start the background runner.\n" );
		terminal_wp_cli_job_write( $dir, 'exit', '127' );
		exit( 1 );
	}
	fclose( $pipes[0] );
	exit( 0 ); // Not waiting: the "run" copy continues on its own.
}

// Mode "run": start the WP-CLI command and wait for it. The system releases the lock when this
// process and the programs it has started are gone, even if they were killed.
$lock = fopen( "$dir/lock", 'w' );
flock( $lock, LOCK_EX );
// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Running WP-CLI is the plugin's purpose; the argument array starts it without a shell.
$proc = proc_open(
	$cmd,
	[ 0 => [ 'pipe', 'r' ], 1 => [ 'file', "$dir/stdout", 'w' ], 2 => [ 'file', "$dir/stderr", 'w' ] ],
	$pipes
);
if ( ! is_resource( $proc ) ) {
	$err = error_get_last();
	terminal_wp_cli_job_write( $dir, 'stderr', 'Could not start the command' . ( $err ? ': ' . $err['message'] : '' ) . "\n" );
	terminal_wp_cli_job_write( $dir, 'exit', '127' );
	exit( 1 );
}
fclose( $pipes[0] ); // No input: confirmation prompts get EOF (use --yes).

$status = proc_get_status( $proc );
terminal_wp_cli_job_write( $dir, 'pid', (string) $status['pid'] );

// proc_get_status() reports the exit code only on the first call after the process ends.
while ( $status['running'] ) {
	usleep( 250000 );
	$status = proc_get_status( $proc );
}
$code = $status['signaled'] ? 128 + (int) $status['termsig'] : (int) $status['exitcode'];
proc_close( $proc );

terminal_wp_cli_job_write( $dir, 'exit', (string) $code );
exit( 0 );
