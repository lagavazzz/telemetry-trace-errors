<?php
/*
** Trace error monitor module for Zabbix.
** Copyright (C) 2026 Trace error monitor module contributors
** SPDX-License-Identifier: AGPL-3.0-only
**
** @var CView $this
*/
?>

window.trace_error_item_edit = new class {

	// Locale independent severity names for item keys and tags (OpenTelemetry levels 1..6).
	static LEVEL_KEYS = ['', 'trace', 'debug', 'info', 'warning', 'error', 'fatal'];

	// Default trigger severity per log level: TRACE, DEBUG - Not classified, INFO - Information, WARN - Warning,
	// ERROR - Average, FATAL - High.
	static LEVEL_PRIORITIES = [0, 0, 0, 1, 2, 3, 4];

	static ISSUE_SPEC = {
		errors: {
			alias: 'errors',
			signal: 'Traces',
			what: 'error spans',
			message_label: <?= json_encode(_('Only spans with the same status message')) ?>
		},
		exceptions: {
			alias: 'exceptions',
			signal: 'Traces',
			what: 'spans with an exception event',
			message_label: <?= json_encode(_('Only spans with the same exception type')) ?>
		},
		logs: {
			alias: 'records',
			signal: 'Logs',
			what: 'log records',
			message_label: <?= json_encode(_('Only records with the same body')) ?>
		}
	};

	init({level_names, count_context}) {
		this.level_names = level_names;
		this.count_context = count_context;

		this.overlay = overlays_stack.getById('trace-error-item');
		this.dialogue = this.overlay.$dialogue[0];
		this.form = this.dialogue.querySelector('#trace-error-item-form');
		this.name_edited = false;
		this.key_edited = false;
		this.priority_edited = false;
		this.auto_priority = String(this.form.querySelector('#trigger_priority')?.value ?? '');

		this.form.querySelector('[name="name"]').addEventListener('input', () => this.name_edited = true);
		this.form.querySelector('[name="key"]').addEventListener('input', () => this.key_edited = true);

		this.form.addEventListener('change', e => {
			const priority_select = e.target instanceof Element ? e.target.closest('#trigger_priority') : null;

			if (priority_select !== null) {
				// A value different from the last automatic one was chosen by the user: keep it from now on.
				if (String(priority_select.value) !== this.auto_priority) {
					this.priority_edited = true;
				}

				return;
			}

			this.update();
		});
		this.form.addEventListener('input', () => this.updateSummary());

		jQuery('#hostid').on('change', () => this.updateSummary());

		this.update();
	}

	getIssue() {
		const input = this.form.querySelector('[name="issue"]:checked')
			?? this.form.querySelector('input[type="hidden"][name="issue"]');

		return input !== null ? input.value : 'errors';
	}

	getTarget() {
		const checked = this.form.querySelector('[name="target"]:checked');

		return checked !== null ? JSON.parse(checked.value) : null;
	}

	/**
	 * @returns {{level: number}|{text: string}|null}
	 */
	getSeverity() {
		const value = this.form.querySelector('[name="log_severity"]:checked')?.value ?? '';

		if (/^[1-6]$/.test(value)) {
			return {level: Number(value)};
		}

		if (value.startsWith('text:')) {
			return {text: value.slice(5)};
		}

		return null;
	}

	static quoteKeyParam(value) {
		return '"' + value.replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '"';
	}

	static setRowVisible(label, field, visible) {
		for (const element of [label, field]) {
			if (element !== null) {
				element.style.display = visible ? '' : 'none';
			}
		}
	}

	/**
	 * Number of records of a log target that match the severity.
	 */
	static countLogRecords(target, severity) {
		if (severity === null) {
			return 0;
		}

		if ('text' in severity) {
			return Number(target.texts[severity.text] ?? 0);
		}

		return Object.entries(target.levels)
			.filter(([level]) => Number(level) >= severity.level)
			.reduce((sum, [, count]) => sum + Number(count), 0);
	}

	/**
	 * Sample message of a target that can be used as an extra condition (status message, exception type, log body).
	 */
	static getMessage(target, severity) {
		switch (target.issue) {
			case 'errors':
				return target.scope === 'operation' ? (target.messages[0] ?? '') : '';

			case 'exceptions':
				return target.messages[0] ?? '';

			default:
				if (severity === null) {
					return '';
				}

				if ('text' in severity) {
					return target.level_messages['0'] ?? '';
				}

				// The body of the most severe matching record.
				for (let level = 6; level >= severity.level; level--) {
					if (target.level_messages[level] !== undefined) {
						return target.level_messages[level];
					}
				}

				return '';
		}
	}

	update() {
		const issue = this.getIssue();
		const spec = this.constructor.ISSUE_SPEC[issue];

		// Show the scopes of the chosen issue only.
		const cards = [...this.form.querySelectorAll('.tem-target')];

		for (const card of cards) {
			card.hidden = card.dataset.issue !== issue;
		}

		const checked = this.form.querySelector('[name="target"]:checked');

		if (checked === null || checked.closest('.tem-target').hidden) {
			const first = cards.find(card => !card.hidden)?.querySelector('[name="target"]');

			if (first) {
				first.checked = true;
			}
		}

		const target = this.getTarget();

		if (target === null) {
			return;
		}

		// Log severity.
		const is_logs = issue === 'logs';

		this.constructor.setRowVisible(this.form.querySelector('#tem-severity-label'),
			this.form.querySelector('#tem-severity-field'), is_logs
		);

		const severity = is_logs ? this.getSeverity() : null;

		this.form.querySelector('.tem-severity-hint').style.display = severity !== null && 'level' in severity
			? ''
			: 'none';

		if (is_logs) {
			for (const card of cards.filter(card => !card.hidden)) {
				const card_target = JSON.parse(card.querySelector('[name="target"]').value);
				const count = this.constructor.countLogRecords(card_target, severity);
				const match = card.querySelector('.tem-log-match');

				match.textContent = count > 0
					? `${count} matching ${this.count_context}`
					: `none matching ${this.count_context}`;

				const message = card.querySelector('.tem-message');
				const sample = this.constructor.getMessage(card_target, severity);

				message.textContent = sample;
				message.title = sample;
			}
		}

		// Extra condition on the status message / exception type / log body.
		const message = this.constructor.getMessage(target, severity);
		const message_label = this.form.querySelector('.tem-match-message');
		const message_checkbox = this.form.querySelector('[name="match_message"]');

		message_label.style.display = message !== '' ? '' : 'none';
		message_label.querySelector('.tem-match-message-label').textContent = spec.message_label;
		message_label.querySelector('.tem-match-message-text').textContent = message !== ''
			? `"${message.length > 120 ? message.slice(0, 120) + '…' : message}"`
			: '';

		if (message === '') {
			message_checkbox.checked = false;
		}

		const with_message = message_checkbox.checked;

		this.form.querySelector('[name="message"]').value = with_message ? message : '';

		const {name, key} = this.getNameAndKey(target, severity, with_message ? message : '');

		if (!this.name_edited) {
			this.form.querySelector('[name="name"]').value = name.slice(0, 255);
		}

		if (!this.key_edited) {
			this.form.querySelector('[name="key"]').value = key;
		}

		if (!this.priority_edited) {
			this.setPriority(this.getDefaultPriority(issue, severity));
		}

		const trigger_enabled = this.form.querySelector('[name="create_trigger"]').checked;

		for (const input of this.form.querySelectorAll('.tem-trigger-fields input, .tem-trigger-fields z-select')) {
			input.disabled = !trigger_enabled;
		}

		this.updateSummary();
	}

	getNameAndKey(target, severity, message) {
		const q = this.constructor.quoteKeyParam;
		let name;
		let key;

		if (target.issue === 'logs') {
			const severity_name = severity === null
				? ''
				: ('text' in severity ? `"${severity.text}"` : `${this.level_names[severity.level]}+`);
			const severity_key = severity === null
				? ''
				: ('text' in severity ? severity.text : `${this.constructor.LEVEL_KEYS[severity.level]}+`);

			name = target.scope === 'all'
				? `APM: ${severity_name} logs in all services`
				: `APM: ${severity_name} logs in ${target.service}`;
			key = `apm.logs[${target.scope === 'all' ? '' : q(target.service)},${q(severity_key)}]`;
		}
		else {
			const word = target.issue === 'errors' ? 'errors' : 'exceptions';
			const prefix = target.issue === 'errors' ? 'apm.span.errors' : 'apm.span.exceptions';

			switch (target.scope) {
				case 'operation':
					name = `APM: ${word} in ${target.service} ${target.operation}`;
					key = `${prefix}[${q(target.service)},${q(target.operation)}]`;
					break;

				case 'service':
					name = `APM: ${word} in ${target.service}`;
					key = `${prefix}[${q(target.service)}]`;
					break;

				default:
					name = `APM: ${word} in all services`;
					key = prefix;
			}
		}

		if (message !== '') {
			const short = message.length > 60 ? message.slice(0, 60) + '…' : message;

			name += ` (${short})`;
			key = key.endsWith(']')
				? key.slice(0, -1) + ',' + q(message.slice(0, 255)) + ']'
				: key + '[' + q(message.slice(0, 255)) + ']';
		}

		return {name, key};
	}

	getDefaultPriority(issue, severity) {
		if (issue !== 'logs' || severity === null) {
			return 3;
		}

		if ('level' in severity) {
			return this.constructor.LEVEL_PRIORITIES[severity.level];
		}

		const text = severity.text.toLowerCase();

		if (/fatal|crit|emerg|alert|panic/.test(text)) {
			return 4;
		}

		if (/err/.test(text)) {
			return 3;
		}

		if (/warn/.test(text)) {
			return 2;
		}

		return /info|notice/.test(text) ? 1 : 0;
	}

	setPriority(priority) {
		const select = this.form.querySelector('#trigger_priority');

		this.auto_priority = String(priority);

		if (select !== null && String(select.value) !== this.auto_priority) {
			select.value = this.auto_priority;
		}
	}

	getConditions(target, severity) {
		const conditions = [];
		const with_message = this.form.querySelector('[name="match_message"]').checked;
		const message = this.form.querySelector('[name="message"]').value;

		switch (target.issue) {
			case 'errors':
				conditions.push('StatusCode = Error');
				break;

			case 'exceptions':
				conditions.push('Events.Name = exception');
				break;

			default:
				if (severity !== null) {
					conditions.push('text' in severity
						? `SeverityText = ${severity.text}`
						: `SeverityNumber >= ${severity.level * 4 - 3}`
					);
				}
		}

		if (target.scope !== 'all') {
			conditions.push(`ServiceName = ${target.service}`);
		}

		if (target.scope === 'operation') {
			conditions.push(`SpanName = ${target.operation}`);
		}

		if (with_message && message !== '') {
			const short = message.length > 80 ? message.slice(0, 80) + '…' : message;

			switch (target.issue) {
				case 'errors':
					conditions.push(`StatusMessage ${message.length > 255 ? 'contains' : '='} ${short}`);
					break;

				case 'exceptions':
					conditions.push(`Events.Attributes[exception.type] = ${short}`);
					break;

				default:
					conditions.push(`Body ${message.length > 255 ? 'contains' : '='} ${short}`);
			}
		}

		return conditions;
	}

	updateSummary() {
		const target = this.getTarget();

		if (target === null) {
			return;
		}

		const spec = this.constructor.ISSUE_SPEC[target.issue];
		const severity = target.issue === 'logs' ? this.getSeverity() : null;
		const value = name => (this.form.querySelector(`[name="${name}"]`)?.value ?? '').trim();
		const summary = this.form.querySelector('.tem-summary');
		const host = jQuery('#hostid').multiSelect('getData')[0];

		const lines = [
			['Telemetry query', `${spec.signal} · count() as "${spec.alias}" · `
				+ this.getConditions(target, severity).join(' and ')
			],
			['Value', `number of ${spec.what} in each ${value('granularity')} bucket, `
				+ `${value('time_shift')} behind the run time, summed per run (JSONPath $[*].${spec.alias}.sum(), `
				+ `0 when there are none)`]
		];

		if (this.form.querySelector('[name="create_trigger"]').checked) {
			lines.push(['Trigger', `sum(/${host !== undefined ? host.name : '…'}/${value('key')},`
				+ `${value('trigger_period')})>${value('trigger_threshold')}`
			]);
		}

		summary.replaceChildren(...lines.map(([label, text]) => {
			const row = document.createElement('div');
			const strong = document.createElement('span');

			strong.className = 'tem-summary-label grey';
			strong.textContent = label;
			row.append(strong, document.createTextNode(text));

			return row;
		}));
	}

	submit() {
		this.removeMessages();
		this.overlay.setLoading();

		const curl = new Curl('zabbix.php');
		curl.setArgument('action', 'traceerror.item.create');

		fetch(curl.getUrl(), {
			method: 'POST',
			headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
			body: new URLSearchParams(new FormData(this.form))
		})
			.then(response => response.json())
			.then(response => {
				if ('error' in response) {
					throw {error: response.error};
				}

				overlayDialogueDestroy(this.overlay.dialogueid);

				clearMessages();
				addMessage(makeMessageBox('good', response.success.messages, response.success.title, true, false));

				// Open the created item in the standard item form, so the configuration can be reviewed.
				PopUp('item.edit', {context: 'host', hostid: response.hostid, itemid: response.itemid}, {
					dialogueid: 'item-edit',
					dialogue_class: 'modal-popup-large',
					prevent_navigation: true
				});
			})
			.catch(exception => {
				let title = null;
				let messages;

				if (typeof exception === 'object' && 'error' in exception) {
					title = exception.error.title ?? null;
					messages = exception.error.messages;
				}
				else {
					messages = [<?= json_encode(_('Unexpected server error.')) ?>];
				}

				this.form.parentNode.insertBefore(makeMessageBox('bad', messages, title)[0], this.form);
			})
			.finally(() => this.overlay.unsetLoading());
	}

	removeMessages() {
		for (const el of [...this.form.parentNode.children]) {
			if (el.matches('.msg-good, .msg-bad, .msg-warning')) {
				el.remove();
			}
		}
	}
};
