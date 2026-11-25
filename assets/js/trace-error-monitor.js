/*
** Trace error monitor module for Zabbix.
** Copyright (C) 2026 Trace error monitor module contributors
** SPDX-License-Identifier: AGPL-3.0-only
**
** Adds a "Monitor errors" button to the trace view header in APM > Traces (left of "Errors: N").
** The button opens a popup that creates a preconfigured telemetry query item for the errors of the trace.
*/

(() => {
	const BUTTON_CLASS = 'tem-monitor-button';

	const canConfigureHosts = () => {
		const menu = document.querySelector('.sidebar nav, .sidebar');

		// In kiosk mode there is no menu: show the button and let the server check permissions.
		return menu === null || menu.querySelector('a[href*="action=host.list"]') !== null;
	};

	const getTrace = header => {
		const id_element = header.querySelector('.trace-id');

		if (id_element === null) {
			return null;
		}

		const traceid = id_element.textContent.split(':').pop().trim();
		const row = document.querySelector(`[data-traceid="${CSS.escape(traceid)}"][data-timestamp]`);

		return {
			traceid,
			timestamp: row !== null ? row.dataset.timestamp : String(Math.floor(Date.now() / 1000)),
			errors: parseInt(header.querySelector('.trace-view-header-error .error-count')?.textContent.replace(/\D+/g, '')
				|| '0', 10)
		};
	};

	const decorate = header => {
		if (header.querySelector(`.${BUTTON_CLASS}`) !== null || !canConfigureHosts()) {
			return;
		}

		const trace = getTrace(header);

		if (trace === null || trace.traceid === '') {
			return;
		}

		const button = document.createElement('button');

		button.type = 'button';
		button.className = `btn-alt btn-small ${BUTTON_CLASS}`;
		button.title = trace.errors > 0
			? 'Create a telemetry query item (and trigger) that counts these errors'
			: 'Create a telemetry query item that counts errors of this trace\'s operations';

		const icon = document.createElement('span');
		icon.className = 'tem-icon';
		icon.setAttribute('aria-hidden', 'true');
		icon.textContent = '+';

		const label = document.createElement('span');
		label.className = 'tem-label';
		label.textContent = 'Monitor errors';

		button.append(icon, label);

		button.addEventListener('click', () => {
			const current = getTrace(header);

			PopUp('traceerror.item.edit', {traceid: current.traceid, timestamp: current.timestamp}, {
				dialogueid: 'trace-error-item',
				dialogue_class: 'modal-popup-generic',
				trigger_element: button
			});
		});

		const anchor = header.querySelector('.trace-view-header-error') ?? header.querySelector('.trace-view-close-button');

		header.insertBefore(button, anchor);
	};

	const scan = () => {
		for (const header of document.querySelectorAll('.trace-view-header')) {
			decorate(header);
		}
	};

	const start = () => {
		scan();

		new MutationObserver(mutations => {
			if (mutations.some(m => m.addedNodes.length > 0)) {
				scan();
			}
		}).observe(document.body, {childList: true, subtree: true});
	};

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start);
	}
	else {
		start();
	}
})();
