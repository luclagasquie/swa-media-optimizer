(() => {
	'use strict';

	const screen = document.getElementById('swa-settings');
	if (!screen) {
		return;
	}

	const form = screen.querySelector('.swa-form');
	const mode = screen.querySelector('#swa-limit_mode');
	const custom = screen.querySelector('#swa-limit_custom');
	const customLabel = screen.querySelector('#swa-custom-label');
	const enabled = screen.querySelector('#swa-enabled');
	const enabledState = screen.querySelector('#swa-enabled-state');
	const preview = screen.querySelector('#swa-preview-result');
	const dirty = screen.querySelector('#swa-dirty');
	screen.querySelector('.swa-reset').hidden = false;
	const actions = screen.querySelector('footer.swa-actions');
	const tabs = [...screen.querySelectorAll('.swa-tabs a')];
	const panels = [...screen.querySelectorAll('.swa-panel')];
	const formatter = new Intl.NumberFormat(document.documentElement.lang || undefined);
	const snapshot = () => new URLSearchParams(new FormData(form)).toString();
	let saving = false;

	function showPanel(hash) {
		const selected = panels.find((panel) => `#${panel.id}` === hash) || panels[0];
		actions.hidden = ['swa-batch', 'swa-audit', 'swa-dashboard'].includes(selected.id);
		for (const panel of panels) {
			panel.hidden = panel !== selected;
		}
		for (const tab of tabs) {
			if (tab.hash === `#${selected.id}`) {
				tab.setAttribute('aria-current', 'location');
			} else {
				tab.removeAttribute('aria-current');
			}
		}
	}

	function updatePreview() {
		const isCustom = mode.value === 'custom';
		custom.hidden = !isCustom;
		customLabel.hidden = !isCustom;
		custom.disabled = !isCustom;
		custom.required = isCustom;
		const limit = isCustom ? custom.valueAsNumber : Number(mode.value);
		if (!Number.isFinite(limit) || (isCustom && !custom.validity.valid)) {
			preview.value = '—';
			return;
		}
		const ratio = limit === 0 ? 1 : Math.min(1, limit / 6000);
		const width = formatter.format(Math.max(1, Math.round(6000 * ratio)));
		const height = formatter.format(Math.max(1, Math.round(4000 * ratio)));
		preview.value = `${width} × ${height} px`;
	}

	for (const tab of tabs) {
		tab.addEventListener('click', (event) => {
			if (event.button !== 0 || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) {
				return;
			}
			event.preventDefault();
			history.replaceState(null, '', tab.hash);
			showPanel(tab.hash);
		});
	}
	window.addEventListener('hashchange', () => showPanel(location.hash));

	for (const slider of screen.querySelectorAll('[data-quality]')) {
		const number = document.getElementById(slider.dataset.quality);
		slider.addEventListener('input', () => { number.value = slider.value; });
		number.addEventListener('input', () => {
			if (number.validity.valid) {
				slider.value = number.value;
			}
		});
	}

	form.addEventListener('invalid', () => {
		const first = [...form.elements].find((element) => element.willValidate && !element.validity.valid);
		const panel = first?.closest('.swa-panel');
		if (panel) {
			showPanel(`#${panel.id}`);
		}
	}, true);

	showPanel(location.hash);
	updatePreview();
	const initial = snapshot();
	form.addEventListener('input', () => {
		updatePreview();
		enabledState.textContent = enabled.checked ? enabledState.dataset.on : enabledState.dataset.off;
		dirty.hidden = snapshot() === initial;
	});
	form.addEventListener('submit', (event) => {
		if (event.submitter?.classList.contains('swa-reset') && !window.confirm(form.dataset.reset)) {
			event.preventDefault();
			return;
		}
		saving = true;
	});
	window.addEventListener('beforeunload', (event) => {
		if (!saving && snapshot() !== initial) {
			event.preventDefault();
			event.returnValue = '';
		}
	});

	const browser = screen.querySelector('#swa-browser-runtime');
	const basicSupport = window.isSecureContext && typeof WebAssembly === 'object'
		&& typeof Worker === 'function' && typeof OffscreenCanvas === 'function'
		&& (navigator.deviceMemory === undefined || navigator.deviceMemory > 2);
	browser.textContent = basicSupport ? browser.dataset.ready : browser.dataset.missing;

	const copy = screen.querySelector('#swa-copy');
	const report = screen.querySelector('#swa-report');
	const copyStatus = screen.querySelector('#swa-copy-status');
	copy.addEventListener('click', async () => {
		const lines = [...report.querySelectorAll('div')].map((row) => {
			return `${row.querySelector('dt').textContent.trim()} — ${row.querySelector('dd').textContent.trim()}`;
		});
		try {
			await navigator.clipboard.writeText(lines.join('\n'));
			copyStatus.textContent = copy.dataset.copied;
		} catch {
			const range = document.createRange();
			range.selectNodeContents(report);
			const selection = window.getSelection();
			selection.removeAllRanges();
			selection.addRange(range);
			copyStatus.textContent = copy.dataset.error;
		}
	});
})();
