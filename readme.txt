=== Terminal for WP-CLI ===
Contributors: mariankadanka
Donate link: https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=marian.kadanka@gmail.com&item_name=Donation+for+Marian+Kadanka
Tags: wp-cli, terminal, command line, console, shared hosting
Requires at least: 5.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.8.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run WP-CLI commands from the WordPress admin, without SSH. Made for shared hosting and restricted servers where you have no shell access.

== Description ==

**Terminal for WP-CLI lets you run [WP-CLI](https://wp-cli.org/) commands in your browser, on servers where you can't log in with SSH.** Type a command on a page in the WordPress admin, watch its output as it arrives, and download the files it creates.

**⚠️ Warning: every command you run is written to the server's error log**, with your user name and IP address. So are stopped commands, downloads, deletions and refused access. On a host that isn't set up properly, anyone may be able to open that log in a browser. Don't type passwords, API keys or other secrets in commands, and make sure the log is not public, or ask your host. The plugin's page shows a warning when it finds that the log is in the public folder of the website.

= Why this plugin exists =

WP-CLI is the command line tool for WordPress. It exports databases, replaces URLs after a move, updates plugins and does many other jobs that are slow or impossible in the admin. Normally you need shell access to use it, and many hosting plans don't include that.

Plugins that open a web shell, such as WPTerm, are a good answer on many servers, but not on all. They send every command through a system shell, using PHP functions such as `exec` or `shell_exec`. Some hosts disable those functions or refuse shell commands.

This plugin does one thing only: it runs WP-CLI. It starts WP-CLI directly as a PHP program, without a shell, so it can also work on servers where a web shell doesn't. The host still has to let PHP start programs, see Requirements below.

= What you can do with it =

* Export the database: `wp db export`
* Replace the old address after moving a site: `wp search-replace 'https://old.example' 'https://new.example'` (add `--dry-run` to see the number of changes first)
* Update plugins: `wp plugin update --all`
* Turn off a plugin that causes trouble: `wp plugin deactivate plugin-name`
* Check WordPress files for changes: `wp core verify-checksums`
* Clear the object cache and expired transients: `wp cache flush`, `wp transient delete --expired`
* See scheduled events: `wp cron event list`

All commands are listed in the [WP-CLI command reference](https://developer.wordpress.org/cli/commands/).

= Features =

* **Long commands keep running.** Each command runs in the background, outside the time limits for web pages. You see the output live and can end the command with a Stop button.
* **WP-CLI in one click.** The plugin uses the server's own `wp` command if there is one. If not, a button downloads the official WP-CLI and verifies its checksum.
* **Clear results.** Colours, aligned tables and progress bars look as they do in a terminal. Normal output and errors are shown separately, with the exit code.
* **File list.** Download or delete files in the WordPress folder, such as database exports. WordPress core files in it and server configuration files are protected from deletion.
* **Multisite.** Super administrators run commands for the whole network from Network Admin.
* **Log.** Every command, download and deletion is written to the server's error log.

= Security =

Like the plugin and theme editors, this plugin gives full control of the site: WP-CLI can run PHP code and database queries. That's why:

* Only users with the administrator role who are allowed to install plugins can use it; on multisite, only super administrators.
* It is switched off completely when `DISALLOW_FILE_MODS` is set.
* Every action is protected by a WordPress nonce.
* Log lines start with `Terminal for WP-CLI:`. Values of password options such as `--user_pass=`, and the value given to `config set`, are logged as `***`.
* **Other secrets in a command are logged as typed**, for example a password inside `eval` or an API key given to `option update`.

= Requirements =

* Linux or another Unix-like server; Windows servers are not supported.
* A command line (CLI) version of PHP on the server.
* A host that lets PHP start programs, with `proc_open()` or `popen()`. If both are blocked, the plugin can't work.

It has been used on Linux and FreeBSD servers.

= External services =

The plugin connects to GitHub only when an administrator clicks "Download WP-CLI" or "Update WP-CLI". It then downloads two files from the address given in the [WP-CLI installation instructions](https://make.wordpress.org/cli/handbook/guides/installing/):

* the current WP-CLI: https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
* its SHA-512 checksum: https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar.sha512

No site data is sent. GitHub receives what every web request contains, such as the server's IP address: [Terms of Service](https://docs.github.com/en/site-policy/github-terms/github-terms-of-service), [Privacy Statement](https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement).

= Source code and documentation =

The source code, settings and technical details are [on GitHub](https://github.com/marian-kadanka/terminal-wp-cli). This is an independent plugin, not a product of the WP-CLI project.

== Installation ==

1. In the WordPress admin, go to Plugins > Add New, find "Terminal for WP-CLI", install and activate it.
2. Open **Tools > WP-CLI**. On multisite, open **Network Admin > Settings > WP-CLI**.
3. If the page says that WP-CLI was not found, click "Download WP-CLI".
4. Type `plugin list` and click Run to check that it works.

No settings are needed. If the plugin picks the wrong PHP or WP-CLI, you can [set them in wp-config.php](https://github.com/marian-kadanka/terminal-wp-cli#settings).

== Frequently Asked Questions ==

= Can I use WP-CLI without SSH? =

Yes, that's what this plugin is for. It needs a server with command line PHP where PHP is allowed to start programs. You don't need SSH, FTP or a hosting control panel to run commands.

= WPTerm doesn't work on my server. Will this plugin? =

It may. WPTerm runs any shell command and needs one of the PHP functions `exec`, `shell_exec`, `system`, `passthru` or `popen`. This plugin runs only WP-CLI, and starts it without a shell, using `proc_open`. If the host blocks that function, the plugin tries `popen`. If both are blocked, it can't work.

= Can I run other commands, such as ls or git? =

No, only WP-CLI commands. Pipes, redirects and variables don't work either, because no shell is involved.

= Where are the files that commands create? =

In the WordPress folder, unless you give another path. The plugin's page lists them with Download and Delete buttons. That folder is usually public, so delete database exports once you have downloaded them.

= What happens to a long command if I close the page? =

It keeps running, but you can't get back to its output, so leave the page open if you need it. The plugin deletes the output about a day after the command ended.

If the host doesn't allow background programs, the command runs while the page loads. The server's own time limit can then end it.

= A command asks for confirmation and stops =

Commands get no keyboard input. Add `--yes` to the command to confirm in advance. Check the command first: WP-CLI asks mostly before it deletes something.

= Which site do commands run on in a multisite network? =

The main site, as in a shell. For another site, add `--url=<site address>`, for example `wp option get home --url=example.com/shop`.

= Commands fail with "Permission denied" =

The host refuses to start the program. Ask the host whether running command line PHP from PHP is allowed.

= "The mysqldump or mariadb-dump binary is not available" =

`wp db export` needs one of these programs on the server. If the server has neither, you can upload an executable `mysqldump` to the WordPress folder. More in [Troubleshooting](https://github.com/marian-kadanka/terminal-wp-cli#troubleshooting).

= Why does the code use pcntl or FFI? =

Only to get correct exit codes on hosts such as OVH, whose PHP discards them. It affects only the command line programs the plugin starts, never the PHP that serves the website. [Full explanation](https://github.com/marian-kadanka/terminal-wp-cli#exit-codes-pcntl-and-ffi).

== Screenshots ==

1. A long command while it runs: live output, elapsed time and the Stop button.
2. A finished database export, with the file ready to download or delete.
3. A list of plugins, shown as an aligned table like in a terminal.

== Changelog ==

= 1.8.1 =
* First release on WordPress.org.
