/** Colours, tables and progress bars. */
const { test, expect } = require('./plugin');

test('tables are aligned', async ({ plugin }) => {
	await plugin.run('plugin list --fields=name,status');
	const lines = (await plugin.out.textContent()).trimEnd().split('\n');
	expect(lines[0]).toMatch(/^\+-+\+-+\+$/);
	expect(new Set(lines.map((line) => line.length)).size).toBe(1);
	expect(lines.join('\n')).toMatch(/\| terminal-wp-cli\s+\| active\s+\|/);
});

test('messages are coloured', async ({ plugin }) => {
	await plugin.run(`eval 'WP_CLI::success( "a" ); WP_CLI::warning( "b" ); WP_CLI::error( "c" );'`, 1);
	await expect(plugin.out.locator('span', { hasText: 'Success:' })).toHaveCSS('color', 'rgb(104, 222, 124)');
	await expect(plugin.err.locator('span', { hasText: 'Warning:' })).toHaveCSS('color', 'rgb(112, 214, 224)');
	await expect(plugin.err.locator('span', { hasText: 'Error:' })).toHaveCSS('color', 'rgb(255, 128, 133)');
});

test('a progress bar stays on one line', async ({ plugin }) => {
	await plugin.start(`eval '$bar = WP_CLI\\Utils\\make_progress_bar( "Working", 20 ); for ( $i = 0; $i < 20; $i++ ) { usleep( 200000 ); $bar->tick(); } $bar->finish(); WP_CLI::success( "done" );'`);
	const bars = async () => ((await plugin.out.textContent()).match(/Working/g) || []).length;
	await expect(plugin.out).toHaveText(/Working\s+[1-9]\d? *%/);
	expect(await bars()).toBe(1);
	await expect(plugin.status).toHaveText(/exit code 0$/);
	expect(await bars()).toBe(1);
	await expect(plugin.out).toHaveText(/Working\s+100%.*\n+Success: done/s);
});

test('output is never treated as HTML', async ({ plugin }) => {
	await plugin.run(`eval 'echo "<img src=x onerror=alert(1)><b>bold</b> &amp;";'`);
	await expect(plugin.out.locator('img, b')).toHaveCount(0);
	expect(await plugin.out.textContent()).toBe('<img src=x onerror=alert(1)><b>bold</b> &amp;');
});

test('colour codes may be cut anywhere between two pieces of output', async ({ plugin, page }) => {
	await plugin.run('core version');   // The script does nothing on a page without a command.
	const result = await page.evaluate(() => {
		const script = [...document.scripts].map((s) => s.textContent).find((s) => s.includes('function terminal(pre)'));
		const terminal = new Function(script.slice(script.indexOf('function terminal(pre)'), script.indexOf('var showOut')) + '; return terminal;')();
		const show = (pieces) => {
			const pre = document.createElement('pre');
			pieces.forEach(terminal(pre));
			// Neighbouring pieces of the same colour count as one.
			return [...pre.childNodes].reduce((all, node) => {
				const style = node.style ? node.style.cssText : '';
				const last = all[all.length - 1];
				if (last && last[1] === style) { last[0] += node.textContent; } else { all.push([node.textContent, style]); }
				return all;
			}, []);
		};
		const text = 'a \x1b[32;1mSuccess:\x1b[0m <b>\r\n10%\r55%\r\x1b[31m100%\x1b[0m\n\x1b[2Kx\x1b[43m\x1b[30mhit\x1b[0mz';
		const whole = JSON.stringify(show([text]));
		const different = [];
		for (let i = 1; i < text.length; i++) {
			if (JSON.stringify(show([text.slice(0, i), text.slice(i)])) !== whole) { different.push(i); }
		}
		return { text: show([text]).map((part) => part[0]).join(''), different, single: JSON.stringify(show([...text])) === whole };
	});
	expect(result).toEqual({ text: 'a Success: <b>\n100%\nxhitz', different: [], single: true });
});
