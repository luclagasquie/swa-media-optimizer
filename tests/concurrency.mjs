import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { randomUUID } from 'node:crypto';

const { SWA_BASE_URL, SWA_TEST_USER, SWA_APPLICATION_PASSWORD_FILE, SWA_BROWSER_JPEG } = process.env;
const base = new URL(SWA_BASE_URL ?? 'http://localhost:8793');
assert.ok(['localhost', '127.0.0.1'].includes(base.hostname), 'Use a disposable local WordPress site.');
assert.ok(SWA_TEST_USER && SWA_APPLICATION_PASSWORD_FILE && SWA_BROWSER_JPEG, 'Supply test application credentials and a landscape JPEG wider than 1920 px.');

const [password, jpeg] = await Promise.all([
	readFile(SWA_APPLICATION_PASSWORD_FILE, 'utf8'),
	readFile(SWA_BROWSER_JPEG),
]);
const authorization = `Basic ${Buffer.from(`${SWA_TEST_USER}:${password.trim()}`).toString('base64')}`;
const filename = `parallel-${randomUUID()}.jpg`;
const items = await Promise.all([upload(), upload()]);
assert.equal(new Set(items.map((item) => item.id)).size, 2);
assert.equal(new Set(items.map((item) => item.source_url)).size, 2);
for (const item of items) {
	assert.equal(item.mime_type, 'image/webp');
	assert.equal(item.media_details.width, 1920);
	assert.ok(item.media_details.sizes.thumbnail);
	assert.equal('original_image' in item.media_details, false);
	const image = await fetch(item.source_url, { signal: AbortSignal.timeout(20000) });
	assert.equal(image.status, 200);
	assert.match(image.headers.get('content-type'), /image\/webp/);
}
console.log('PASS concurrent REST uploads with the same filename produce distinct, available WebP attachments');

async function upload() {
	const response = await fetch(new URL('/wp-json/wp/v2/media', base), {
		method: 'POST',
		headers: {
			Authorization: authorization,
			'Content-Type': 'image/jpeg',
			'Content-Disposition': `attachment; filename="${filename}"`,
		},
		body: jpeg,
		signal: AbortSignal.timeout(30000),
	});
	const item = await response.json();
	assert.equal(response.status, 201, JSON.stringify(item));
	return item;
}
