/** The "Download WP-CLI" button. Needs a connection to raw.githubusercontent.com. */
const { test, expect } = require('./plugin');

test('downloads WP-CLI and checks it', async ({ plugin, page }) => {
	await page.getByRole('button', { name: /^(Download|Update) WP-CLI$/ }).click();
	await expect(page.locator('.notice-success')).toContainText(/SHA-512 verified\)\. WP-CLI \d/);
	await expect(page.locator('.wrap')).toContainText('(downloaded copy)');
	await plugin.run('cli version');
	await expect(plugin.out).toHaveText(/^WP-CLI \d/);
});
