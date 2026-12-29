/**
 * Browser tests. They run commands on a real WordPress site with the plugin active, so use a test
 * site, never a live one. The address and an administrator's login come from the environment:
 *
 *   cd tests/browser && npm install && npx playwright install
 *   WP_URL=https://test.localhost WP_USER=admin WP_PASSWORD=… npm test
 */
const os = require('os');
const path = require('path');

for (const name of ['WP_URL', 'WP_USER', 'WP_PASSWORD']) {
	if (!process.env[name]) {
		throw new Error(`Set ${name}, see tests/browser/playwright.config.js.`);
	}
}

module.exports = {
	testDir: __dirname,
	globalSetup: require.resolve('./login'),
	outputDir: path.join(os.tmpdir(), 'terminal-wp-cli-browser-tests'),
	fullyParallel: true,
	workers: 6,
	timeout: 60000,
	expect: { timeout: 20000 },
	use: {
		baseURL: process.env.WP_URL.replace(/\/*$/, '/'),
		ignoreHTTPSErrors: true,   // Test sites often have a self-signed certificate.
		viewport: { width: 1280, height: 900 },
	},
	projects: [
		...['chromium', 'firefox', 'webkit'].map((name) => ({ name, use: { browserName: name }, testIgnore: 'install.spec.js' })),
		// Replaces the WP-CLI file the other tests run, so it waits for them.
		{ name: 'install', use: { browserName: 'chromium' }, testMatch: 'install.spec.js', dependencies: ['chromium', 'firefox', 'webkit'] },
	],
};
