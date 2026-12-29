/** The list of files in the WordPress folder. */
const fs = require('fs');
const { test, expect } = require('./plugin');

test('export the database, download the file and delete it', async ({ plugin, page }, info) => {
	const name = `terminal-wp-cli-test-${info.project.name}-${Date.now()}.sql`;
	await plugin.run(`db export ${name}`);
	await expect(plugin.file(name)).toHaveCount(1);

	const [download] = await Promise.all([page.waitForEvent('download'), plugin.file(name).getByText('Download').click()]);
	expect(download.suggestedFilename()).toBe(name);
	expect(fs.readFileSync(await download.path(), 'latin1').slice(-300)).toContain('Dump completed');

	await plugin.file(name).getByText('Delete').click();
	await expect(page.locator('.notice-success')).toHaveText(`Deleted: ${name}`);
	await expect(plugin.file(name)).toHaveCount(0);
});

test('the list is refreshed when a command ends', async ({ plugin }, info) => {
	const name = `terminal-wp-cli-test-${info.project.name}-${Date.now()}.txt`;
	await plugin.start(`eval 'sleep(3); touch( ABSPATH . "${name}" );'`);   // Not there yet when the page is drawn.
	await expect(plugin.file(name)).toHaveCount(0);
	await expect(plugin.status).toHaveText(/exit code 0$/);
	await expect(plugin.file(name)).toHaveCount(1);
	await plugin.run(`eval 'unlink( ABSPATH . "${name}" );'`);
	await expect(plugin.file(name)).toHaveCount(0);
});

test('WordPress files cannot be deleted', async ({ plugin, page }) => {
	await expect(plugin.file('wp-load.php')).toContainText('protected');
	await expect(plugin.file('wp-load.php').getByText('Delete')).toHaveCount(0);

	// The same request sent by hand, with a valid nonce.
	const nonce = await page.locator('#terminal-wp-cli-files [name=_wpnonce]').first().getAttribute('value').catch(() => null);
	test.skip(!nonce, 'No file that can be deleted, so the page holds no nonce for it.');
	const response = await page.request.post(page.url(), { form: { wpcli_delete: 'wp-load.php', _wpnonce: nonce } });
	expect(await response.text()).toContain('Protected file, not deleted: wp-load.php');
});
