/**
 * Logs in once, before all tests. WordPress keeps all sessions of a user in one database row, so
 * test processes logging in at the same time would delete each other's sessions.
 */
const { request } = require('playwright/test');

module.exports = async (config) => {
	const context = await request.newContext(config.projects[0].use);
	await context.get('wp-login.php');   // WordPress sets a test cookie here and checks it at login.
	await context.post('wp-login.php', { form: { log: process.env.WP_USER, pwd: process.env.WP_PASSWORD } });
	const state = await context.storageState();
	await context.dispose();
	if (!state.cookies.some((cookie) => cookie.name.startsWith('wordpress_logged_in_'))) {
		throw new Error('WordPress did not accept WP_USER and WP_PASSWORD.');
	}
	process.env.TERMINAL_WP_CLI_LOGIN = JSON.stringify(state);   // The test processes inherit it.
};
