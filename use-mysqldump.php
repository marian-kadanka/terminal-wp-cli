<?php
/**
 * Terminal for WP-CLI – makes WP-CLI 2.12.0 export the database with mysqldump on servers
 * that have mysqldump but no mariadb-dump (MariaDB older than 10.5, e.g. OVH shared hosting).
 *
 * The problem: WP-CLI 2.12.0 looks for the text "MariaDB" in the output of `mysql --version`.
 * When it finds it, `wp db export` runs mariadb-dump without checking that the program
 * exists, and stops with "'mariadb-dump': No such file or directory". MariaDB has had a
 * program of that name only since 10.5; before that it was called mysqldump. This is a bug
 * in WP-CLI (https://github.com/wp-cli/wp-cli/issues/6097), fixed in WP-CLI 3.0.0.
 *
 * The fix: WP-CLI does that search with strpos(), called from its namespace WP_CLI\Utils. PHP
 * looks for a function in the current namespace first and uses its built-in one only when
 * there is none, so WP-CLI calls the strpos() below. It answers "not found" to a search for
 * "MariaDB" and passes every other search on to PHP. WP-CLI then uses the programs under their
 * MySQL names (mysqldump, mysql, mysqlcheck), as its versions before 2.12 always did.
 *
 * WP-CLI loads this file before the command, through its --require option. The plugin adds the
 * option only to `db` commands, and only when there is no mariadb-dump program, see
 * build_argv() in terminal-wp-cli.php. Nothing in WP-CLI's own files is changed.
 */

namespace WP_CLI\Utils;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit; // Loaded only by WP-CLI.
}

/**
 * PHP's strpos(), except that "MariaDB" is never found.
 *
 * @param string $haystack Text to search in.
 * @param string $needle   Text to search for.
 * @param int    $offset   Position to start at; negative counts from the end.
 * @return int|false Position of the first match, or false when there is none.
 */
function strpos( $haystack, $needle, $offset = 0 ) {
	return 'MariaDB' === $needle ? false : \strpos( $haystack, $needle, $offset );
}
