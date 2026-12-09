import assert from 'node:assert/strict';
import { mkdir } from 'node:fs/promises';
import { chromium, firefox, webkit } from 'playwright';

const { SWA_BASE_URL, SWA_TEST_USER, SWA_TEST_PASSWORD, SWA_BROWSER_JPEG, SWA_SCREENSHOTS } = process.env;
const base = new URL(SWA_BASE_URL ?? 'http://localhost:8792');
assert.ok(['localhost', '127.0.0.1'].includes(base.hostname), 'Use a disposable local WordPress site.');
assert.ok(SWA_TEST_USER && SWA_TEST_PASSWORD && SWA_BROWSER_JPEG, 'Supply test credentials and a local landscape JPEG wider than 1920 px.');

const engines = { chromium, firefox, webkit };
const name = process.argv[2] ?? 'chromium';
const engine = engines[name];
assert.ok(engine, 'Choose chromium, firefox or webkit.');

const browser = await engine.launch({
	headless: true,
	...(name === 'chromium' && process.env.SWA_CHROMIUM_BINARY ? { executablePath: process.env.SWA_CHROMIUM_BINARY } : {}),
});
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
const page = await context.newPage();
const errors = [];
page.on('pageerror', (error) => {
	// WebKit's WordPress editor iframe reports access-control errors for core CSS on localhost.
	if (name === 'webkit' && /\/wp-includes\/.*\.css.*due to access control checks/.test(error.message)) return;
	errors.push(error.message);
});
const localUrl = (path) => new URL(path, base).href;
const settings = localUrl('/wp-admin/options-general.php?page=swa-media-optimizer');

try {
	await page.goto(localUrl('/wp-login.php'), { waitUntil: 'domcontentloaded' });
	await page.locator('#user_login').fill(SWA_TEST_USER);
	await page.locator('#user_pass').fill(SWA_TEST_PASSWORD);
	await Promise.all([page.waitForURL('**/wp-admin/**'), page.locator('#wp-submit').click()]);
	await page.goto(settings, { waitUntil: 'domcontentloaded' });
	const general = page.locator('a[href="#swa-general"]');
	const advanced = page.locator('a[href="#swa-advanced"]');
	const diagnostics = page.locator('a[href="#swa-diagnostics"]');

	assert.equal(await page.locator('.swa-header h1').innerText(), 'Media Optimizer');
	assert.equal(await page.locator('.swa-credit').innerText(), 'Développé par Luc Lagasquie — Studio We Are');
	await resetSettings();

	if (name === 'chromium') {
		if (SWA_SCREENSHOTS) await mkdir(SWA_SCREENSHOTS, { recursive: true });
		for (const width of [1440, 390, 320]) {
			await page.setViewportSize({ width, height: 1000 });
			for (const tab of [general, advanced, diagnostics]) {
				await tab.click();
				assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Horizontal overflow at ${width}px`);
				if (SWA_SCREENSHOTS) {
					await page.evaluate(() => window.scrollTo(0, 0));
					const panel = (await tab.getAttribute('href')).slice(1);
					await page.screenshot({path: `${SWA_SCREENSHOTS}/${panel}-${width}.png` });
				}
			}
		}
		await page.setViewportSize({ width: 1440, height: 1000 });
		await general.focus();
		await page.keyboard.press('Enter');
		assert.equal(await page.locator('#swa-general').isVisible(), true);
		const enable = page.locator('#swa-enabled');
		await enable.focus();
		await page.keyboard.press('Space');
		assert.equal(await enable.isChecked(), false);
		await page.keyboard.press('Space');
		assert.equal(await enable.isChecked(), true);
		await page.locator('#swa-limit_mode').selectOption('custom');
		await page.locator('#swa-limit_custom').fill('1600');
		const preview = await page.locator('#swa-preview-result').innerText();
		assert.match(preview.replace(/[,.\s]/g, ''), /1600×1067px/);
		assert.equal(await page.locator('#swa-dirty').isVisible(), true);
		await page.locator('[data-quality="swa-quality_webp"]').fill('77');
		assert.equal(await page.locator('#swa-quality_webp').inputValue(), '77');
		await page.locator('#swa-quality_webp').fill('79');
		assert.equal(await page.locator('[data-quality="swa-quality_webp"]').inputValue(), '79');
		await saveSettings();
		assert.equal(await page.locator('#swa-limit_custom').inputValue(), '1600');
		assert.equal(await page.locator('#swa-quality_webp').inputValue(), '79');
		await diagnostics.click();
		await context.grantPermissions(['clipboard-read', 'clipboard-write']);
		await page.locator('#swa-copy').click();
		await page.waitForFunction(() => document.getElementById('swa-copy-status').textContent.length > 0);
		const report = await page.evaluate(() => navigator.clipboard.readText());
		assert.match(report, /WordPress — 7\.2/);
		page.once('dialog', (dialog) => dialog.dismiss());
		await page.locator('.swa-reset').click();
		assert.equal(await page.locator('#swa-limit_custom').inputValue(), '1600');
		await resetSettings();
		assert.equal(await page.locator('#swa-limit_mode').inputValue(), '1920');
		console.log('PASS settings, tabs, responsive layout at 1440/390/320 px, preview, controls, copy, save and reset');
	}

	await testUpload(name === 'chromium');
	if (name === 'chromium') {
		await page.goto(settings, { waitUntil: 'domcontentloaded' });
		await advanced.click();
		await page.locator('.swa-toggle:has(#swa-browser)').click();
		await saveSettings();
		await testUpload(false);
		await page.goto(settings, { waitUntil: 'domcontentloaded' });
		await resetSettings();
	}
	assert.deepEqual(errors, []);
} finally {
	await browser.close();
}

async function saveSettings() {
	await Promise.all([
		waitForSavedSettings(),
		page.locator('.swa-actions .button-primary').click(),
	]);
	await page.waitForLoadState('domcontentloaded');
}

async function resetSettings() {
	page.once('dialog', (dialog) => dialog.accept());
	await Promise.all([waitForSavedSettings(), page.locator('.swa-reset').click()]);
	await page.waitForLoadState('domcontentloaded');
}

function waitForSavedSettings() {
	return page.waitForResponse((response) =>
		response.request().isNavigationRequest() && response.url().includes('settings-updated=true') && response.status() === 200,
	);
}

async function testUpload(client) {
	const mediaPage = await page.goto(localUrl('/wp-admin/media-new.php'), {waitUntil:'domcontentloaded'});
	const isolated = await page.evaluate(() => crossOriginIsolated);
	assert.equal(isolated, client);
	if (client) assert.match(mediaPage.headers()['document-isolation-policy'], /isolate/);
	const requests = [];
	const record = (request) => requests.push(request.url());
	page.on('request', record);

	try {
		const finished = page.waitForResponse((response) =>
			client ? /\/finalize(?:\?|$)/.test(response.url()) : response.url().includes('async-upload.php') && response.request().method() === 'POST',
		);
		const selection = page.waitForEvent('filechooser');
		await page.locator('#plupload-browse-button').click();
		await (await selection).setFiles(SWA_BROWSER_JPEG);
		const response = await finished;
		assert.equal(response.status(), 200);
		if (client) {
			assert.ok(requests.some((url) => /\/sideload(?:\?|$)/.test(url)));
			const item = await response.json();
			assert.equal(item.mime_type, 'image/webp');
			assert.equal(item.media_details.width, 1920);
			assert.equal('original_image' in item.media_details, false);
		} else {
			assert.equal(requests.some((url) => /\/(sideload|finalize)(?:\?|$)/.test(url)), false);
		}
		console.log(`PASS ${name} ${browser.version()}, ${client ? 'isolated WordPress browser processing and finalize' : 'classic async-upload server fallback'}`);
	} finally {
		page.off('request', record);
	}
}
