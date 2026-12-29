/** Running and stopping commands. */
const { test, expect } = require('./plugin');

test('output and exit code of a command', async ({ plugin }) => {
	await plugin.run('wp core version');
	await expect(plugin.out).toHaveText(/^\d+\.\d+\S*\s*$/);
	await expect(plugin.stop).toHaveCount(0);
});

test('a failed command shows its error', async ({ plugin }) => {
	await plugin.run('no-such-command', 1);
	await expect(plugin.err).toContainText("'no-such-command' is not a registered wp command");
});

test('output appears while the command runs', async ({ plugin }) => {
	await plugin.start(`eval 'echo "first\\n"; sleep(6); echo "second\\n";'`);
	await expect(plugin.out).toHaveText(/first/);
	await expect(plugin.status).toHaveText(/^Running/);
	expect(await plugin.out.textContent()).not.toContain('second');
	await expect(plugin.out).toHaveText(/first\s+second/);
});

test('Stop ends a command', async ({ plugin }) => {
	await plugin.start(`eval 'echo "started\\n"; sleep(50);'`);
	await expect(plugin.out).toHaveText(/started/);
	await plugin.stop.click();
	await expect(plugin.status).toHaveText(/exit code 143$/, { timeout: 10000 });
});

test('the output is deleted once the page has shown it', async ({ plugin, page }) => {
	await plugin.start('core version');
	const { job, nonce, ajax } = await page.locator('#terminal-wp-cli-job').evaluate((box) => ({ ...box.dataset }));
	await expect(plugin.status).toHaveText(/exit code 0$/);
	await expect.poll(async () => {
		const response = await page.request.post(ajax, { form: { action: 'terminal_wp_cli_poll', job, _wpnonce: nonce, out: '0', err: '0' } });
		return response.status();
	}).toBe(404);
});

test('commands do not get the login cookie', async ({ plugin }) => {
	await plugin.run(`eval 'echo "names:", implode( " ", preg_grep( "/^(REDIRECT_)*HTTP_/", array_keys( getenv() ) ) ), " cookie:", (int) ( false !== strpos( serialize( getenv() ), "wordpress_logged_in_" ) );'`);
	await expect(plugin.out).toHaveText(/^names: cookie:0\s*$/);
});
