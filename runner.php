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
 */

if ( 'cli' !== PHP_SAPI ) {
	exit; // Never runs from a web request.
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

// Mode "run": start the WP-CLI command and wait for it.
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
