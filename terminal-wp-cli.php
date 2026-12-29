<?php
/**
 * Plugin Name:       Terminal for WP-CLI
 * Plugin URI:        https://kadanka.net/
 * Description:       Minimal admin page (Tools > WP-CLI, on multisite Network Admin > Settings > WP-CLI) that runs WP-CLI commands as `php wp-cli.phar ...` and lists files in the working directory (download / delete).
 * Version:           1.8.1
 * Requires at least: 5.3
 * Requires PHP:      7.4
 * Author:            Marian Kadanka
 * Author URI:        https://kadanka.net/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       terminal-wp-cli
 * Network:           true
 *
 * Access: WordPress administrators only (users with the administrator role);
 * on multisite, super administrators only. Disabled entirely when
 * DISALLOW_FILE_MODS is true (WP-CLI can install and change code).
 *
 * Long commands: each command runs as a background job (runner.php, started with the
 * PHP CLI binary), so it is not cut off by PHP's or the web server's request timeout.
 * The page polls the job with AJAX and shows the output as it arrives; a Stop button
 * ends it. If the job cannot be started in the background, the command runs inside
 * the page request as before (subject to the request timeouts).
 *
 * Audit log: every command, delete, download, refused access and failed
 * nonce check is written with error_log() to the host's server log, one line
 * per event, prefixed "Terminal for WP-CLI:". See log() for details.
 *
 * Configuration (optional, in wp-config.php):
 *   define( 'TERMINAL_WP_CLI_PHP',  '/usr/php82/bin/php' );          // PHP CLI binary
 *   define( 'TERMINAL_WP_CLI_PHAR', '/path/to/wp-cli.phar' );         // WP-CLI phar
 *   define( 'TERMINAL_WP_CLI_PATH', '/usr/local/bin:/usr/bin:/bin' );  // PATH for WP-CLI (default: server PATH + standard folders + WordPress folder)
 *
 * Defaults when not defined:
 *   PHP:  /usr/phpXY/bin/php matching the site's PHP version (e.g. /usr/php82/bin/php), else `php` from
 *         PATH, else `php` in the folder where the site's PHP is installed (PHP_BINDIR).
 *   WP-CLI, first found of: TERMINAL_WP_CLI_PHAR; the copy downloaded with the
 *         "Download WP-CLI" button; the host's own `wp` command; wp-cli.phar in this
 *         plugin's folder, in the folder above the WordPress root or in the WordPress
 *         root; a file named wp in the WordPress root. The last two are used only when they
 *         are PHP files. See wpcli().
 *
 * WP-CLI is not bundled. The "Download WP-CLI" button on the plugin's page downloads
 * the current official build from
 *   https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
 * checks it against the published SHA-512 checksum (wp-cli.phar.sha512 from the same
 * location) and saves it as wp-content/uploads/terminal-wp-cli/wp-cli.phar (outside the
 * plugin folder, which WordPress deletes on every plugin update). See install_phar().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Terminal_WP_CLI {

	const SLUG  = 'terminal-wp-cli';
	const NONCE = 'terminal_wp_cli_run';

	const NONCE_DOWNLOAD = 'terminal_wp_cli_download';
	const NONCE_DELETE   = 'terminal_wp_cli_delete';
	const NONCE_INSTALL  = 'terminal_wp_cli_install';
	const NONCE_JOB      = 'terminal_wp_cli_job';

	const CLEANUP_HOOK = 'terminal_wp_cli_cleanup';

	// Official WP-CLI stable build and its checksum (WP-CLI install instructions:
	// https://make.wordpress.org/cli/handbook/guides/installing/).
	const PHAR_URL     = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';
	const PHAR_SHA_URL = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar.sha512';

	public static function init() {
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', [ __CLASS__, 'menu' ] );
		// Download goes through wp-admin/admin-post.php so headers can be sent before any admin HTML.
		add_action( 'admin_post_terminal_wp_cli_download', [ __CLASS__, 'download' ] );
		// Background jobs: output polling (logged-in users only; no _nopriv hook).
		add_action( 'wp_ajax_terminal_wp_cli_poll', [ __CLASS__, 'ajax_poll' ] );
		// Stop runs before other plugins start their work. `db export` locks the tables, so a
		// plugin that writes to the database would hold up the request until the export ends.
		add_action( 'plugins_loaded', function () {
			if ( wp_doing_ajax() && 'terminal_wp_cli_stop' === self::req_string( $_REQUEST, 'action' ) ) {
				self::ajax_stop();
			}
		}, PHP_INT_MIN );
		add_action( self::CLEANUP_HOOK, [ __CLASS__, 'cleanup_jobs' ] );
	}

	/**
	 * Who may use the plugin:
	 * - multisite: super administrators only (is_super_admin());
	 * - single site: users with the administrator role who also have manage_options
	 *   (a capability alone could be granted to other roles by a role editor plugin).
	 * Nobody when DISALLOW_FILE_MODS is true: WP-CLI can install and change code,
	 * which that constant is meant to prevent. For the same reason the user must be allowed
	 * to install plugins; some sites take that away from administrators.
	 */
	private static function allowed() {
		if ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ) {
			return false;
		}
		if ( ! is_user_logged_in() || ! current_user_can( 'install_plugins' ) ) {
			return false;
		}
		if ( is_multisite() ) {
			return is_super_admin();
		}
		$user = wp_get_current_user();
		return in_array( 'administrator', (array) $user->roles, true ) && current_user_can( 'manage_options' );
	}

	/** Capability WordPress itself checks before opening the page (allowed() is checked too). */
	private static function menu_cap() {
		return is_multisite() ? 'manage_network' : 'manage_options';
	}

	public static function menu() {
		if ( self::allowed() ) {
			// Stores the callback in an option. Done here, not on activation, because
			// WordPress does not run activation hooks when it updates a plugin.
			register_uninstall_hook( __FILE__, [ __CLASS__, 'uninstall' ] );
			// On multisite, commands run on the main site by default, so the page is not in the
			// admin of each site. Network Admin has no Tools menu.
			$parent = is_multisite() ? 'settings.php' : 'tools.php';
			$hook   = add_submenu_page( $parent, 'WP-CLI', 'WP-CLI', self::menu_cap(), self::SLUG, [ __CLASS__, 'page' ] );
			// Before any output: ask nginx not to buffer this response, so keepalive()
			// output of a command running inside the request is passed on at once.
			add_action( 'load-' . $hook, function () {
				if ( isset( $_POST['wpcli_command'] ) && ! headers_sent() ) {
					header( 'X-Accel-Buffering: no' );
				}
			} );
			add_action( 'admin_enqueue_scripts', function ( $current ) use ( $hook ) {
				if ( $current === $hook ) {
					self::enqueue_job_script();
				}
			} );
			add_filter( ( is_multisite() ? 'network_admin_' : '' ) . 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) use ( $parent ) {
				array_unshift(
					$links,
					'<a href="' . esc_url( self_admin_url( $parent . '?page=' . self::SLUG ) ) . '">Terminal</a>',
					'<a href="' . esc_url( 'https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=marian.kadanka@gmail.com&item_name=Donation+for+Marian+Kadanka' ) . '" target="_blank" rel="noopener noreferrer">Donate</a>'
				);
				return $links;
			} );
		}
	}

	/** Runs when the plugin is deleted: removes the downloaded WP-CLI and the background job output. */
	public static function uninstall() {
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		$dirs = [ self::download_dir() ];
		if ( self::is_own_folder( self::jobs_dir() ) ) {
			$dirs[] = self::jobs_dir();
		}
		foreach ( $dirs as $dir ) {
			if ( is_link( $dir ) ) {
				@unlink( $dir );
				continue;
			}
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			try {
				$items = new RecursiveIteratorIterator(
					new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
					RecursiveIteratorIterator::CHILD_FIRST
				);
				foreach ( $items as $item ) {
					// A symlink is removed itself, never the folder it points to.
					if ( $item->isDir() && ! $item->isLink() ) {
						@rmdir( $item->getPathname() );
					} else {
						@unlink( $item->getPathname() );
					}
				}
			} catch ( UnexpectedValueException $e ) {
				// An unreadable folder stays; it must not stop the plugin from being deleted.
			}
			@rmdir( $dir );
		}
	}

	/**
	 * HTML-encodes text for element content and quoted attributes. Unlike
	 * esc_html()/esc_attr(), which return '' for invalid UTF-8, this replaces
	 * invalid bytes with U+FFFD, so command output and odd file names stay visible.
	 */
	private static function h( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/** Returns a request value only if it is a string without NUL bytes, else ''. */
	private static function req_string( array $source, $key ) {
		if ( ! isset( $source[ $key ] ) || ! is_string( $source[ $key ] ) ) {
			return '';
		}
		$value = wp_unslash( $source[ $key ] );
		return false === strpos( $value, "\0" ) ? $value : '';
	}

	/* ------------------------------------------------------------------ */
	/* Configuration                                                        */
	/* ------------------------------------------------------------------ */

	private static function php_bin() {
		if ( defined( 'TERMINAL_WP_CLI_PHP' ) ) {
			return TERMINAL_WP_CLI_PHP;
		}
		$dirs   = explode( ':', self::child_path( (string) getenv( 'PATH' ) ) );
		array_unshift( $dirs, '/usr/php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/bin' );
		// PHP_BINDIR: the folder the site's own PHP version installs its programs in. Last, because
		// that PHP may load extensions such as mysqli only with the web server's settings.
		$dirs[] = PHP_BINDIR;
		foreach ( $dirs as $dir ) {
			$candidate = $dir . '/php';
			if ( @is_file( $candidate ) && @is_executable( $candidate ) ) {
				return $candidate;
			}
		}
		return 'php';
	}

	/**
	 * Working directory for commands: relative paths (e.g. `wp db export file.sql`)
	 * and default output files land here.
	 */
	private static function workdir() {
		return rtrim( ABSPATH, '/' );
	}

	/**
	 * PATH for WP-CLI. WP-CLI finds helper programs (mariadb-dump/mysqldump for
	 * `db export`, mariadb/mysql for `db query` etc.) only through PATH, and the web
	 * server's PATH may lack /usr/local/bin (e.g. FreeBSD, where those live there).
	 * Keeps the existing PATH first and appends the standard folders it is missing.
	 * Override completely with TERMINAL_WP_CLI_PATH in wp-config.php.
	 *
	 * @param string $path      The server's PATH, '' when it has none.
	 * @param bool   $with_root True when starting a program: the WordPress folder comes last, so
	 *                          that a mysqldump uploaded there is found. False when looking for
	 *                          php and wp.
	 * @return string Folders separated by colons.
	 */
	private static function child_path( $path, $with_root = false ) {
		if ( defined( 'TERMINAL_WP_CLI_PATH' ) ) {
			return TERMINAL_WP_CLI_PATH;
		}
		$dirs = array_values( array_filter( explode( ':', (string) $path ), 'strlen' ) );
		foreach ( [ '/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin' ] as $dir ) {
			if ( ! in_array( $dir, $dirs, true ) ) {
				$dirs[] = $dir;
			}
		}
		if ( $with_root ) {
			$dirs[] = self::workdir();
		}
		return implode( ':', $dirs );
	}

	/**
	 * Socket path for the database programs WP-CLI starts (mysqldump, mysql etc.), passed
	 * to them as MYSQL_UNIX_PORT. Their built-in path can differ from the one PHP connects
	 * through. A socket or network host given to the command still wins.
	 *
	 * @return string PHP's socket path, or '' when PHP has none or the server already sets
	 *                MYSQL_UNIX_PORT.
	 */
	private static function mysql_socket() {
		return false === getenv( 'MYSQL_UNIX_PORT' ) ? (string) ini_get( 'mysqli.default_socket' ) : '';
	}

	/**
	 * Environment for the programs the plugin starts: that of this PHP process, without
	 * PHPRC and the web request's headers, and with PATH and the database socket set.
	 *
	 * @return array Variable names and values.
	 */
	private static function child_env() {
		$env = getenv();
		// When the web server sets PHPRC to the site's php.ini, the CLI binary would load that
		// ini instead of its own (wrong extension_dir -> Phar missing -> WP-CLI cannot start).
		unset( $env['PHPRC'] );
		// PHP-FPM puts the request's headers here, including the administrator's login cookie.
		// A shell has none of them.
		foreach ( array_keys( $env ) as $name ) {
			if ( 1 === preg_match( '/^(REDIRECT_)*HTTP_/', $name ) ) {
				unset( $env[ $name ] );
			}
		}
		$env['PATH'] = self::child_path( isset( $env['PATH'] ) ? $env['PATH'] : '', true );
		$socket      = self::mysql_socket();
		if ( '' !== $socket ) {
			$env['MYSQL_UNIX_PORT'] = $socket;
		}
		return $env;
	}

	/**
	 * Folder for the downloaded WP-CLI: wp-content/uploads/terminal-wp-cli (on multisite,
	 * the main site's uploads folder, so all sites share one copy). Not the plugin folder:
	 * WordPress deletes that on every plugin update.
	 */
	private static function download_dir() {
		$switched = false;
		if ( is_multisite() && ! is_main_site() ) {
			switch_to_blog( get_main_site_id() );
			$switched = true;
		}
		$uploads = wp_upload_dir( null, false );
		if ( $switched ) {
			restore_current_blog();
		}
		return rtrim( $uploads['basedir'], '/' ) . '/terminal-wp-cli';
	}

	/** Path of the downloaded copy (may not exist yet). */
	private static function downloaded_phar() {
		return self::download_dir() . '/wp-cli.phar';
	}

	/**
	 * The host's own `wp` command, as an absolute path, or ''.
	 * 1. Looks for an executable `wp` in the PATH given to WP-CLI (see child_path()).
	 * 2. Looks in the bin folder of the home folder of the account PHP runs under, and in
	 *    the bin folder next to the WordPress folder. A personal `wp` is often installed in
	 *    ~/bin, which is in the PATH of a login shell but not of the web server.
	 * 3. If PHP cannot see it there (open_basedir can hide those folders), asks the
	 *    shell to look in the same folders with `command -v wp`. A path it finds is cached
	 *    for an hour, so the page does not start a process on every load.
	 */
	private static function host_wp() {
		$user   = function_exists( 'posix_getpwuid' ) && function_exists( 'posix_geteuid' ) ? posix_getpwuid( posix_geteuid() ) : false;
		$home   = $user ? $user['dir'] : (string) getenv( 'HOME' );
		$dirs   = explode( ':', self::child_path( (string) getenv( 'PATH' ) ) );
		$dirs[] = rtrim( $home, '/' ) . '/bin';
		$dirs[] = dirname( rtrim( ABSPATH, '/' ) ) . '/bin';
		foreach ( $dirs as $dir ) {
			$candidate = rtrim( $dir, '/' ) . '/wp';
			if ( '' !== $dir && @is_file( $candidate ) && @is_executable( $candidate ) ) {
				return $candidate;
			}
		}

		$cached = get_site_transient( 'terminal_wp_cli_host_wp' );
		if ( $cached ) {
			return (string) $cached;
		}
		// The exit code is not checked, because PHP built with --enable-sigchild may lose it.
		$probe = self::run_proc_open( [ '/bin/sh', '-c', 'PATH="$1"; command -v wp', 'sh', implode( ':', $dirs ) ] );
		$found = $probe['started'] ? trim( (string) strtok( $probe['stdout'], "\n" ) ) : '';
		if ( 1 !== preg_match( '~^/[^\0]+$~', $found ) ) {
			return '';
		}
		set_site_transient( 'terminal_wp_cli_host_wp', $found, HOUR_IN_SECONDS );
		return $found;
	}

	/**
	 * Whether a file is a PHP script or phar, judged by how it begins: with `<?php`, or with a
	 * first line such as `#!/usr/bin/env php`, which the official wp-cli.phar has.
	 *
	 * @param string $path File to look at. One that PHP may not read counts as not PHP.
	 * @return bool
	 */
	private static function is_php_file( $path ) {
		$head = (string) @file_get_contents( $path, false, null, 0, 256 );
		return 0 === strpos( $head, '<?php' )
			|| 1 === preg_match( '~^#![^\n]*\bphp[0-9.]*\s*(\n|$)~', $head );
	}

	/**
	 * Which WP-CLI to run, first found of:
	 * 1. TERMINAL_WP_CLI_PHAR from wp-config.php
	 * 2. the copy downloaded with the "Download WP-CLI" button
	 * 3. the host's own `wp` command
	 * 4. wp-cli.phar placed manually in this plugin's folder (e.g. added to the plugin zip
	 *    before uploading it), in the folder above the WordPress root, or in the root
	 * 5. a file named wp in the WordPress root
	 * Files placed manually (4 and 5) are skipped when they are not PHP files.
	 *
	 * @return array{path:string, source:string} path is '' when none was found.
	 */
	private static function wpcli() {
		if ( defined( 'TERMINAL_WP_CLI_PHAR' ) ) {
			return [ 'path' => (string) TERMINAL_WP_CLI_PHAR, 'source' => 'TERMINAL_WP_CLI_PHAR in wp-config.php' ];
		}
		if ( @is_file( self::downloaded_phar() ) ) {
			return [ 'path' => self::downloaded_phar(), 'source' => 'downloaded copy' ];
		}
		$host = self::host_wp();
		if ( '' !== $host ) {
			return [ 'path' => $host, 'source' => "host's own wp command" ];
		}
		$root = rtrim( ABSPATH, '/' );
		foreach ( [ __DIR__ . '/wp-cli.phar', dirname( $root ) . '/wp-cli.phar', $root . '/wp-cli.phar', $root . '/wp' ] as $candidate ) {
			if ( @is_file( $candidate ) && self::is_php_file( $candidate ) ) {
				return [ 'path' => $candidate, 'source' => basename( $candidate ) . ' placed manually' ];
			}
		}
		return [ 'path' => '', 'source' => '' ];
	}

	/**
	 * Start of the command line for a WP-CLI file. A PHP file or phar (the official
	 * build starts with `#!/usr/bin/env php`) is run with the configured PHP binary,
	 * so the PHPRC/PATH handling applies. Anything else, e.g. a host's shell wrapper
	 * script, or a file PHP may not read because of open_basedir, is run directly.
	 *
	 * On PHP built with --enable-sigchild (e.g. OVH shared hosting), WP-CLI's --require
	 * option makes it load runner.php before the command. Such a PHP loses the exit codes of
	 * programs it starts, and WP-CLI 3 then takes mysqldump for missing and refuses
	 * `db export`. runner.php explains the cause and the fix.
	 */
	private static function wpcli_prefix( $path ) {
		// Without a php.ini, PHP CLI stops at 128M, too little for WP-CLI on a site with large plugins.
		$prefix = self::is_php_file( $path ) ? [ self::php_bin(), '-d', 'memory_limit=-1', $path ] : [ $path ];

		// This checks the web server's PHP. Where phpinfo() is disabled, the option is added
		// anyway: runner.php checks the command line PHP itself and does nothing if it is fine.
		$info = '';
		if ( function_exists( 'phpinfo' ) ) {
			ob_start();
			phpinfo( INFO_GENERAL );
			$info = (string) ob_get_clean();
		}
		if ( '' === $info || false !== strpos( $info, '--enable-sigchild' ) ) {
			$prefix[] = '--require=' . __DIR__ . '/runner.php';
		}
		return $prefix;
	}

	/* ------------------------------------------------------------------ */
	/* Command line parsing (no shell involved)                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Splits a command line into arguments like a POSIX shell does for quoting only:
	 * whitespace separates, '...' is literal, "..." allows \" and \\, \x escapes x.
	 * No variables, globbing, pipes, redirects or `;` - those characters are passed literally.
	 *
	 * @return array|WP_Error
	 */
	private static function parse_args( $line ) {
		$args  = [];
		$cur   = '';
		$in    = false;   // inside an argument
		$quote = '';      // current quote char
		$len   = strlen( $line );

		for ( $i = 0; $i < $len; $i++ ) {
			$c = $line[ $i ];

			if ( "'" === $quote ) {
				if ( "'" === $c ) {
					$quote = '';
				} else {
					$cur .= $c;
				}
				continue;
			}
			if ( '"' === $quote ) {
				if ( '"' === $c ) {
					$quote = '';
				} elseif ( '\\' === $c && $i + 1 < $len && in_array( $line[ $i + 1 ], [ '"', '\\' ], true ) ) {
					$cur .= $line[ ++$i ];
				} else {
					$cur .= $c;
				}
				continue;
			}
			if ( ctype_space( $c ) ) {
				if ( $in ) {
					$args[] = $cur;
					$cur    = '';
					$in     = false;
				}
				continue;
			}
			$in = true;
			if ( "'" === $c || '"' === $c ) {
				$quote = $c;
			} elseif ( '\\' === $c && $i + 1 < $len ) {
				$cur .= $line[ ++$i ];
			} else {
				$cur .= $c;
			}
		}
		if ( '' !== $quote ) {
			return new WP_Error( 'quote', 'Unbalanced ' . $quote . ' quote.' );
		}
		if ( $in ) {
			$args[] = $cur;
		}
		return $args;
	}

	/* ------------------------------------------------------------------ */
	/* Execution                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Lifts the time limits PHP itself enforces, for a command that runs inside the page
	 * request (the fallback when no background job can be started):
	 * - max_execution_time 0 (set_time_limit() and ini_set(), whichever the host allows);
	 * - ignore_user_abort(): the command is not cut off if the browser disconnects;
	 * - output buffers are flushed and closed, so keepalive() output reaches the web
	 *   server at once.
	 * Limits outside PHP cannot be changed from a plugin: PHP-FPM's
	 * request_terminate_timeout and the web server's own limit on total request time.
	 * Read timeouts (nginx fastcgi_read_timeout, Apache ProxyTimeout / FcgidIOTimeout)
	 * measure the time without any output, so keepalive() prevents those.
	 */
	private static function lift_time_limits() {
		@set_time_limit( 0 );
		@ini_set( 'max_execution_time', '0' );
		ignore_user_abort( true );
		while ( ob_get_level() > 0 && @ob_end_flush() ) {
			// Flush every buffer level.
		}
	}

	/**
	 * Sends a short HTML comment every 10 seconds while a command runs inside the
	 * page request, so read timeouts between PHP and the web server do not end it.
	 */
	private static function keepalive( &$last ) {
		if ( time() - $last >= 10 ) {
			echo "<!-- terminal-wp-cli: command still running -->\n";
			flush();
			$last = time();
		}
	}

	/**
	 * Method 1: proc_open() with an argument array - PHP starts the program directly,
	 * no /bin/sh, no quoting. Captures STDOUT and STDERR separately.
	 */
	private static function run_proc_open( array $argv, $keepalive = false ) {
		$spec  = [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ];
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Running WP-CLI is the plugin's purpose; the argument array starts it without a shell.
		$proc  = @proc_open( $argv, $spec, $pipes, self::workdir(), self::child_env() );
		if ( ! is_resource( $proc ) ) {
			$err = error_get_last();
			return [ 'started' => false, 'error' => $err ? $err['message'] : 'proc_open() failed' ];
		}
		fclose( $pipes[0] );   // No STDIN: confirmation prompts get EOF (use --yes).

		$out  = '';
		$err  = '';
		$open = [ 1 => $pipes[1], 2 => $pipes[2] ];
		foreach ( $open as $p ) {
			stream_set_blocking( $p, false );
		}
		$last = time();
		while ( $open ) {
			if ( $keepalive ) {
				self::keepalive( $last );
			}
			$read  = array_values( $open );
			$write = null;
			$exc   = null;
			if ( false === @stream_select( $read, $write, $exc, 1 ) ) {
				break;
			}
			foreach ( $open as $k => $p ) {
				$chunk = fread( $p, 65536 );
				if ( false !== $chunk && '' !== $chunk ) {
					if ( 1 === $k ) {
						$out .= $chunk;
					} else {
						$err .= $chunk;
					}
				}
				if ( feof( $p ) ) {
					fclose( $p );
					unset( $open[ $k ] );
				}
			}
		}
		$code = proc_close( $proc );

		return [ 'started' => true, 'stdout' => $out, 'stderr' => $err, 'code' => $code ];
	}

	/**
	 * Method 2: popen() with a command string (runs through /bin/sh).
	 * Only arguments that need it are quoted. Captures STDOUT only.
	 */
	private static function run_popen( array $argv, $keepalive = false ) {
		$parts = [];
		foreach ( $argv as $a ) {
			$parts[] = preg_match( '~^[A-Za-z0-9_./=:,@%+-]+$~', $a ) ? $a : escapeshellarg( $a );
		}
		$cmd = implode( ' ', $parts );

		// popen() has no cwd parameter: switch PHP's working directory to the
		// WordPress root (same as proc_open above), then switch back.
		$old_cwd = getcwd();
		@chdir( self::workdir() );

		// popen() has no env parameter: remove PHPRC from this process for the
		// duration of the call (see run_proc_open), then put it back.
		$old_phprc = getenv( 'PHPRC' );
		if ( false !== $old_phprc ) {
			putenv( 'PHPRC' );
		}
		// Same for PATH (see child_path()).
		$old_path = getenv( 'PATH' );
		putenv( 'PATH=' . self::child_path( false !== $old_path ? $old_path : '', true ) );
		// Same for the database socket (see mysql_socket()).
		$socket = self::mysql_socket();
		if ( '' !== $socket ) {
			putenv( 'MYSQL_UNIX_PORT=' . $socket );
		}

		$restore = function () use ( $old_cwd, $old_phprc, $old_path, $socket ) {
			@chdir( $old_cwd );
			if ( false !== $old_phprc ) {
				putenv( 'PHPRC=' . $old_phprc );
			}
			if ( false !== $old_path ) {
				putenv( 'PATH=' . $old_path );
			} else {
				putenv( 'PATH' );
			}
			if ( '' !== $socket ) {
				putenv( 'MYSQL_UNIX_PORT' );
			}
		};

		error_clear_last();
		$h = @popen( $cmd, 'r' );
		if ( false === $h ) {
			$err = error_get_last();
			$restore();
			return [ 'started' => false, 'error' => $err ? $err['message'] : 'popen() failed', 'cmd' => $cmd ];
		}
		$out  = '';
		$last = time();
		stream_set_blocking( $h, false );
		while ( ! feof( $h ) ) {
			if ( $keepalive ) {
				self::keepalive( $last );
			}
			$read  = [ $h ];
			$write = null;
			$exc   = null;
			if ( false === @stream_select( $read, $write, $exc, 1 ) ) {
				break;
			}
			$chunk = fread( $h, 65536 );
			if ( false !== $chunk ) {
				$out .= $chunk;
			}
		}
		$code = pclose( $h );
		$restore();

		return [ 'started' => true, 'stdout' => $out, 'stderr' => null, 'code' => $code, 'cmd' => $cmd ];
	}

	/** Full command line for WP-CLI: prefix (php + phar, or the wp command) + arguments + --path. */
	private static function build_argv( array $args ) {
		$argv = self::wpcli_prefix( self::wpcli()['path'] );

		// Without mariadb-dump, WP-CLI 2.12.0's `db` commands may need use-mysqldump.php, which
		// explains why. 127 is the shell's exit code for a program it cannot find; the shell
		// prints it, because PHP built with --enable-sigchild would lose it.
		if ( in_array( 'db', $args, true ) ) {
			$dump = self::run_proc_open( [ '/bin/sh', '-c', 'mariadb-dump --version >/dev/null 2>&1; echo $?' ] );
			if ( $dump['started'] && '127' === trim( $dump['stdout'] ) ) {
				$argv[] = '--require=' . __DIR__ . '/use-mysqldump.php';
			}
		}
		$argv = array_merge( $argv, $args );

		// Point WP-CLI at this site unless --path was given:
		foreach ( $args as $a ) {
			if ( 0 === strpos( $a, '--path=' ) ) {
				return $argv;
			}
		}
		$argv[] = '--path=' . rtrim( ABSPATH, '/' );
		return $argv;
	}

	/** Runs a command inside this page request and waits for it (fallback for start_job()). */
	private static function run( array $args ) {
		$argv   = self::build_argv( $args );
		$prefix = self::wpcli_prefix( self::wpcli()['path'] );

		self::lift_time_limits();

		$r           = self::run_proc_open( $argv, true );
		$r['method'] = 'proc_open (no shell)';
		$r['argv']   = $argv;

		// Fall back to popen() only when proc_open() could not start PHP at all, so a
		// command is never executed twice. Exit 127 with no output can mean "exec
		// failed" (PHP 8.2 and older report it that way) or a command that really
		// exited 127: a side-effect-free probe (`wp --version`) tells them apart.
		$exec_failed = ! $r['started'];
		if ( ! $exec_failed && 127 === $r['code'] && '' === $r['stdout'] ) {
			$probe       = self::run_proc_open( array_merge( $prefix, [ '--version' ] ) );
			$exec_failed = ! $probe['started'] || ( 127 === $probe['code'] && '' === $probe['stdout'] );
		}
		if ( $exec_failed ) {
			$first        = $r;
			$r            = self::run_popen( $argv, true );
			$r['method']  = 'popen (via /bin/sh, STDERR not captured)';
			$r['argv']    = $argv;
			$r['first']   = $first;
		}
		return $r;
	}

	/* ------------------------------------------------------------------ */
	/* Background jobs                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Folder for job output: WordPress's temp folder (get_temp_dir(), usually the
	 * system /tmp) + a per-site name. Each job gets a subfolder with a random 32-character
	 * name. Output can contain secrets, so only the site user may open the folder (0700).
	 */
	private static function jobs_dir() {
		return rtrim( get_temp_dir(), '/' ) . '/terminal-wp-cli-' . substr( wp_hash( 'terminal-wp-cli-jobs' ), 0, 12 );
	}

	/**
	 * Whether a folder belongs to the account PHP runs under. In a temp folder shared by several
	 * hosting accounts, another account could have created a folder with the same name.
	 *
	 * @param string $dir Folder to check. A symlink counts as not ours.
	 * @return bool
	 */
	private static function is_own_folder( $dir ) {
		$stat = @lstat( $dir );
		if ( ! $stat || 0040000 !== ( $stat['mode'] & 0170000 ) ) {   // 0040000 = a real folder
			return false;
		}
		// Whoever owns a new folder is the account. The posix functions can be missing.
		$probe = rtrim( get_temp_dir(), '/' ) . '/terminal-wp-cli-' . bin2hex( random_bytes( 16 ) );
		if ( ! @mkdir( $probe, 0700 ) ) {
			return false;
		}
		$own = fileowner( $probe ) === $stat['uid'];
		rmdir( $probe );
		return $own;
	}

	/** Job folder for a job ID, or '' when the ID is malformed or the job does not exist. */
	private static function job_dir( $id ) {
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', (string) $id ) ) {
			return '';
		}
		$dir = self::jobs_dir() . '/' . $id;
		return self::is_own_folder( self::jobs_dir() ) && is_dir( $dir ) ? $dir : '';
	}

	/**
	 * Deletes a job folder with the command's output.
	 *
	 * @param string $dir Job folder, inside a jobs folder that is_own_folder() has confirmed.
	 */
	private static function delete_job( $dir ) {
		foreach ( (array) @scandir( $dir ) as $f ) {
			if ( '.' !== $f && '..' !== $f ) {
				@unlink( $dir . '/' . $f );
			}
		}
		@rmdir( $dir );
	}

	/**
	 * Deletes output no page has collected, a day after the command ended (see ajax_poll() for
	 * the usual case). Runs as a WordPress scheduled event and when the plugin's page is opened.
	 */
	public static function cleanup_jobs() {
		$base = self::jobs_dir();
		if ( ! self::is_own_folder( $base ) ) {
			return;
		}
		$left = false;
		foreach ( (array) @scandir( $base ) as $id ) {
			$dir = $base . '/' . $id;
			if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $id ) || ! is_dir( $dir ) ) {
				continue;
			}
			// runner.php holds this lock while the command runs, however long that takes.
			$running = 0;
			$lock    = @fopen( $dir . '/lock', 'r' );
			if ( $lock ) {
				flock( $lock, LOCK_SH | LOCK_NB, $running );
				fclose( $lock );
			}
			if ( ! $running && @filemtime( $dir ) < time() - DAY_IN_SECONDS ) {
				self::delete_job( $dir );
			} else {
				$left = true;
			}
		}
		if ( $left && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::CLEANUP_HOOK );
		}
	}

	/**
	 * Starts a command as a background job: `php runner.php spawn <job dir> -- <argv>`.
	 * runner.php starts a detached copy of itself and exits; this waits only for that.
	 *
	 * @return array [ 'ok' => bool, 'job' => id, 'argv' => array, 'error' => string ]
	 */
	private static function start_job( array $args ) {
		$argv = self::build_argv( $args );
		$base = self::jobs_dir();
		if ( ! is_dir( $base ) ) {
			@mkdir( $base, 0700, true );
		}
		if ( ! self::is_own_folder( $base ) ) {
			return [ 'ok' => false, 'argv' => $argv, 'error' => 'Could not create ' . $base . ', or it belongs to another account' ];
		}
		if ( ! is_file( $base . '/index.php' ) ) {
			@file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" );   // in case the temp folder is web-accessible
		}
		$id  = bin2hex( random_bytes( 16 ) );
		$dir = $base . '/' . $id;
		if ( ! @mkdir( $dir, 0700 ) ) {
			return [ 'ok' => false, 'argv' => $argv, 'error' => 'Could not create ' . $dir ];
		}
		file_put_contents( $dir . '/started', (string) time() );
		file_put_contents( $dir . '/args.json', wp_json_encode( self::redact( $args ) ) );

		// Set before the command starts, because `db export` locks the database.
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::CLEANUP_HOOK );
		}

		$cmd  = array_merge( [ self::php_bin(), __DIR__ . '/runner.php', 'spawn', $dir, '--' ], $argv );
		$spec = [ 0 => [ 'pipe', 'r' ], 1 => [ 'file', $dir . '/runner.log', 'a' ], 2 => [ 'file', $dir . '/runner.log', 'a' ] ];
		// SHELL_PIPE=0 makes WP-CLI print aligned tables, colours and progress bars, as in a
		// terminal COLUMNS characters wide. terminal() in the page's script displays them.
		$env  = array_merge( self::child_env(), [ 'SHELL_PIPE' => '0', 'COLUMNS' => '120' ] );
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- Starts runner.php, which runs WP-CLI in the background; the argument array needs no shell.
		$proc = @proc_open( $cmd, $spec, $pipes, self::workdir(), $env );
		if ( ! is_resource( $proc ) ) {
			$err = error_get_last();
			return [ 'ok' => false, 'argv' => $argv, 'error' => $err ? $err['message'] : 'proc_open() failed' ];
		}
		fclose( $pipes[0] );
		$spawn_code = proc_close( $proc );   // "spawn" exits right after starting the job

		// The job writes "pid" (or "exit" on failure) within moments of starting.
		for ( $i = 0; $i < 40 && ! is_file( $dir . '/pid' ) && ! is_file( $dir . '/exit' ); $i++ ) {
			usleep( 100000 );
		}
		if ( ! is_file( $dir . '/pid' ) && ! is_file( $dir . '/exit' ) ) {
			$log = (string) @file_get_contents( $dir . '/runner.log' );
			return [ 'ok' => false, 'argv' => $argv, 'error' => 'The background runner did not start (exit code ' . (int) $spawn_code . ')' . ( '' !== trim( $log ) ? ': ' . trim( $log ) : '' ) ];
		}
		return [ 'ok' => true, 'job' => $id, 'argv' => $argv, 'error' => '' ];
	}

	/** Checks the request for an allowed user and a valid job nonce; sends a JSON error otherwise. */
	private static function ajax_guard() {
		if ( ! self::allowed() ) {
			self::log( 'forbidden', [ 'for' => 'job' ] );
			wp_send_json_error( [ 'message' => 'Forbidden' ], 403 );
		}
		if ( ! wp_verify_nonce( self::req_string( $_REQUEST, '_wpnonce' ), self::NONCE_JOB ) ) {
			self::log( 'bad_nonce', [ 'for' => self::NONCE_JOB ] );
			wp_send_json_error( [ 'message' => 'The page has expired. Reload it.' ], 403 );
		}
		$dir = self::job_dir( self::req_string( $_REQUEST, 'job' ) );
		if ( '' === $dir ) {
			wp_send_json_error( [ 'message' => 'Job not found.' ], 404 );
		}
		return $dir;
	}

	/** Reads up to $max new bytes of a job output file from $offset. */
	private static function read_from( $file, $offset, $max ) {
		$size = (int) @filesize( $file );
		if ( $offset >= $size ) {
			return [ '', $offset ];
		}
		$data = (string) @file_get_contents( $file, false, null, $offset, $max );
		return [ $data, $offset + strlen( $data ) ];
	}

	/**
	 * AJAX: new output since the given offsets, and whether the job has finished.
	 * Output is sent in pieces of at most 512 KB per poll. When the page has all of it, it sends
	 * one more request with "received", and the job folder is deleted.
	 */
	public static function ajax_poll() {
		$dir = self::ajax_guard();
		if ( '' !== self::req_string( $_REQUEST, 'received' ) && is_file( $dir . '/exit' ) ) {
			self::delete_job( $dir );
			wp_send_json_success();
		}
		list( $out, $out_off ) = self::read_from( $dir . '/stdout', max( 0, (int) self::req_string( $_REQUEST, 'out' ) ), 524288 );
		list( $err, $err_off ) = self::read_from( $dir . '/stderr', max( 0, (int) self::req_string( $_REQUEST, 'err' ) ), 524288 );

		$done = is_file( $dir . '/exit' );
		$code = $done ? (int) file_get_contents( $dir . '/exit' ) : null;
		$more = (int) @filesize( $dir . '/stdout' ) > $out_off || (int) @filesize( $dir . '/stderr' ) > $err_off;

		// Log the end of the job once, on the first poll that sees it finished.
		if ( $done && ! is_file( $dir . '/logged' ) ) {
			@touch( $dir . '/logged' );
			self::log( 'run_end', [
				'job'    => basename( $dir ),
				'args'   => json_decode( (string) @file_get_contents( $dir . '/args.json' ), true ),
				'method' => 'background job',
				'exit'   => $code,
			] );
		}

		// The command may have created or deleted files, so the last response brings a fresh file table.
		$finished = $done && ! $more;
		$files    = '';
		if ( $finished ) {
			ob_start();
			self::files_table();
			$files = ob_get_clean();
		}

		wp_send_json_success( [
			// wp_send_json() replaces invalid UTF-8 so the JSON stays valid.
			'out'     => $out,
			'err'     => $err,
			'out_off' => $out_off,
			'err_off' => $err_off,
			'done'    => $finished,
			'exit'    => $code,
			'files'   => $files,
			'elapsed' => time() - (int) @file_get_contents( $dir . '/started' ),
		] );
	}

	/** AJAX: Stop button. Sends SIGTERM to the WP-CLI process of the job and to the programs it has started. */
	public static function ajax_stop() {
		$dir = self::ajax_guard();
		$pid = (int) @file_get_contents( $dir . '/pid' );
		if ( $pid < 2 || is_file( $dir . '/exit' ) ) {
			wp_send_json_error( [ 'message' => 'The job is not running.' ] );
		}
		// Programs started by WP-CLI, such as mysqldump for db export, keep running when only WP-CLI is stopped.
		$pids = [ $pid ];
		$ps   = self::run_proc_open( [ 'ps', '-A', '-o', 'pid=', '-o', 'ppid=' ] );
		preg_match_all( '/^\s*(\d+)\s+(\d+)\s*$/m', $ps['started'] ? $ps['stdout'] : '', $m );
		$parents = array_combine( $m[1], $m[2] );
		for ( $i = 0; $i < count( $pids ); $i++ ) {
			$pids = array_merge( $pids, array_keys( $parents, (string) $pids[ $i ], true ) );
		}
		if ( function_exists( 'posix_kill' ) ) {
			$ok = posix_kill( $pid, 15 );
			foreach ( array_slice( $pids, 1 ) as $child ) {
				posix_kill( $child, 15 );
			}
		} else {
			$r  = self::run_proc_open( array_merge( [ 'kill', '-TERM' ], array_map( 'strval', $pids ) ) );
			$ok = $r['started'] && 0 === $r['code'];
		}
		self::log( 'stop', [ 'job' => basename( $dir ), 'pid' => $pid, 'result' => $ok ? 'signal_sent' : 'failed' ] );
		$ok ? wp_send_json_success() : wp_send_json_error( [ 'message' => 'Could not stop the process ' . $pid . '.' ] );
	}

	/** Script for the job output: polls ajax_poll every second and appends the output. */
	private static function enqueue_job_script() {
		wp_register_script( 'terminal-wp-cli-job', false, [], '1.8.0', true );
		wp_enqueue_script( 'terminal-wp-cli-job' );
		wp_add_inline_script( 'terminal-wp-cli-job', <<<'JS'
(function () {
	var box = document.getElementById('terminal-wp-cli-job');
	if (!box) { return; }
	var job = box.dataset.job, nonce = box.dataset.nonce, url = box.dataset.ajax;
	var out = document.getElementById('terminal-wp-cli-out'), err = document.getElementById('terminal-wp-cli-err');
	var errWrap = document.getElementById('terminal-wp-cli-err-wrap'), status = document.getElementById('terminal-wp-cli-status');
	var stop = document.getElementById('terminal-wp-cli-stop');
	var outOff = 0, errOff = 0, failures = 0, started = Date.now(), clock;

	/**
	 * Shows program output the way a terminal does: colours, and progress bars that redraw their line.
	 *
	 * @param {HTMLElement} pre Element the output is added to.
	 * @return {function(string)} Adds the next piece of output; a piece may end inside a colour code.
	 */
	function terminal(pre) {
		var colors = ['#a7aaad', '#ff8085', '#68de7c', '#f2d675', '#72aee6', '#e6a1f0', '#70d6e0', '#ffffff'];
		var style = {}, line = [], redraw = false, rest = '';

		// A colour code is ESC [ numbers m, e.g. ESC[32;1m for bold green and ESC[0m for the end of it.
		function setStyle(codes) {
			codes.split(';').forEach(function (c) {
				c = +c;
				if (c === 0) { style = {}; }
				else if (c === 1) { style.fontWeight = 'bold'; }
				else if (c === 4) { style.textDecoration = 'underline'; }
				else if (c >= 30 && c <= 37) { style.color = colors[c - 30]; }
				else if (c >= 40 && c <= 47) { style.backgroundColor = colors[c - 40]; }
			});
		}
		return function (text) {
			var added = document.createDocumentFragment();
			text = rest + text;
			rest = (/\x1b(\[[\d;?]*)?$/.exec(text) || [''])[0];
			text.slice(0, text.length - rest.length).split(/(\x1b\[[\d;?]*[A-Za-z]|\r|\n)/).forEach(function (part) {
				if (part === '\r') {
					redraw = true;
				} else if (part === '\n') {
					added.append(part);
					line = [];
					redraw = false;
				} else if (/^\x1b\[/.test(part)) {
					if (/^\x1b\[[\d;]*m$/.test(part)) { setStyle(part.slice(2, -1)); }
				} else if (part) {
					if (redraw) {
						line.forEach(function (node) { node.remove(); });
						line = [];
						redraw = false;
					}
					var node = document.createTextNode(part);
					if (Object.keys(style).length) {
						node = document.createElement('span');
						node.textContent = part;
						Object.assign(node.style, style);
						if (style.backgroundColor) { node.style.color = '#1d2327'; }
					}
					added.append(node);
					line.push(node);
				}
			});
			pre.append(added);
		};
	}
	var showOut = terminal(out), showErr = terminal(err);

	function post(action, extra) {
		var body = new URLSearchParams(Object.assign({ action: action, job: job, _wpnonce: nonce }, extra || {}));
		return fetch(url, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return r.json(); });
	}
	// Counted here because a command that locks the database, such as db export, can hold up the poll requests.
	function tick() {
		status.textContent = 'Running… ' + Math.floor((Date.now() - started) / 1000) + ' s' + (failures ? ' (connection problem, retry ' + failures + ')' : '');
	}
	function poll() {
		post('terminal_wp_cli_poll', { out: outOff, err: errOff }).then(function (res) {
			if (!res.success) { clearInterval(clock); status.textContent = (res.data && res.data.message) || 'Error'; stop.remove(); return; }
			var d = res.data; failures = 0;
			if (d.out) { showOut(d.out); out.scrollTop = out.scrollHeight; }
			if (d.err) { showErr(d.err); errWrap.hidden = false; }
			outOff = d.out_off; errOff = d.err_off;
			if (d.done) {
				clearInterval(clock);
				status.textContent = 'Finished after ' + d.elapsed + ' s, exit code ' + d.exit;
				stop.remove();
				document.getElementById('terminal-wp-cli-files').outerHTML = d.files;
				post('terminal_wp_cli_poll', { received: 1 }).catch(function () {});
			} else {
				setTimeout(poll, 1000);
			}
		}).catch(function () {
			failures++;
			setTimeout(poll, Math.min(10000, 1000 * failures));
		});
	}
	stop.addEventListener('click', function () {
		stop.disabled = true;
		post('terminal_wp_cli_stop').then(function (res) {
			if (!res.success) { alert((res.data && res.data.message) || 'Could not stop the job.'); stop.disabled = false; }
		});
	});
	tick();
	clock = setInterval(tick, 1000);
	poll();
})();
JS
		);
	}

	/* ------------------------------------------------------------------ */
	/* Audit log                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Writes one audit line with error_log():
	 *   Terminal for WP-CLI: event="run" user="admin" user_id=1 ip="1.2.3.4" site="https://..." ...
	 *
	 * Destination: PHP's error_log setting (the host's log), or the web server's
	 * error log when that setting is empty. Exception: if error_log points to a
	 * file inside the WordPress folder (e.g. wp-content/debug.log with
	 * WP_DEBUG_LOG), which can be downloadable by URL, the line goes straight to
	 * the web server's error log instead (error_log() message type 4).
	 *
	 * Every value is JSON-encoded, so line breaks and control characters in a
	 * command or file name cannot forge extra log lines.
	 */
	private static function log( $event, array $fields = [] ) {
		$user = wp_get_current_user();
		$data = [
			'event'   => $event,
			'user'    => ( $user && $user->exists() ) ? $user->user_login : '-',
			'user_id' => ( $user && $user->exists() ) ? (int) $user->ID : 0,
			'ip'      => isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '-',
			'site'    => home_url(),
		] + $fields;

		$parts = [];
		foreach ( $data as $key => $value ) {
			$parts[] = $key . '=' . json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		}
		$line = 'Terminal for WP-CLI: ' . implode( ' ', $parts );

		error_log( $line, self::is_inside( (string) ini_get( 'error_log' ), ABSPATH ) ? 4 : 0 );
	}

	/**
	 * Whether a file is in a folder or in one of its subfolders.
	 *
	 * @param string $file   Absolute path; the file need not exist. False for '' and relative paths.
	 * @param string $folder Absolute path. False for '', which is what an unknown folder is.
	 * @return bool
	 */
	private static function is_inside( $file, $folder ) {
		if ( '' === $file || '/' !== $file[0] || '' === $folder ) {
			return false;
		}
		$dir  = realpath( dirname( $file ) );
		$root = realpath( $folder );
		return $dir && $root && 0 === strpos( $dir . '/', rtrim( $root, '/' ) . '/' );
	}

	/**
	 * The log file log() writes to, when it is in the public folder of the website.
	 *
	 * @return string Absolute path, or '' when the log is elsewhere or its place is unknown: with no
	 *                error_log setting, and for a file in the WordPress folder, log() writes to the
	 *                web server's log, and PHP can't tell where that is.
	 */
	private static function public_log() {
		$file = (string) ini_get( 'error_log' );
		$web  = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) ? $_SERVER['DOCUMENT_ROOT'] : '';
		if ( '' === $file || 'syslog' === $file ) {
			return '';
		}
		if ( '/' !== $file[0] ) {
			// PHP creates a file without a path in the folder of the running script, here wp-admin.
			$file = getcwd() . '/' . $file;
			return self::is_inside( $file, ABSPATH ) || self::is_inside( $file, $web ) ? $file : '';
		}
		return self::is_inside( $file, $web ) && ! self::is_inside( $file, ABSPATH ) ? $file : '';
	}

	/**
	 * Command arguments for the log, with the values of password options and of `config set`
	 * replaced by ***.
	 *
	 * @param string[] $args Arguments as typed, without the leading `wp`.
	 * @return string[]
	 */
	private static function redact( array $args ) {
		$args = array_map( function ( $a ) {
			return preg_replace( '/^(--(?:user_pass|user-pass|password|pass|dbpass|db_pass|admin_password)=).*$/is', '$1***', $a );
		}, $args );

		// `config set <name> <value>`; options such as --type=constant can stand anywhere.
		$words = [];
		foreach ( $args as $i => $a ) {
			if ( 0 !== strpos( $a, '--' ) ) {
				$words[] = $i;
			}
		}
		if ( isset( $words[3] ) && 'config' === $args[ $words[0] ] && 'set' === $args[ $words[1] ] ) {
			foreach ( array_slice( $words, 3 ) as $i ) {
				$args[ $i ] = '***';
			}
		}
		return $args;
	}

	/** Nonce check that logs the failure before stopping (replaces check_admin_referer()). */
	private static function verify_nonce( $action ) {
		$nonce = self::req_string( $_REQUEST, '_wpnonce' );
		if ( ! wp_verify_nonce( $nonce, $action ) ) {
			self::log( 'bad_nonce', [ 'for' => $action ] );
			wp_die( 'The link or form has expired. Reload the page and try again.', 403 );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Files in the working directory                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Resolves a file name from a request to a regular file directly inside the
	 * working directory. Rejects paths, "..", and symlinks pointing elsewhere.
	 *
	 * @return string|false Absolute path, or false.
	 */
	private static function resolve_file( $name ) {
		$name = (string) $name;
		if ( '' === $name || false !== strpos( $name, "\0" ) || basename( $name ) !== $name || '.' === $name || '..' === $name ) {
			return false;
		}
		$dir  = realpath( self::workdir() );
		$real = realpath( $dir . '/' . $name );
		if ( false === $dir || false === $real || dirname( $real ) !== $dir || ! is_file( $real ) ) {
			return false;
		}
		return $real;
	}

	/**
	 * Files that Delete refuses: WordPress core files in the root (index.php,
	 * wp-*.php, xmlrpc.php, license.txt, readme.html) and server/PHP config
	 * files (.htaccess, .htpasswd, .user.ini, php.ini, web.config, wordfence-waf.php).
	 */
	private static function is_protected( $name ) {
		$fixed = [ 'index.php', 'xmlrpc.php', 'license.txt', 'readme.html', '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config', 'wordfence-waf.php' ];
		return in_array( strtolower( $name ), $fixed, true ) || 1 === preg_match( '/^wp-.*\.php$/i', $name );
	}

	/** Regular files directly in the working directory, newest first. */
	private static function list_files() {
		$dir   = self::workdir();
		$files = [];
		foreach ( (array) @scandir( $dir ) as $name ) {
			$path = $dir . '/' . $name;
			// Same check as download/delete, so every listed file can be acted on
			// (skips folders and symlinks that point outside this directory).
			if ( false === self::resolve_file( $name ) ) {
				continue;
			}
			$files[] = [
				'name'      => $name,
				'size'      => (int) @filesize( $path ),
				'mtime'     => (int) @filemtime( $path ),
				'protected' => self::is_protected( $name ) || self::is_protected( basename( (string) realpath( $path ) ) ),
			];
		}
		usort( $files, function ( $a, $b ) {
			return $b['mtime'] - $a['mtime'];
		} );
		return $files;
	}

	/** Prints the file table, for the page and for the last ajax_poll() response of a job. */
	private static function files_table() {
		?>
		<table id="terminal-wp-cli-files" class="widefat striped" style="max-width:1000px">
			<thead><tr><th>Name</th><th style="text-align:right">Size</th><th>Modified</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( self::list_files() as $f ) : ?>
				<?php
				$download = wp_nonce_url(
					add_query_arg( [ 'action' => 'terminal_wp_cli_download', 'file' => rawurlencode( $f['name'] ) ], admin_url( 'admin-post.php' ) ),
					self::NONCE_DOWNLOAD
				);
				?>
				<tr>
					<td><code><?php echo self::h( $f['name'] ); ?></code></td>
					<td style="text-align:right"><?php echo esc_html( size_format( $f['size'], 1 ) ?: '0 B' ); ?></td>
					<td><?php echo esc_html( wp_date( 'Y-m-d H:i:s', $f['mtime'] ) ); ?></td>
					<td style="white-space:nowrap">
						<a class="button button-small" href="<?php echo esc_url( $download ); ?>">Download</a>
						<?php if ( $f['protected'] ) : ?>
							<span class="description">protected</span>
						<?php else : ?>
						<form method="post" style="display:inline"
							onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( 'Permanently delete ' . $f['name'] . '?', JSON_INVALID_UTF8_SUBSTITUTE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) ); ?>);">
							<?php wp_nonce_field( self::NONCE_DELETE ); ?>
							<input type="hidden" name="wpcli_delete" value="<?php echo esc_attr( rawurlencode( $f['name'] ) ); ?>">
							<button type="submit" class="button button-small button-link-delete">Delete</button>
						</form>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/** admin-post.php?action=terminal_wp_cli_download&file=...&_wpnonce=... */
	public static function download() {
		if ( ! self::allowed() ) {
			self::log( 'forbidden', [ 'for' => 'download' ] );
			wp_die( 'Forbidden', 403 );
		}
		self::verify_nonce( self::NONCE_DOWNLOAD );

		$requested = self::req_string( $_GET, 'file' );
		$file      = self::resolve_file( $requested );
		if ( false === $file ) {
			self::log( 'download', [ 'file' => $requested, 'result' => 'not_found' ] );
			wp_die( 'File not found.', 404 );
		}
		self::log( 'download', [ 'file' => $requested, 'bytes' => (int) filesize( $file ), 'result' => 'sent' ] );

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		$name  = basename( $file );
		$ascii = preg_replace( '/[^\x20-\x7E]|["\\\\]/', '_', $name );   // quoted-string safe: printable ASCII, no " or \
		header( 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* WP-CLI download                                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Downloads the current wp-cli.phar into wp-content/uploads/terminal-wp-cli/.
	 * 1. Downloads PHAR_URL to a temporary file (WordPress download_url()).
	 * 2. Downloads the published SHA-512 checksum and compares it with the file.
	 * 3. Moves the file into place as wp-cli.phar (rename, so a half-written file
	 *    never replaces a working one) and runs `wp --version` to confirm it starts.
	 *
	 * @return array [ 'ok' => bool, 'message' => string ]
	 */
	private static function install_phar() {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$tmp = download_url( self::PHAR_URL, 300 );
		if ( is_wp_error( $tmp ) ) {
			return [ 'ok' => false, 'message' => 'Download failed: ' . $tmp->get_error_message() ];
		}

		$sum = wp_safe_remote_get( self::PHAR_SHA_URL, [ 'timeout' => 30 ] );
		$expected = is_wp_error( $sum ) ? '' : strtolower( (string) strtok( trim( wp_remote_retrieve_body( $sum ) ), " \t\r\n" ) );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $sum ) || 1 !== preg_match( '/^[0-9a-f]{128}$/', $expected ) ) {
			@unlink( $tmp );
			return [ 'ok' => false, 'message' => 'Could not get the SHA-512 checksum, so the download was not installed.' ];
		}
		if ( ! hash_equals( $expected, hash_file( 'sha512', $tmp ) ) ) {
			@unlink( $tmp );
			return [ 'ok' => false, 'message' => 'The downloaded file does not match the published SHA-512 checksum. Not installed.' ];
		}

		$dir = self::download_dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			@unlink( $tmp );
			return [ 'ok' => false, 'message' => 'Could not create the folder ' . $dir ];
		}
		if ( ! @is_file( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );   // no directory listing
		}
		$target  = $dir . '/wp-cli.phar';
		$partial = $dir . '/wp-cli.phar.part';
		if ( ! @copy( $tmp, $partial ) ) {
			$err = error_get_last();
			@unlink( $tmp );
			return [ 'ok' => false, 'message' => 'Could not write to ' . $dir . ( $err ? ': ' . $err['message'] : '' ) ];
		}
		@unlink( $tmp );
		@chmod( $partial, 0644 );
		if ( ! @rename( $partial, $target ) ) {
			$err = error_get_last();
			@unlink( $partial );
			return [ 'ok' => false, 'message' => 'Could not save wp-cli.phar' . ( $err ? ': ' . $err['message'] : '' ) ];
		}

		$check = self::run_proc_open( [ self::php_bin(), $target, '--version' ] );
		if ( ! $check['started'] ) {
			$status = 'could not start it to read the version: ' . $check['error'];
		} elseif ( '' !== trim( $check['stdout'] ) ) {
			$status = trim( $check['stdout'] );
		} else {
			$status = '`wp --version` exited with code ' . (int) $check['code'] . ': ' . trim( strtok( (string) $check['stderr'], "\n" ) );
		}
		return [
			'ok'      => true,
			'message' => 'Installed ' . $target . ' (SHA-512 verified). ' . $status,
		];
	}

	/* ------------------------------------------------------------------ */
	/* Admin page                                                           */
	/* ------------------------------------------------------------------ */

	public static function page() {
		if ( ! self::allowed() ) {
			self::log( 'forbidden', [ 'for' => 'page' ] );
			wp_die( 'Forbidden', 403 );
		}

		$php     = self::php_bin();
		$wpcli   = self::wpcli();
		$job     = null;
		$command = '';
		$result  = null;
		$error   = '';
		$notice  = '';

		self::cleanup_jobs();

		if ( isset( $_POST['terminal_wp_cli_install'] ) ) {
			self::verify_nonce( self::NONCE_INSTALL );
			self::log( 'install_wpcli', [ 'url' => self::PHAR_URL, 'result' => 'started' ] );
			$installed = self::install_phar();
			self::log( 'install_wpcli', [ 'url' => self::PHAR_URL, 'result' => $installed['ok'] ? 'installed' : 'failed', 'message' => $installed['message'] ] );
			if ( $installed['ok'] ) {
				$notice = $installed['message'];
			} else {
				$error = $installed['message'];
			}
			$wpcli = self::wpcli();
		}

		if ( isset( $_POST['wpcli_delete'] ) ) {
			self::verify_nonce( self::NONCE_DELETE );
			$name = rawurldecode( self::req_string( $_POST, 'wpcli_delete' ) );   // sent rawurlencode()d
			$file = self::resolve_file( $name );
			if ( false === $file ) {
				$error = 'File not found: ' . $name;
				self::log( 'delete', [ 'file' => $name, 'result' => 'not_found' ] );
			} elseif ( self::is_protected( $name ) || self::is_protected( basename( $file ) ) ) {
				// Second check: a symlink with an innocent name pointing to e.g. wp-config.php.
				$error = 'Protected file, not deleted: ' . $name;
				self::log( 'delete', [ 'file' => $name, 'result' => 'refused_protected' ] );
			} elseif ( @unlink( self::workdir() . '/' . $name ) ) {
				// Removes the directory entry itself (for a symlink: the link, not its target).
				$notice = 'Deleted: ' . $name;
				self::log( 'delete', [ 'file' => $name, 'result' => 'deleted' ] );
			} else {
				$err   = error_get_last();
				$error = 'Could not delete ' . $name . ( $err ? ': ' . $err['message'] : '' );
				self::log( 'delete', [ 'file' => $name, 'result' => 'failed', 'error' => $err ? $err['message'] : '' ] );
			}
		}

		if ( isset( $_POST['wpcli_command'] ) ) {
			self::verify_nonce( self::NONCE );
			$command = trim( self::req_string( $_POST, 'wpcli_command' ) );
			$command = preg_replace( '/^wp\s+/', '', $command );   // Allow "wp ..." too.

			if ( '' === $wpcli['path'] ) {
				$error = 'No WP-CLI found: the host has no `wp` command that this plugin can see. Use the "Download WP-CLI" button.';
			} elseif ( '' !== $command ) {
				$args = self::parse_args( $command );
				if ( is_wp_error( $args ) ) {
					$error = $args->get_error_message();
				} else {
					// Logged before running, so an attempt is recorded even if the
					// request dies (timeout) before the command finishes.
					self::log( 'run', [ 'args' => self::redact( $args ) ] );
					$job = self::start_job( $args );
					if ( $job['ok'] ) {
						self::log( 'run_background', [ 'job' => $job['job'] ] );
					} else {
						// Background start failed: run inside this request (request timeouts apply).
						self::log( 'run_background', [ 'result' => 'failed', 'error' => $job['error'] ] );
						$result = self::run( $args );
						$result['background_error'] = $job['error'];
						self::log( 'run_end', [
							'args'   => self::redact( $args ),
							'method' => $result['method'],
							'exit'   => $result['started'] ? (int) $result['code'] : null,
							'error'  => $result['started'] ? '' : (string) $result['error'],
						] );
					}
				}
			}
		}

		$public_log = self::public_log();
		?>
		<div class="wrap">
			<h1>WP-CLI</h1>
			<?php if ( '' !== $public_log ) : ?>
				<div class="notice notice-warning">
					<p><strong>⚠️ The log of this plugin may be public.</strong> Every command, download and deletion is written to <code><?= self::h( $public_log ) ?></code>, which is in the public folder of the website. Unless the server blocks access to this file, anyone can read it in a browser.</p>
					<p>Ask your host to move the log or block access to it. Until then, don't type passwords, API keys or other secrets in commands.</p>
				</div>
			<?php endif; ?>
			<div style="line-height:2">
				PHP: <code><?php echo esc_html( $php ); ?></code><br>
				WP-CLI: <?php if ( '' !== $wpcli['path'] ) : ?>
					<code><?php echo esc_html( $wpcli['path'] ); ?></code> (<?php echo esc_html( $wpcli['source'] ); ?>)
				<?php else : ?>
					<strong>not found</strong>
				<?php endif; ?>
				<form method="post" style="display:inline;margin-left:6px">
					<?php wp_nonce_field( self::NONCE_INSTALL ); ?>
					<input type="hidden" name="terminal_wp_cli_install" value="1">
					<button type="submit" class="button button-small"><?php echo @is_file( self::downloaded_phar() ) ? 'Update WP-CLI' : 'Download WP-CLI'; ?></button>
				</form>
				<span class="description">from <a href="<?php echo esc_url( self::PHAR_URL ); ?>" target="_blank" rel="noopener noreferrer">github.com/wp-cli/builds</a> to <code><?php echo esc_html( self::downloaded_phar() ); ?></code><?php if ( @is_file( self::downloaded_phar() ) ) : ?>, downloaded <?php echo esc_html( wp_date( 'Y-m-d H:i', (int) filemtime( self::downloaded_phar() ) ) ); ?><?php endif; ?></span><br>
				WordPress: <code><?php echo esc_html( rtrim( ABSPATH, '/' ) ); ?></code> (added as <code>--path</code> unless you pass one)<br>
				<?php if ( is_multisite() ) : ?>
					Site: commands run on the main site unless you add <code>--url=&lt;site address&gt;</code><br>
				<?php endif; ?>
				Working directory: <code><?php echo esc_html( self::workdir() ); ?></code> (relative paths and default output files go here; this is the public web root)
			</div>
			<form method="post">
				<?php wp_nonce_field( self::NONCE ); ?>
				<p>
					<code>wp</code>
					<input type="text" name="wpcli_command" class="large-text code" style="width:80%"
						value="<?php echo self::h( $command ); ?>" placeholder="plugin list" autofocus>
					<?php submit_button( 'Run', 'primary', 'submit', false ); ?>
				</p>
				<p class="description">
					No STDIN: add <code>--yes</code> to commands that ask for confirmation.
					Command reference:
					<a href="https://developer.wordpress.org/cli/commands/" target="_blank" rel="noopener noreferrer">WP-CLI Commands (developer.wordpress.org)</a>
				</p>
			</form>

			<?php if ( $error ) : ?>
				<div class="notice notice-error"><p><?php echo self::h( $error ); ?></p></div>
			<?php endif; ?>
			<?php if ( $notice ) : ?>
				<div class="notice notice-success"><p><?php echo self::h( $notice ); ?></p></div>
			<?php endif; ?>

			<?php if ( $job && $job['ok'] ) : ?>
				<h2>Result</h2>
				<div id="terminal-wp-cli-job"
					data-job="<?php echo esc_attr( $job['job'] ); ?>"
					data-nonce="<?php echo esc_attr( wp_create_nonce( self::NONCE_JOB ) ); ?>"
					data-ajax="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
					<p>
						Method: background job (not limited by the request timeout)<br>
						<strong id="terminal-wp-cli-status">Starting…</strong>
						<button type="button" class="button button-small" id="terminal-wp-cli-stop">Stop</button>
					</p>
					<h3>STDOUT</h3>
					<pre id="terminal-wp-cli-out" style="background:#1d2327;color:#f0f0f1;padding:12px;overflow:auto;max-height:70vh;min-height:3em"></pre>
					<div id="terminal-wp-cli-err-wrap" hidden>
						<h3>STDERR</h3>
						<pre id="terminal-wp-cli-err" style="background:#3c1618;color:#f0f0f1;padding:12px;overflow:auto;max-height:40vh"></pre>
					</div>
					<noscript><p>JavaScript is needed to show the output of background jobs.</p></noscript>
				</div>
				<details>
					<summary>Arguments passed</summary>
					<pre><?php echo self::h( implode( "\n", $job['argv'] ) ); ?></pre>
				</details>
			<?php endif; ?>

			<?php if ( $result ) : ?>
				<h2>Result</h2>
				<p>
					<?php if ( ! empty( $result['background_error'] ) ) : ?>
						Could not start a background job (<?php echo self::h( $result['background_error'] ); ?>), so the command ran inside this page request, with PHP's time limit lifted and keepalive output every 10 s. A total request time limit set by the server can still end it.<br>
					<?php endif; ?>
					Method: <?php echo esc_html( $result['method'] ); ?><br>
					<?php if ( ! empty( $result['first'] ) ) : ?>
						proc_open attempt: <?php echo self::h( $result['first']['started'] ? 'exit ' . $result['first']['code'] . ( '' !== $result['first']['stderr'] ? ' - ' . trim( $result['first']['stderr'] ) : '' ) : $result['first']['error'] ); ?><br>
					<?php endif; ?>
					<?php if ( $result['started'] ) : ?>
						Exit code: <strong><?php echo (int) $result['code']; ?></strong>
					<?php else : ?>
						<strong>Did not run:</strong> <?php echo self::h( $result['error'] ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $result['started'] ) : ?>
					<h3>STDOUT</h3>
					<pre style="background:#1d2327;color:#f0f0f1;padding:12px;overflow:auto;max-height:70vh"><?php echo self::h( $result['stdout'] ); ?></pre>
					<?php if ( null !== $result['stderr'] && '' !== $result['stderr'] ) : ?>
						<h3>STDERR</h3>
						<pre style="background:#3c1618;color:#f0f0f1;padding:12px;overflow:auto;max-height:40vh"><?php echo self::h( $result['stderr'] ); ?></pre>
					<?php endif; ?>
				<?php endif; ?>
				<details>
					<summary>Arguments passed</summary>
					<pre><?php echo self::h( implode( "\n", $result['argv'] ) ); ?></pre>
				</details>
			<?php endif; ?>

			<h2>Files in <code><?php echo esc_html( self::workdir() ); ?></code></h2>
			<p class="description">Files only (no folders), newest first. Delete is permanent; WordPress core and server config files cannot be deleted here.</p>
			<?php self::files_table(); ?>
		</div>
		<?php
	}
}

Terminal_WP_CLI::init();
