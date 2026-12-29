/** What the browser tests share: a logged-in browser and the plugin's page. */
const { test: base, expect } = require('playwright/test');

class PluginPage {
	/** @param {import('playwright').Page} page Page of a logged-in administrator. */
	constructor(page) {
		this.page = page;
		this.status = page.locator('#terminal-wp-cli-status');
		this.out = page.locator('#terminal-wp-cli-out');
		this.err = page.locator('#terminal-wp-cli-err');
		this.stop = page.locator('#terminal-wp-cli-stop');
	}

	async open() {
		await this.page.goto('wp-admin/tools.php?page=terminal-wp-cli');
		await expect(this.page.locator('h1')).toHaveText('WP-CLI');
	}

	/** Starts a command, typed without the leading `wp`. */
	async start(command) {
		await this.page.fill('[name=wpcli_command]', command);
		await this.page.click('#submit');
		await expect(this.page.locator('#terminal-wp-cli-job')).toBeVisible();
	}

	/** Runs a command and checks its exit code. */
	async run(command, exitCode = 0) {
		await this.start(command);
		await expect(this.status).toHaveText(new RegExp(`exit code ${exitCode}$`));
	}

	/** Row of the file list with exactly this file name. */
	file(name) {
		return this.page.locator('#terminal-wp-cli-files tbody tr').filter({ has: this.page.locator('td:first-child code', { hasText: new RegExp(`^${name.replace(/\./g, '\\.')}$`) }) });
	}
}

const test = base.extend({
	/** Cookies from login.js. */
	storageState: ({}, use) => use(JSON.parse(process.env.TERMINAL_WP_CLI_LOGIN)),

	/** The plugin's page, open. The test fails when a script on it fails. */
	plugin: async ({ page }, use) => {
		const errors = [];
		page.on('pageerror', (error) => errors.push(error.message));
		page.on('dialog', (dialog) => dialog.accept());
		const plugin = new PluginPage(page);
		await plugin.open();
		await use(plugin);
		expect(errors).toEqual([]);
	},
});

module.exports = { test, expect };
