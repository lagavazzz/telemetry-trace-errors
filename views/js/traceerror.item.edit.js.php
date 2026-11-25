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

	init() {
		this.overlay = overlays_stack.getById('trace-error-item');
		this.dialogue = this.overlay.$dialogue[0];
		this.form = this.dialogue.querySelector('#trace-error-item-form');
		this.name_edited = false;
		this.key_edited = false;

		this.form.querySelector('[name="name"]').addEventListener('input', () => this.name_edited = true);
		this.form.querySelector('[name="key"]').addEventListener('input', () => this.key_edited = true);
		this.form.addEventListener('change', () => this.update());
		this.form.addEventListener('input', () => this.updateSummary());

		jQuery('#hostid').on('change', () => this.updateSummary());

		this.update();
	}

	getTarget() {
		const checked = this.form.querySelector('[name="target"]:checked');

		return checked !== null ? JSON.parse(checked.value) : null;
	}

	static quoteKeyParam(value) {
		return '"' + value.replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '"';
	}

	update() {
		const target = this.getTarget();

		if (target === null) {
			return;
		}

		// Status message filter is available for a single operation with a known message.
		const message_label = this.form.querySelector('.tem-match-message');
		const message_checkbox = this.form.querySelector('[name="match_message"]');
		const has_message = target.match === 'operation' && target.message !== '';

		message_label.style.display = has_message ? '' : 'none';
		message_label.querySelector('.tem-match-message-text').textContent = has_message ? `"${target.message}"` : '';

		if (!has_message) {
			message_checkbox.checked = false;
		}

		const with_message = message_checkbox.checked;

		let name;
		let key;

		switch (target.match) {
			case 'operation':
				name = `APM: errors in ${target.service} ${target.operation}`;
				key = `apm.span.errors[${trace_error_item_edit.constructor.quoteKeyParam(target.service)},`
					+ `${trace_error_item_edit.constructor.quoteKeyParam(target.operation)}]`;
				break;

			case 'service':
				name = `APM: errors in ${target.service}`;
				key = `apm.span.errors[${trace_error_item_edit.constructor.quoteKeyParam(target.service)}]`;
				break;

			default:
				name = 'APM: errors in all services';
				key = 'apm.span.errors';
		}

		if (with_message) {
			name += ` (${target.message})`;
			key = key.endsWith(']')
				? key.slice(0, -1) + ',' + trace_error_item_edit.constructor.quoteKeyParam(target.message) + ']'
				: key;
		}

		if (!this.name_edited) {
			this.form.querySelector('[name="name"]').value = name.slice(0, 255);
		}

		if (!this.key_edited) {
			this.form.querySelector('[name="key"]').value = key;
		}

		const trigger_enabled = this.form.querySelector('[name="create_trigger"]').checked;

		for (const input of this.form.querySelectorAll('.tem-trigger-fields input, .tem-trigger-fields z-select')) {
			input.disabled = !trigger_enabled;
		}

		this.updateSummary();
	}

	updateSummary() {
		const target = this.getTarget();
		const value = name => (this.form.querySelector(`[name="${name}"]`)?.value ?? '').trim();
		const summary = this.form.querySelector('.tem-summary');
		const conditions = ['StatusCode = Error'];

		if (target.match !== 'all') {
			conditions.push(`ServiceName = ${target.service}`);
		}

		if (target.match === 'operation') {
			conditions.push(`SpanName = ${target.operation}`);
		}

		if (target.match === 'operation' && this.form.querySelector('[name="match_message"]').checked) {
			conditions.push(`StatusMessage = ${target.message}`);
		}

		const host = jQuery('#hostid').multiSelect('getData')[0];

		const lines = [
			['Telemetry query', `Traces · count() as "errors" · ${conditions.join(' and ')}`],
			['Value', `number of error spans in each ${value('granularity')} bucket, `
				+ `${value('time_shift')} behind the run time, summed per run (JSONPath $[*].errors.sum(), `
				+ `0 when there are no errors)`]
		];

		if (this.form.querySelector('[name="create_trigger"]').checked) {
			lines.push(['Trigger', `sum(/${host !== undefined ? host.name : '…'}/${value('key')},`
				+ `${value('trigger_period')})>${value('trigger_threshold')}`
			]);
		}

		summary.replaceChildren(...lines.map(([label, text]) => {
			const row = document.createElement('div');
			const strong = document.createElement('span');

			strong.className = 'tem-summary-label';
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

trace_error_item_edit.init();
