(() => {
	'use strict';

	const panel = document.getElementById('swa-audit');
	if (!panel) {
		return;
	}
	const config = window.swaDeliveryAudit;
	const [mode, input, start, stop, download, message, progress, table] =
		['mode', 'urls', 'run', 'stop', 'export', 'message', 'progress', 'rows'].map((name) => document.getElementById('swa-audit-' + name));
	let stopped = false;
	let rows = [];

	mode.addEventListener('change', () => {
		document.getElementById('swa-audit-custom').hidden = !['custom', 'sitemap'].includes(mode.value);
	});

	async function request(command, params = {}) {
		const response = await fetch(config.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action: 'swa_delivery_audit', nonce: config.nonce, command, ...params }),
		});
		const { success, data } = await response.json();
		if (!success) {
			throw new Error(data?.message || config.error);
		}
		return data;
	}

	function add(row) {
		rows.push(row);
		download.hidden = false;
		const tr = document.createElement('tr');
		const status = [config.status[row.status], row.optimized, config.fix[row.status], row.note];
		if (config.diagnostic) {
			status.push(row.final_url, row.header, row.signature, row.vary, row.cache);
		}
		const cells = [
			[row.page, row.url].join('\n'), [row.origin, row.verified ? config.transport : config.detected].join('\n'),
			[row.referenced || '—', row.mime || '—'].join(' / '),
			[row.sample_bytes ?? '—', row.bytes ?? '—'].join(' / '),
			row.width && row.height ? row.width + ' × ' + row.height : '—',
			status.filter(Boolean).join('\n'),
		];
		for (const text of cells) {
			const cell = document.createElement('td');
			cell.textContent = text;
			tr.append(cell);
		}
		table.append(tr);
		if (table.rows.length > 200) {
			table.deleteRow(0);
		}
	}

	stop.addEventListener('click', () => {
		stopped = true;
		stop.disabled = true;
	});

	start.addEventListener('click', async () => {
		stopped = false;
		start.disabled = true;
		stop.hidden = false;
		stop.disabled = false;
		message.textContent = config.busy;
		progress.textContent = '';
		rows = [];
		table.replaceChildren();
		download.hidden = true;
		const counts = { pages: 0, images: 0, errors: 0 };
		function showProgress() {
			progress.textContent = config.progress.replace(/\{(\w+)\}/g, (_, key) => counts[key]);
		}
		function reportError(url, error) {
			counts.errors++;
			add({ page: url, status: 'unknown', note: error, origin: '—' });
			showProgress();
		}
		const pagesSeen = new Set();
		const sitemapsSeen = new Set();
		try {
			const first = await request('start', { mode: mode.value, urls: input.value });
			const { job } = first;

			async function page(url) {
				if (stopped || pagesSeen.has(url)) {
					return;
				}
				pagesSeen.add(url);
				const document = await request('page', { job, url });
				if (document.error) {
					reportError(url, document.error);
					return;
				}
				counts.pages++;
				const references = new Map(Object.entries(document.refs));
				const styles = [...new Set(document.styles)];
				if (document.limited) {
					reportError(url, config.limited);
				}
				for (let i = 0; i < styles.length && !stopped; i++) {
					if (i >= 128) {
						await request('limited', { job });
						reportError(url, config.limited);
						break;
					}
					const css = await request('css', { job, url: styles[i] });
					if (css.error) {
						reportError(styles[i], css.error);
						continue;
					}
					if (css.limited) {
						reportError(styles[i], config.limited);
					}
					for (const item of css.styles) {
						if (!styles.includes(item)) {
							styles.push(item);
						}
					}
					for (const [image, origin] of Object.entries(css.refs)) {
						if (!references.has(image)) {
							references.set(image, origin + ' · ' + styles[i]);
						}
					}
				}
				for (const [image, origin] of references) {
					if (stopped) {
						break;
					}
					add(await request('image', { job, url: image, page: url, origin }));
					counts.images++;
					showProgress();
				}
				showProgress();
			}

			async function sitemap(url) {
				if (stopped || sitemapsSeen.has(url)) {
					return;
				}
				sitemapsSeen.add(url);
				const result = await request('sitemap', { job, url });
				if (result.error) {
					reportError(url, result.error);
					return;
				}
				for (const item of result.urls) {
					if (stopped) {
						break;
					}
					await (result.index ? sitemap(item) : page(item));
				}
			}

			for (const url of first.urls) {
				await (first.sitemap ? sitemap(url) : page(url));
			}
			if (!stopped) {
				await request('finish', { job });
			}
			message.textContent = stopped ? config.paused : config.done;
		} catch (error) {
			message.textContent = error.message || config.error;
		} finally {
			start.disabled = false;
			stop.hidden = true;
		}
	});

	download.addEventListener('click', () => {
		const columns = ['page', 'url', 'origin', 'status', 'verified', 'referenced', 'mime', 'header', 'signature', 'sample_bytes', 'bytes', 'width', 'height', 'optimized', 'estimate', 'final_url', 'redirects', 'vary', 'cache', 'note'];
		const field = (value) => {
			let text = String(value ?? '');
			if (/^[\s]*[=+\-@]/.test(text) || /^[\t\r\n]/.test(text)) {
				text = "'" + text;
			}
			return '"' + text.replaceAll('"', '""') + '"';
		};
		const csv = [columns.join(','), ...rows.map((row) => columns.map((key) => field(row[key])).join(','))].join('\r\n');
		const url = URL.createObjectURL(new Blob(['\ufeff', csv], { type: 'text/csv;charset=utf-8' }));
		const link = document.createElement('a');
		link.href = url;
		link.download = 'swa-delivery-audit.csv';
		link.click();
		window.setTimeout(() => URL.revokeObjectURL(url), 1000);
	});
})();
