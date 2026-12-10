/*
** Trace error monitor module for Zabbix.
** Copyright (C) 2026 Trace error monitor module contributors
** SPDX-License-Identifier: AGPL-3.0-only
**
** Adds a "Monitor" link button (bell icon) to:
**   - the trace view header in APM > Traces (left of "Errors: N"): span errors, span exceptions and the log records
**     of the trace by severity;
**   - the log details header in APM > Logs: log records of the service with the record's severity or higher.
** The button opens a popup that creates a preconfigured telemetry query item (and optional trigger).
*/

(() => {
	const BUTTON_CLASS = 'tem-monitor-button';
	const MAX_BODY_LENGTH = 2000;

	// Order of the "Basic information" items in the APM > Logs details panel (apm.log.list.js.php).
	const LOG_DETAILS = {
		severity_text: 4,
		severity_number: 5,
		service: 6,
		body: 7
	};
	const LOG_DETAILS_RESOURCE_GROUP = 2;

	const canConfigureHosts = () => {
		const menu = document.querySelector('.sidebar nav, .sidebar');

		// In kiosk mode there is no menu: show the button and let the server check permissions.
		return menu === null || menu.querySelector('a[href*="action=host.list"]') !== null;
	};

	const getAction = () => new URLSearchParams(window.location.search).get('action');

	/**
	 * Zabbix link button with an icon: <button class="btn-link zi-bell"><span>Monitor</span></button>.
	 */
	const createButton = (title, on_click) => {
		const button = document.createElement('button');

		button.type = 'button';
		button.classList.add('btn-link', 'zi-bell', BUTTON_CLASS);
		button.title = title;
		button.setAttribute('aria-label', title);

		const label = document.createElement('span');
		label.textContent = 'Monitor';

		button.append(label);
		button.addEventListener('click', () => on_click(button));

		return button;
	};

	const openPopup = (parameters, button) => {
		PopUp('traceerror.item.edit', parameters, {
			dialogueid: 'trace-error-item',
			dialogue_class: 'modal-popup-generic',
			trigger_element: button
		});
	};

	/* APM > Traces: trace view header. */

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
			errors: parseInt(header.querySelector('.trace-view-header-error .error-count')?.textContent
				.replace(/\D+/g, '') || '0', 10)
		};
	};

	const decorateTraceHeader = header => {
		if (header.querySelector(`.${BUTTON_CLASS}`) !== null) {
			return;
		}

		const trace = getTrace(header);

		if (trace === null || trace.traceid === '') {
			return;
		}

		const button = createButton(
			'Create a telemetry query item (and trigger) for the errors, exceptions or log records of this trace',
			button => {
				const current = getTrace(header);

				openPopup({source: 'trace', traceid: current.traceid, timestamp: current.timestamp}, button);
			}
		);

		const anchor = header.querySelector('.trace-view-header-error')
			?? header.querySelector('.trace-view-close-button');

		header.insertBefore(button, anchor);
	};

	/* APM > Logs: log details panel. */

	const getDetailItems = group => group !== undefined
		? [...group.querySelectorAll(':scope > .details-group-content > .details-item')]
		: [];

	const getDetailValue = item => item?.querySelector('.details-item-value')?.textContent.trim() ?? '';

	const getLogRecord = panel => {
		const groups = [...panel.querySelectorAll(':scope > .details-panel-groups > .details-group')];
		const basic = getDetailItems(groups[0]);

		if (basic.length <= LOG_DETAILS.body) {
			return null;
		}

		const host_item = getDetailItems(groups[LOG_DETAILS_RESOURCE_GROUP])
			.find(item => item.querySelector('.details-item-name')?.textContent.trim() === 'host.name');

		const severity_number = parseInt(getDetailValue(basic[LOG_DETAILS.severity_number]), 10);

		return {
			source: 'log',
			service: getDetailValue(basic[LOG_DETAILS.service]),
			severity_number: Number.isNaN(severity_number) ? 0 : Math.min(24, Math.max(0, severity_number)),
			severity_text: getDetailValue(basic[LOG_DETAILS.severity_text]),
			body: getDetailValue(basic[LOG_DETAILS.body]).slice(0, MAX_BODY_LENGTH),
			host_name: getDetailValue(host_item)
		};
	};

	const decorateLogDetails = panel => {
		const header = panel.querySelector(':scope > .details-panel-header');

		if (header === null || header.querySelector(`.${BUTTON_CLASS}`) !== null) {
			return;
		}

		const record = getLogRecord(panel);

		if (record === null || record.service === '') {
			return;
		}

		const button = createButton(
			'Create a telemetry query item (and trigger) counting log records of this service with this severity '
				+ 'or higher',
			button => openPopup(getLogRecord(panel) ?? record, button)
		);

		header.insertBefore(button, header.querySelector('.details-panel-close'));
	};

	/* Page scan. */

	const scan = () => {
		if (!canConfigureHosts()) {
			return;
		}

		for (const header of document.querySelectorAll('.trace-view-header')) {
			decorateTraceHeader(header);
		}

		if (getAction() === 'apm.log.list') {
			for (const panel of document.querySelectorAll('.details-panel')) {
				decorateLogDetails(panel);
			}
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
