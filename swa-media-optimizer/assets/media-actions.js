(() => {
	'use strict';

	const config = window.swaMediaActions;

	async function request(action, parameters) {
		const response = await fetch(config.url, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams({ action, nonce: config.nonce, ...parameters }),
		});
		const result = await response.json();
		if (!result.success) {
			const error = new Error(result.data?.message || (result.data?.code === 'session' ? config.invalid : config.error));
			error.code = result.data?.code;
			throw error;
		}
		return result.data;
	}

	document.addEventListener('click', async (event) => {
		const button = event.target.closest('button[data-swa-media]');
		if (!button || button.disabled) {
			return;
		}
		const { swaMedia: id, mode } = button.dataset;
		if (mode === 'restore' && !window.confirm(config.confirmRestore)) {
			return;
		}

		const status = button.parentElement.querySelector('[role="status"]');
		button.disabled = true;
		status.textContent = config.working;
		try {
			const result = await request('swa_media_process', { id, mode });
			if (result.attachment) {
				const attachment = result.attachment;
				window.wp?.media?.attachment(id).set(attachment);

				const preview = document.querySelector(`#thumbnail-head-${id} img`);
				if (preview) {
					preview.src = attachment.sizes?.large?.url || attachment.url;
				}
				const url = document.getElementById('attachment_url');
				if (url) {
					url.value = attachment.url;
				}
			}
			for (const control of document.querySelectorAll(`button[data-swa-media="${id}"]`)) {
				if (result.status !== 'skipped') {
					control.dataset.mode = result.status === 'optimized' ? 'restore' : 'optimize';
					control.textContent = config[control.dataset.mode];
				}
				control.parentElement.querySelector('[role="status"]').textContent = config[result.status];
			}
		} catch (error) {
			status.textContent = error.code ? error.message : config.error;
		} finally {
			button.disabled = false;
		}
	});

	const panel = document.getElementById('swa-batch');
	if (!panel) {
		return;
	}
	const startButtons = [...panel.querySelectorAll('[data-swa-start]')];
	const pause = panel.querySelector('[data-swa-pause]');
	const resume = panel.querySelector('[data-swa-resume]');
	const status = panel.querySelector('[data-swa-status]');
	const stats = panel.querySelector('[data-swa-stats]');
	const errors = panel.querySelector('[data-swa-errors]');
	let running = false;
	let stopRequested = false;
	let job;

	try {
		job = JSON.parse(sessionStorage.getItem(config.sessionKey));
	} catch {
		// In this session the browser may prevent access to storage.
	}

	function saveProgress() {
		try {
			sessionStorage.setItem(config.sessionKey, JSON.stringify(job));
		} catch {
			// The current page can still pause and resume the operation.
		}
	}

	function render(message) {
		for (const button of startButtons) {
			button.disabled = running;
		}
		pause.hidden = !running;
		pause.disabled = stopRequested;
		resume.hidden = running || !job || job.finished;
		status.textContent = message;
		stats.textContent = job ? (job.repair ? config.repairStats : config.stats).replace(/\{(\w+)\}/g, (label, key) => job.counts[key] ?? label) : '';
		errors.replaceChildren();
		for (const { id, message } of job?.errors || []) {
			const entry = document.createElement('li');
			entry.textContent = `#${id} · ${message}`;
			errors.append(entry);
		}
	}

	async function run() {
		running = true;
		stopRequested = false;
		render(config.working);
		let ending = config.paused;
		try {
			while (!stopRequested) {
				const { mode, after, until } = job;
				const page = await request('swa_media_queue', { mode, after, until });
				job.until = page.until;
				saveProgress();
				if (!page.ids.length) {
					job.finished = true;
					saveProgress();
					ending = config.done;
					break;
				}

				for (const id of page.ids) {
					if (stopRequested) {
						break;
					}
					try {
						const result = await request('swa_media_process', { mode, id, batch: '1' });
						job.counts[result.status] = (job.counts[result.status] || 0) + 1;
						if (job.repair) {
							job.counts.references += result.changes || 0;
							job.counts.metadata += Number(result.metadata || false);
							const details = [...(result.issues || [])];
							if (mode === 'simulate') {
								if (result.changes) {
									details.push(...Object.entries(result.map).map(([source, target]) => source + ' → ' + target));
								}
								details.push(...Object.entries(result.sizes || {}).map(([size, value]) => size + ' · ' + value));
							}
							for (const message of details) {
								job.errors.push({ id, message });
							}
							job.errors = job.errors.slice(-100);
						}
					} catch (error) {
						if (!error.code || error.code === 'session' || error.code === 'busy' || error.code === 'save') {
							throw error;
						}
						job.counts.errors++;
						job.errors = [...job.errors.slice(-19), { id, message: error.message }];
					}
					job.counts.total++;
					job.after = id;
					saveProgress();
					render(config.working);
				}
			}
		} catch (error) {
			ending = error.code ? error.message : config.error;
		} finally {
			running = false;
			stopRequested = false;
			render(ending);
		}
	}

	for (const button of startButtons) {
		button.addEventListener('click', () => {
			const mode = button.dataset.swaStart;
			const prompt = {
				restore: config.confirmBatchRestore,
				optimize: config.confirmBatchOptimize,
				repair: config.confirmBatchRepair,
				undo: config.confirmBatchUndo,
			}[mode];
			if (prompt && !window.confirm(prompt)) {
				return;
			}
			job = {
				mode, repair: !['restore', 'optimize'].includes(mode), after: 0, until: 0, finished: false, errors: [],
				counts: { total: 0, optimized: 0, restored: 0, skipped: 0, errors: 0, references: 0, metadata: 0 },
			};
			saveProgress();
			run();
		});
	}
	pause.addEventListener('click', () => {
		stopRequested = true;
		pause.disabled = true;
	});
	resume.addEventListener('click', run);
	render(job ? (job.finished ? config.done : config.paused) : '');
})();
