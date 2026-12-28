=== Terminal for WP-CLI ===
Contributors: mariankadanka
Donate link: https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=marian.kadanka@gmail.com&item_name=Donation+for+Marian+Kadanka
Tags: wp-cli, cli, console, terminal, database
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run WP-CLI commands from the WordPress admin (Tools > WP-CLI). Bundles WP-CLI, lists files for download or deletion, logs every action.

== Description ==

Terminal for WP-CLI adds a page under **Tools > WP-CLI** where administrators can run [WP-CLI](https://wp-cli.org/) commands on sites without SSH access, see their output, and download or delete files that commands create (for example a `wp db export` dump).

= Features =

* Type a command with or without the leading `wp`, e.g. `plugin list` or `wp db export`.
* Output and error output (STDOUT and STDERR) are shown separately, together with the exit code.
* WP-CLI is bundled, so nothing has to be installed on the server.
* Commands run without a shell: arguments are passed to PHP directly with `proc_open()`. If the host refuses that, the plugin falls back to `popen()` with every unsafe argument quoted.
* File list of the WordPress root folder, newest first, with Download and Delete. WordPress core files and server configuration files (`wp-config.php`, `index.php`, `wp-*.php`, `.htaccess`, `.user.ini`, `php.ini` and others) cannot be deleted.
* Link to the [WP-CLI command reference](https://developer.wordpress.org/cli/commands/).

= Security =

* Only users with the administrator role can use it; on multisite, only super administrators.
* The plugin is disabled entirely when `DISALLOW_FILE_MODS` is set, because WP-CLI can install and change code.
* Every action (run, delete, download) is protected by a WordPress nonce.
* Every command, delete, download, refused access and failed nonce check is written to the server's error log with `error_log()`, one line per event, starting with `Terminal for WP-CLI:`. Values of `--user_pass=`, `--password=` and similar options are logged as `***`.

Note: like the plugin and theme editors, this plugin gives administrators full control of the site, including running PHP code (`wp eval`) and database queries (`wp db query`).

= Requirements =

* A PHP command-line (CLI) binary on the server.
* `proc_open()` or `popen()` must be enabled and allowed by the host. Some hosts block starting programs from PHP; the plugin cannot work there.

= Bundled software =

`wp-cli.phar` is the official WP-CLI 3.0.1 build from [github.com/wp-cli/builds](https://github.com/wp-cli/builds). Source code: [github.com/wp-cli/wp-cli-bundle](https://github.com/wp-cli/wp-cli-bundle). WP-CLI and the packages it bundles are licensed under MIT or BSD-3-Clause, both GPL-compatible.

== Installation ==

1. Upload the `terminal-for-wp-cli` folder to `/wp-content/plugins/`, or install the zip via Plugins > Add New > Upload Plugin.
2. Activate the plugin.
3. Open Tools > WP-CLI.

Optional settings, in `wp-config.php`:

* `define( 'TERMINAL_FOR_WP_CLI_PHP', '/usr/bin/php' );` – PHP CLI binary to use. Default: `/usr/phpXY/bin/php` matching the site's PHP version if it exists, otherwise `php` from PATH.
* `define( 'TERMINAL_FOR_WP_CLI_PHAR', '/path/to/wp-cli.phar' );` – WP-CLI to use instead of the bundled one.
* `define( 'TERMINAL_FOR_WP_CLI_PATH', '/usr/local/bin:/usr/bin:/bin' );` – PATH given to WP-CLI. Default: the server's PATH plus the standard system folders.

== Frequently Asked Questions ==

= Where do files created by commands go? =

The working directory is the WordPress root folder. That folder is usually public, so delete dumps after downloading them, or write them elsewhere with an absolute path (`wp db export /path/outside/webroot/backup.sql`).

= A command asks for confirmation and stops =

Commands get no keyboard input. Add `--yes` to commands that ask for confirmation.

= "Class Phar not found" =

The PHP CLI binary is loading a configuration that does not enable the Phar extension. The plugin removes the `PHPRC` environment variable for this reason; if the error remains, point `TERMINAL_FOR_WP_CLI_PHP` to a PHP CLI binary that has Phar.

= "The mysqldump or mariadb-dump binary is not available" =

WP-CLI finds these programs only through PATH. Set `TERMINAL_FOR_WP_CLI_PATH` to include the folder that contains them.

= Commands fail with "Permission denied" =

The host refuses to start the command. Ask the host whether running PHP CLI commands from PHP is allowed.

== Changelog ==

= 1.5.0 =
* First release on WordPress.org.
