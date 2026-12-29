<img src=".wordpress-org/icon.svg" width="96" height="96" alt="Terminal for WP-CLI icon">

# Terminal for WP-CLI

**Run WP-CLI commands from the WordPress admin, without SSH.** A WordPress plugin for shared hosting and restricted servers where you have no SSH or shell access.

It adds a WP-CLI console to your WordPress dashboard: type a [WP-CLI](https://wp-cli.org/) command in the browser, watch its output as it arrives, and download the files it creates.

![Running a long WP-CLI command in the WordPress admin, with live output and a Stop button](.wordpress-org/screenshot-1.png)

> [!WARNING]
> **Every command you run is written to the server's error log**, with your user name and IP address. So are stopped commands, downloads, deletions and refused access. On a host that isn't set up properly, anyone may be able to open that log in a browser.
>
> - Don't type passwords, API keys or other secrets in commands. Only [some of them](#security) are hidden in the log.
> - Make sure the log can't be opened in a browser, or ask your host. The plugin's page shows a warning when it finds that the log is in the public folder of the website.

- [Why this plugin exists](#why-this-plugin-exists)
- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Security](#security)
- [Settings](#settings)
- [Troubleshooting](#troubleshooting)
- [How it works](#how-it-works)
- [Contributing](#contributing)
- [License](#license)

## Why this plugin exists

WP-CLI is the command line tool for WordPress. It exports databases, replaces URLs after a move, updates plugins and does many other jobs that are slow or impossible in the admin. Normally you need shell access to use it, and many hosting plans don't include that.

Plugins that open a web shell, such as [WPTerm](https://wordpress.org/plugins/wpterm/), are a good answer on many servers, but not on all. They send every command through a system shell, using PHP functions such as `exec()` or `shell_exec()`. Some hosts disable those functions. Others let PHP start programs but refuse shell command lines.

Terminal for WP-CLI does one thing only: it runs WP-CLI. It starts WP-CLI directly as a PHP program, without a shell, so it can also work where a web shell doesn't.

| | SSH | Web shell plugin (WPTerm) | Terminal for WP-CLI |
|---|---|---|---|
| Needs shell access to the server | yes | no | no |
| Runs | any command | any non-interactive command | WP-CLI commands only |
| Starts commands with | your shell | a shell, through `exec`, `shell_exec`, `system`, `passthru` or `popen` | `proc_open`, without a shell; `popen` if that fails |
| WP-CLI | must be on the server | must be on the server | the server's own, or downloaded with one click |

It is not a way around a host that forbids PHP to start programs. If both `proc_open()` and `popen()` are blocked, the plugin can't work.

## Features

- **Long commands keep running.** Each command runs in the background, outside PHP's and the web server's time limits for requests. Output appears live, and a Stop button ends the command.
- **WP-CLI in one click.** Uses the server's own `wp` command if there is one. If not, a button downloads the official build and verifies its SHA-512 checksum.
- **Clear results.** Colours, aligned tables and progress bars look as they do in a terminal. STDOUT and STDERR are shown separately, with the exit code.
- **File list.** Download or delete files in the WordPress folder, such as database exports. WordPress core files in it and server configuration files are protected from deletion.
- **Multisite.** Super administrators run commands for the whole network from Network Admin.
- **Audit log.** Every command, download, deletion and refused access is written to the server's error log.
- **Works around server quirks** that stop WP-CLI on some hosts: incomplete `PATH`, wrong `php.ini`, lost exit codes, missing `mariadb-dump`. See [How it works](#how-it-works).

## Requirements

- WordPress 5.3 or later, PHP 7.4 or later
- Linux or another Unix-like server; Windows servers are not supported
- A command line (CLI) version of PHP on the server
- `proc_open()` or `popen()` enabled and allowed by the host

It has been used on Linux and FreeBSD servers.

## Installation

1. Download `terminal-wp-cli.zip` from the [latest release](https://github.com/marian-kadanka/terminal-wp-cli/releases/latest). If the server has no WP-CLI and can't download from GitHub, take the [zip with WP-CLI included](#zip-with-wp-cli-included).
2. In the WordPress admin, open **Plugins > Add New > Upload Plugin**, choose the zip and activate the plugin.
3. Open **Tools > WP-CLI**. On multisite, open **Network Admin > Settings > WP-CLI**.
4. If the page says that WP-CLI was not found, click **Download WP-CLI**.
5. Type `plugin list` and click **Run** to check that it works.

### Zip with WP-CLI included

The [latest release](https://github.com/marian-kadanka/terminal-wp-cli/releases/latest) has a second file, `terminal-wp-cli-with-wp-cli-phar.zip`. It is the same plugin with the official `wp-cli.phar` in its folder. Use it if the server has no WP-CLI and can't download it from GitHub in step 4. In all other cases, take `terminal-wp-cli.zip`.

- **The included WP-CLI is a fallback.** The plugin uses it only if you haven't downloaded WP-CLI with the button and the server has no `wp` command of its own. See [Which WP-CLI is used](#which-wp-cli-is-used).
- **An update of the plugin can remove it.** WordPress replaces the plugin's whole folder, so install updates from this zip too.
- **It doesn't update itself.** The release notes say which WP-CLI version is included. The **Download WP-CLI** button gets the current one, if the server can reach GitHub.

## Usage

Type commands with or without the leading `wp`:

| Task | Command |
|---|---|
| Export the database | `wp db export` |
| Search and replace the old URL in the database after a move (preview) | `wp search-replace 'https://old.example' 'https://new.example' --dry-run` |
| Check WordPress files for changes | `wp core verify-checksums` |
| Clear the object cache | `wp cache flush` |
| Delete expired transients | `wp transient delete --expired` |
| See scheduled events | `wp cron event list` |
| Run a command on one site of a network | `wp option get home --url=example.com/shop` |

All commands: [WP-CLI command reference](https://developer.wordpress.org/cli/commands/).

Good to know:

- **No keyboard input.** Add `--yes` to commands that ask for confirmation.
- **No shell.** Quotes work as in a shell. Pipes, redirects, variables and wildcards don't.
- **Files** are created in the WordPress folder unless you give another path. That folder is usually public, so delete database exports once you have downloaded them.
- **Multisite:** commands run on the main site unless you add `--url=<site address>`.

![A finished database export in the WordPress admin, with the exported file in the list below](.wordpress-org/screenshot-2.png)

## Security

Like the plugin and theme editors, this plugin gives full control of the site: WP-CLI can run PHP code (`wp eval`) and database queries (`wp db query`). That's why:

- Only users with the administrator role who are allowed to install plugins can use it; on multisite, only super administrators.
- It is switched off completely when `DISALLOW_FILE_MODS` is set.
- Every action is protected by a WordPress nonce.
- Command output is kept in a temporary folder that only the account PHP runs under can open. It is deleted as soon as the page has shown it.
- Commands don't receive the headers of your web request, so they can't read your login cookie from them.
- Each event is logged with `error_log()`, on one line starting with `Terminal for WP-CLI:`. Values of `--user_pass=`, `--password=` and similar options, and the value given to `config set`, are logged as `***`.
- Other secrets in a command are logged as typed, for example a password inside `eval` or `db query`, or an API key given to `option update`.
- When PHP's `error_log` setting points to a file in the WordPress folder, such as `wp-content/debug.log`, the plugin doesn't use that file, because it can often be opened in a browser. It writes to the web server's error log instead.

Found a security problem? Please report it privately to the author through [kadanka.net](https://kadanka.net/) instead of opening an issue.

## Settings

None are needed. These constants in `wp-config.php` replace what the plugin finds by itself:

| Constant | Example | What it sets | Default |
|---|---|---|---|
| `TERMINAL_WP_CLI_PHP` | `'/usr/bin/php'` | Command line PHP to use | see [Which PHP is used](#which-php-is-used) |
| `TERMINAL_WP_CLI_PHAR` | `'/path/to/wp-cli.phar'` | WP-CLI to use | see [Which WP-CLI is used](#which-wp-cli-is-used) |
| `TERMINAL_WP_CLI_PATH` | `'/usr/local/bin:/usr/bin:/bin'` | `PATH` given to WP-CLI | see [The search path](#the-search-path) |

```php
define( 'TERMINAL_WP_CLI_PHP', '/usr/bin/php' );
```

## Troubleshooting

**Commands fail with "Permission denied".** The host refuses to start the program. Ask the host whether running command line PHP from PHP is allowed.

**"Class Phar not found".** The command line PHP loads a configuration without the Phar extension. The plugin already removes the `PHPRC` environment variable, a common cause. If the error remains, set `TERMINAL_WP_CLI_PHP` to a PHP that has Phar.

**"The mysqldump or mariadb-dump binary is not available".** WP-CLI finds these programs only through `PATH`.
- If the server has neither, upload an executable `mysqldump` to the WordPress folder.
- If the program is in another folder, set `TERMINAL_WP_CLI_PATH`.
- If the program is in `PATH` and the error remains, PHP may be losing exit codes, see [Exit codes, pcntl and FFI](#exit-codes-pcntl-and-ffi).

The full search order is in [Which mysqldump or mariadb-dump is used](#which-mysqldump-or-mariadb-dump-is-used).

**"'mariadb-dump': No such file or directory".** This is [a bug in WP-CLI 2.12.0](https://github.com/wp-cli/wp-cli/issues/6097), fixed in 3.0.0. The plugin works around it, see [Database export on older MariaDB](#database-export-on-older-mariadb).

**A long command stops by itself.** Look at "Method" on the plugin's page. If it isn't "background job", the host didn't allow the command to start in the background, so the server's time limit for web requests applies.

## How it works

### Running commands

The page starts [runner.php](runner.php) with the command line PHP. It starts WP-CLI in the background and writes the output to files in WordPress's temporary folder (usually `/tmp`). The page fetches new output every second. Closing the page doesn't stop the command. Output that no page has collected is deleted by a WordPress scheduled event about a day after the command ended.

If the background job can't start, the command runs inside the page request. PHP's own time limit is lifted, and a short comment is sent every 10 seconds so that the web server doesn't give up waiting. A total time limit set by the server, such as PHP-FPM's `request_terminate_timeout`, still applies.

### The search path

A `PATH` is the list of folders in which programs are looked up by name. The web server's `PATH` is often shorter than the one you get when you log in with SSH, and on some servers it is empty. The plugin therefore builds its own, in this order:

1. the folders in the web server's `PATH`
2. those of `/usr/local/sbin`, `/usr/local/bin`, `/usr/sbin`, `/usr/bin`, `/sbin` and `/bin` that are missing from it; FreeBSD, for example, keeps `wp`, `php` and `mysqldump` in `/usr/local/bin`
3. the WordPress folder, so that you can upload a program the server doesn't have

The WordPress folder is last, so an uploaded program never replaces one the server has. It is used only for the programs WP-CLI starts, not in the search for `php` and `wp`. A `wp` in the WordPress folder has its own rules, see [Which WP-CLI is used](#which-wp-cli-is-used).

`TERMINAL_WP_CLI_PATH` replaces the whole list.

### Which WP-CLI is used

The first one found. The plugin's page shows which one it is.

| | Where | Why in this place |
|---|---|---|
| 1 | `TERMINAL_WP_CLI_PHAR` from `wp-config.php` | You chose it yourself, so nothing else is searched. |
| 2 | The copy downloaded with the button, in `wp-content/uploads/terminal-wp-cli/` (on multisite, in the main site's uploads) | An administrator downloaded it on purpose, for example because the server's version is old. It isn't in the plugin's folder, because WordPress replaces that on every update. |
| 3 | The server's own `wp`: in the [search path](#the-search-path) without the WordPress folder, then in `bin` in the home folder of the account PHP runs under, then in `bin` next to the WordPress folder | The host looks after it. A personal `wp` is often in `~/bin`, which is in the `PATH` of an SSH login but not of the web server. |
| 4 | `wp-cli.phar` in the plugin's folder, then in the folder above WordPress, then in the WordPress folder | For servers that have no `wp` and can't download from GitHub. The [zip with WP-CLI included](#zip-with-wp-cli-included) puts it in the plugin's folder, where it is lost when the plugin is updated. |
| 5 | A file named `wp` in the WordPress folder | The WP-CLI installation instructions rename `wp-cli.phar` to `wp`. |

**When PHP can't see the folders.** The PHP setting `open_basedir` can hide folders outside the website from PHP. If the plugin finds no `wp` in step 3, it asks the system shell to look in the same folders (`command -v wp`). A path found this way is remembered for an hour, so that not every page view starts a shell.

**Why files from steps 4 and 5 must be PHP files.** The official `wp-cli.phar` is a PHP program, and the plugin runs it as `php wp-cli.phar`. That works even if the file isn't marked as executable, as is usual after an upload. A shell script or a compiled program would have to be started directly, and the plugin doesn't do that with files that merely lie in a website's folder under the right name. It skips them and goes on to the next place. A file counts as PHP if it begins with `<?php` or with a line like `#!/usr/bin/env php`. The plugin doesn't check that the program really is WP-CLI.

**Why the server's own `wp` may be something else.** WP-CLI installed with Composer or Git is started by [a shell script](https://github.com/wp-cli/wp-cli/blob/main/bin/wp), and some hosts have a script of their own. The plugin starts such a `wp` directly. The same applies to a file set with `TERMINAL_WP_CLI_PHAR`.

### Which PHP is used

WP-CLI needs the command line version of PHP. The plugin uses the first one found:

1. `TERMINAL_WP_CLI_PHP` from `wp-config.php`
2. `/usr/phpXY/bin/php`, where `XY` is the site's PHP version, such as `/usr/php84/bin/php`: on hosts with several PHP versions, WP-CLI then runs on the same one as the site
3. `php` in the [search path](#the-search-path), without the WordPress folder
4. `php` in the folder where the site's own PHP version is installed (`PHP_BINDIR`)

The last place is needed on hosts that have no `php` in the standard folders. It is last because that PHP may get extensions such as `mysqli` only from the web server's settings. On the command line it then lacks them, and WP-CLI can't load WordPress.

The plugin lifts PHP's memory limit for WP-CLI, because the default of 128 MB is too little for sites with large plugins. It also removes the environment variable `PHPRC`, which on some hosts makes the command line PHP load the website's `php.ini`, with the wrong extensions.

### Which mysqldump or mariadb-dump is used

`wp db export` needs one of these programs. WP-CLI chooses it, not the plugin, and looks only in the [search path](#the-search-path) that the plugin gives it: first the server's folders, last the WordPress folder. The same applies to `mysql` or `mariadb`, which `wp db query` and `wp db import` need.

- **WP-CLI 3** prefers the program that matches the server's `mysql` program: `mariadb-dump` on MariaDB, `mysqldump` otherwise. If that one is missing or doesn't run, it [uses the other](https://github.com/wp-cli/wp-cli/blob/v3.0.1/php/utils.php#L2389).
- **WP-CLI 2.12** chooses the name the same way, but doesn't check that the program exists. The plugin works around that, see [Database export on older MariaDB](#database-export-on-older-mariadb).

If the server has neither program, upload one to the WordPress folder. It must be named `mysqldump` or `mariadb-dump`, be built for the server's operating system and be marked as executable (permissions `755`). A file placed there needn't be a PHP file, because WP-CLI starts it like any other program.

If PHP connects to the database through a socket file, the plugin passes its path to these programs as `MYSQL_UNIX_PORT`, because their built-in path can be a different one.

### Exit codes, pcntl and FFI

Every program reports an exit code when it ends; 0 means success. PHP built with the option `--enable-sigchild`, for example on OVH shared hosting, has its own handler for the system's "a program has ended" signal (SIGCHLD), and that handler discards the exit code. PHP then often reports -1 even when the program succeeded. WP-CLI 3 checks these codes, so it decides that `mysqldump` is not available, and `wp db export` fails.

PHP has no setting to switch the handler off. On such hosts, [runner.php](runner.php) restores the system's default handling of that one signal, for itself and, loaded with WP-CLI's `--require` option, for WP-CLI. It uses `pcntl_signal()` if the `pcntl` extension is available. Otherwise it calls the C function `signal()` through the `FFI` extension.

This happens only in the command line processes the plugin starts, never in the PHP that serves the website, and nothing from the request is passed to it. If neither extension is available, nothing changes; WP-CLI 2.12 doesn't have this problem.

### Database export on older MariaDB

On MariaDB, WP-CLI 2.12.0 runs `mariadb-dump` without checking that it exists. MariaDB older than 10.5 calls the program `mysqldump`. Before each `wp db` command, the plugin checks for `mariadb-dump`. If there is none, it has WP-CLI load [use-mysqldump.php](use-mysqldump.php), which makes it use `mysqldump`.

## Contributing

Bug reports and ideas are welcome in [Issues](https://github.com/marian-kadanka/terminal-wp-cli/issues). When a command doesn't run, please include:

- the lines at the top of the plugin's page (PHP, WP-CLI, WordPress)
- the command, and everything shown under "Result"
- your hosting company, if you can share it

### Tests

The PHP tests need PHP 7.4 or later and [Composer](https://getcomposer.org/), but no WordPress and no database. GitHub runs them on every push, on PHP 7.4 to 8.6.

```sh
cd tests
composer install
composer test
```

The browser tests need [Node.js](https://nodejs.org/) and a WordPress test site with the plugin active. They run commands on that site in Chromium, Firefox and WebKit, export its database and download the current WP-CLI to it, so don't use a live site.

```sh
cd tests/browser
npm install
npx playwright install
WP_URL=https://test.localhost WP_USER=admin WP_PASSWORD=password npm test
```

If the plugin saves you time, you can [make a donation](https://www.paypal.com/cgi-bin/webscr?cmd=_xclick&business=marian.kadanka@gmail.com&item_name=Donation+for+Marian+Kadanka).

## License

[GPLv2 or later](https://www.gnu.org/licenses/gpl-2.0.html). This is an independent plugin, not a product of the WP-CLI project.

(c) Marian Kadanka, https://kadanka.net/
