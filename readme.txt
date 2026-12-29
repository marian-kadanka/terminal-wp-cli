=== Terminal for WP-CLI ===
Contributors: mariankadanka
Donate link: https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=marian.kadanka@gmail.com&item_name=Donation+for+Marian+Kadanka
Tags: wp-cli, cli, console, terminal, database
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run WP-CLI commands from the WordPress admin (Tools > WP-CLI). Uses the host's WP-CLI or a one-click download; file list; audit log.

== Description ==

Terminal for WP-CLI adds a page under **Tools > WP-CLI** (on multisite: **Network Admin > Settings > WP-CLI**) where administrators can run [WP-CLI](https://wp-cli.org/) commands on sites without SSH access, see their output, and download or delete files that commands create (for example a `wp db export` dump).

= Features =

* Type a command with or without the leading `wp`, e.g. `plugin list` or `wp db export`.
* Long commands do not time out: each command runs as a background job, independent of PHP's and the web server's request time limits. Output appears while the command runs, and a Stop button ends it.
* Output and error output (STDOUT and STDERR) are shown separately, together with the exit code.
* Uses the host's own `wp` command when there is one. Otherwise the "Download WP-CLI" button downloads the official build, verifies its SHA-512 checksum and saves it to `wp-content/uploads/terminal-wp-cli/`. A downloaded copy is used in preference to the host's `wp`.
* Commands run without a shell: arguments are passed to PHP directly with `proc_open()`. If the host refuses that, the plugin falls back to `popen()` with every unsafe argument quoted.
* File list of the WordPress root folder, newest first, with Download and Delete. WordPress core files and server configuration files (`wp-config.php`, `index.php`, `wp-*.php`, `.htaccess`, `.user.ini`, `php.ini` and others) cannot be deleted.
* Link to the [WP-CLI command reference](https://developer.wordpress.org/cli/commands/).

= Security =

* Only users with the administrator role who are allowed to install plugins can use it; on multisite, only super administrators.
* The plugin is disabled entirely when `DISALLOW_FILE_MODS` is set, because WP-CLI can install and change code.
* Every action (run, delete, download) is protected by a WordPress nonce.
* Every command, delete, download, refused access and failed nonce check is written to the server's error log with `error_log()`, one line per event, starting with `Terminal for WP-CLI:`. Values of `--user_pass=`, `--password=` and similar options, and the value given to `config set`, are logged as `***`.
* **Other secrets in a command are logged as typed**, for example a password inside `eval` or `db query`, or an API key given to `option update`. Anyone who can read the server's error log can see them.

Note: like the plugin and theme editors, this plugin gives administrators full control of the site, including running PHP code (`wp eval`) and database queries (`wp db query`).

= Requirements =

* A PHP command-line (CLI) binary on the server.
* `proc_open()` or `popen()` must be enabled and allowed by the host. Some hosts block starting programs from PHP; the plugin cannot work there.

= External services =

This plugin connects to GitHub only when an administrator clicks the "Download WP-CLI" (or "Update WP-CLI") button on its page. It then downloads two files from `raw.githubusercontent.com`, the address given in the [WP-CLI installation instructions](https://make.wordpress.org/cli/handbook/guides/installing/):

* `wp-cli.phar` – the current stable WP-CLI build: https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
* `wp-cli.phar.sha512` – its published SHA-512 checksum, used to verify the download.

No site data is sent; GitHub receives the usual information of an HTTP request (such as the server's IP address). GitHub [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service) and [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

WP-CLI's source code: [github.com/wp-cli/wp-cli-bundle](https://github.com/wp-cli/wp-cli-bundle). WP-CLI and the packages it bundles are licensed under MIT or BSD-3-Clause, both GPL-compatible.

== Installation ==

1. Upload the `terminal-wp-cli` folder to `/wp-content/plugins/`, or install the zip via Plugins > Add New > Upload Plugin.
2. Activate the plugin.
3. Open Tools > WP-CLI, or Network Admin > Settings > WP-CLI on multisite. If the page shows "WP-CLI: not found" (the host has no `wp` command), click "Download WP-CLI".

Optional settings, in `wp-config.php`:

* `define( 'TERMINAL_WP_CLI_PHP', '/usr/bin/php' );` – PHP CLI binary to use. Default: `/usr/phpXY/bin/php` matching the site's PHP version if it exists, then `php` from PATH, otherwise `php` in the folder where the site's PHP is installed.
* `define( 'TERMINAL_WP_CLI_PHAR', '/path/to/wp-cli.phar' );` – WP-CLI to use, overriding both the downloaded copy and the host's `wp`.
* `define( 'TERMINAL_WP_CLI_PATH', '/usr/local/bin:/usr/bin:/bin' );` – PATH given to WP-CLI. Default: the server's PATH plus the standard system folders and the WordPress folder.

== Frequently Asked Questions ==

= Which WP-CLI does the plugin run? =

The first one found of: `TERMINAL_WP_CLI_PHAR` from `wp-config.php`; the copy downloaded with the "Download WP-CLI" button; the host's own `wp` command, including one in the `bin` folder of the account's home folder or next to the WordPress folder; `wp-cli.phar` placed manually in this plugin's folder (for example added to the plugin zip before uploading it), in the folder above WordPress or in the WordPress folder; a file named `wp` in the WordPress folder. Files placed manually are used only when they are PHP files, as the official `wp-cli.phar` is. A copy in the plugin's folder is deleted when the plugin is updated. The page shows which one is used.

= Which site do commands run on in a multisite network? =

The main site, as when you run WP-CLI in a shell. To run a command on another site, add `--url=<site address>`, for example `option get home --url=example.com/shop`. Some commands, such as `site list` or `plugin install`, work on the whole network.

= Where do files created by commands go? =

The working directory is the WordPress root folder. That folder is usually public, so delete dumps after downloading them, or write them elsewhere with an absolute path (`wp db export /path/outside/webroot/backup.sql`).

= How are long-running commands handled? =

The command is started in the background by `runner.php` (run with the PHP CLI binary), and the page fetches new output every second. Closing the page does not stop the command; the Stop button does. While the command runs, its output is kept in WordPress's temporary folder (usually the system `/tmp`), in a folder only the account PHP runs under can open. It is deleted as soon as the page has shown all of it. If the page was closed before that, a WordPress scheduled event deletes it about a day after the command ended. If the host does not allow starting the command in the background, it runs inside the page request instead: PHP's time limit is lifted, the command keeps running if the browser disconnects, and a short keepalive comment is sent every 10 seconds so the web server's read timeout does not end it. A total request time limit set by the server (for example PHP-FPM's `request_terminate_timeout`) cannot be changed by a plugin and still applies.

= A command asks for confirmation and stops =

Commands get no keyboard input. Add `--yes` to commands that ask for confirmation.

= "Class Phar not found" =

The PHP CLI binary is loading a configuration that does not enable the Phar extension. The plugin removes the `PHPRC` environment variable for this reason; if the error remains, point `TERMINAL_WP_CLI_PHP` to a PHP CLI binary that has Phar.

= "The mysqldump or mariadb-dump binary is not available" =

WP-CLI finds these programs only through PATH. The plugin adds the standard system folders and the WordPress folder to it, so if the server has neither program, an executable `mysqldump` uploaded to the WordPress folder is used. For any other folder, set `TERMINAL_WP_CLI_PATH`.

On hosts whose PHP is built with `--enable-sigchild`, WP-CLI 3 can show this error although the program is in PATH. The plugin works around it, see the next question. If the error remains there, the host's command line PHP may have neither the `pcntl` nor the `FFI` extension enabled; WP-CLI 2.12 does not have this problem.

= "'mariadb-dump': No such file or directory" =

This is a bug in WP-CLI 2.12.0 (https://github.com/wp-cli/wp-cli/issues/6097), fixed in WP-CLI 3.0.0. It affects servers with MariaDB older than 10.5, for example OVH shared hosting, where the program is still called `mysqldump`. Before each `wp db` command, the plugin runs `mariadb-dump --version`. If there is no such program, it has WP-CLI load `use-mysqldump.php` before the command, which makes WP-CLI use `mysqldump`.

= Why does the plugin use pcntl or FFI? =

Only to get correct exit codes on hosts whose PHP is built with `--enable-sigchild` (for example OVH shared hosting). On other hosts this code is skipped.

Every program reports an exit code when it ends; 0 means success. PHP built with that option has its own handler for the system's "a program has ended" signal (SIGCHLD), and that handler discards the exit code. PHP then often reports -1 even when the program succeeded. WP-CLI 3 checks these codes, so it decides that `mysqldump` is not available and `wp db export` fails.

PHP has no setting to switch the handler off. On such hosts, `runner.php` therefore restores the system's default handling of that one signal, for itself and, loaded with WP-CLI's `--require` option, for WP-CLI: with `pcntl_signal()` if the `pcntl` extension is available, otherwise by calling the C function `signal()` through the `FFI` extension. This happens only in the command line processes the plugin starts, never in the PHP that serves the website, and nothing from the request is passed to it. If neither extension is available, nothing changes.

= Commands fail with "Permission denied" =

The host refuses to start the command. Ask the host whether running PHP CLI commands from PHP is allowed.

== Changelog ==

= 1.8.1 =
* First release on WordPress.org.
