/** What visitors can reach, and the links on the Plugins page. */
const { test, expect } = require('./plugin');

test.describe('visitor who is not logged in', () => {
	test.use({ storageState: { cookies: [], origins: [] } });

	test('gets the login page', async ({ page }) => {
		await page.goto('wp-admin/tools.php?page=terminal-wp-cli');
		await expect(page).toHaveURL(/wp-login\.php/);
	});

	test('cannot read or stop a command, or download a file', async ({ request }) => {
		for (const action of ['terminal_wp_cli_poll', 'terminal_wp_cli_stop']) {
			const response = await request.post('wp-admin/admin-ajax.php', { form: { action, job: '0'.repeat(32), _wpnonce: 'x' } });
			expect(response.status(), action).toBeGreaterThanOrEqual(400);
		}
		const response = await request.get('wp-admin/admin-post.php?action=terminal_wp_cli_download&file=wp-config.php&_wpnonce=x');
		expect(await response.text()).not.toContain('DB_NAME');
	});

	test("gets nothing from the plugin's files", async ({ request }) => {
		for (const file of ['terminal-wp-cli.php', 'runner.php', 'use-mysqldump.php']) {
			const response = await request.get(`wp-content/plugins/terminal-wp-cli/${file}`);
			expect([response.status(), await response.text()], file).toEqual([200, '']);
		}
	});
});

test('links on the Plugins page', async ({ page }) => {
	await page.goto('wp-admin/plugins.php');
	await page.locator('tr[data-plugin^="terminal-wp-cli/"] .row-actions a, tr[data-plugin^="terminal-wp-cli/"] a').filter({ hasText: /^Terminal$/ }).first().click();
	await expect(page.locator('h1')).toHaveText('WP-CLI');
});
