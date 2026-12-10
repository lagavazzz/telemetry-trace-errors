<?php declare(strict_types = 0);
/*
** Trace error monitor module for Zabbix.
** Copyright (C) 2026 Trace error monitor module contributors
**
** This program is free software: you can redistribute it and/or modify it under the terms of
** the GNU Affero General Public License as published by the Free Software Foundation, version 3.
**
** This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY;
** without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
** See the GNU Affero General Public License for more details.
**
** You should have received a copy of the GNU Affero General Public License along with this program.
** If not, see <https://www.gnu.org/licenses/>.
**
** SPDX-License-Identifier: AGPL-3.0-only
**
** @var CView $this
** @var array $data
*/

$form = (new CForm())
	->setId('trace-error-item-form')
	->setName('trace_error_item_form')
	->addVar(CSRF_TOKEN_NAME, CCsrfTokenHelper::get('traceerror.item.create'), 'trace-error-csrf')
	->addVar('traceid', $data['traceid'], 'trace-error-traceid')
	->addVar('message', '', 'tem-message-value')
	->addItem((new CSubmitButton())->addClass(ZBX_STYLE_FORM_SUBMIT_HIDDEN));

$grid = new CFormGrid();

// What to monitor.
$issue_labels = [
	'errors' => _('Span errors'),
	'exceptions' => _('Exceptions'),
	'logs' => _('Log records')
];

if ($data['source'] === 'trace') {
	$issue_list = (new CRadioButtonList('issue', $data['issue']))
		->setId('tem-issue')
		->setModern();

	foreach ($issue_labels as $issue => $label) {
		$count = $data['issue_counts'][$issue];
		$issue_list->addValue($count > 0 ? $label.' ('.$count.')' : $label, $issue, 'tem-issue-'.$issue);
	}

	$grid->addItem([
		new CLabel(_('Monitor'), 'tem-issue'),
		new CFormField($issue_list)
	]);
}
else {
	$form->addVar('issue', 'logs', 'tem-issue');
}

// Minimum log severity.
$severity_list = (new CRadioButtonList('log_severity', $data['log_severity']))
	->setId('tem-log-severity')
	->setModern();

$option_index = 0;

foreach ($data['severity_options'] as $value => $label) {
	$severity_list->addValue($label, (string) $value, 'tem-log-severity-'.$option_index++);
}

$grid->addItem([
	(new CLabel(_('Severity'), 'tem-log-severity'))->setId('tem-severity-label'),
	(new CFormField([
		$severity_list,
		(new CSpan(_('and higher')))->addClass('tem-severity-hint '.ZBX_STYLE_GREY)
	]))->setId('tem-severity-field')
]);

// Scope cards.
$cards = (new CDiv())->addClass('radio-card-list tem-targets');

$hints = [
	'errors' => [
		'operation' => _('Error spans of this operation'),
		'service' => _('Error spans of any operation of this service'),
		'all' => _('Error spans of any service')
	],
	'exceptions' => [
		'operation' => _('Spans of this operation with an exception event'),
		'service' => _('Spans of this service with an exception event'),
		'all' => _('Spans of any service with an exception event')
	],
	'logs' => [
		'service' => _('Log records of this service'),
		'all' => _('Log records of any service')
	]
];

foreach ($data['targets'] as $index => $target) {
	$issue = $target['issue'];

	switch ($target['scope']) {
		case 'operation':
			$title = [
				(new CSpan($target['service']))->addClass('tem-service'),
				' · ',
				(new CSpan($target['operation']))->addClass('tem-operation')
			];
			break;

		case 'service':
			$title = $issue === 'logs'
				? (new CSpan($target['service']))->addClass('tem-service')
				: [_('All operations of'), ' ', (new CSpan($target['service']))->addClass('tem-service')];
			break;

		default:
			$title = (new CSpan(_('All services')))->addClass('tem-service');
	}

	$badges = (new CDiv())->addClass('tem-badges');

	if ($issue === 'logs') {
		$levels = $target['levels'];
		krsort($levels);

		foreach ($levels as $level => $count) {
			// Records without a severity number are shown by their severity text when they have one.
			if ($level == APM_LOG_SEVERITY_UNSPECIFIED && $target['texts']) {
				continue;
			}

			$badges->addItem(
				(new CSpan($data['level_names'][$level].' '.$count))->addClass($data['level_classes'][$level])
			);
		}

		foreach ($target['texts'] as $text => $count) {
			$badges->addItem((new CSpan('"'.$text.'" '.$count))->addClass(ZBX_STYLE_STATUS_GREY));
		}

		$badges->addItem(
			(new CSpan($target['count'] == 0 ? _('No records').' '.$data['count_context'] : ''))
				->addClass('tem-log-match '.ZBX_STYLE_GREY)
		);
	}
	elseif ($target['count'] > 0) {
		$badges->addItem(
			(new CSpan($issue === 'errors'
				? _n('%1$s error', '%1$s errors', $target['count']).' '.$data['count_context']
				: _n('%1$s exception', '%1$s exceptions', $target['count']).' '.$data['count_context']
			))->addClass($issue === 'errors' ? ZBX_STYLE_STATUS_RED : ZBX_STYLE_STATUS_YELLOW)
		);
	}

	$value = json_encode([
		'issue' => $issue,
		'scope' => $target['scope'],
		'service' => $target['service'],
		'operation' => $target['operation'],
		'messages' => $target['messages'],
		'levels' => (object) ($target['levels'] ?? []),
		'texts' => (object) ($target['texts'] ?? []),
		'level_messages' => (object) ($target['level_messages'] ?? [])
	]);

	$messages = $issue !== 'logs' && $target['messages']
		? (new CDiv(implode(' · ', $target['messages'])))
			->addClass('tem-message')
			->addClass($issue === 'errors' ? ZBX_STYLE_RED : null)
			->setTitle(implode("\n", $target['messages']))
		: (new CDiv())->addClass('tem-message');

	$cards->addItem(
		(new CTag('label', true, [
			(new CDiv([
				(new CSpan($title))->addClass('tem-target-title'),
				(new CSpan(
					(new CInput('radio', 'target', $value))
						->setId('tem-target-'.$index)
						->setAttribute('aria-label', $hints[$issue][$target['scope']])
				))->addClass('radio-card-selector')
			]))->addClass('radio-card-label'),
			(new CDiv($hints[$issue][$target['scope']]))->addClass(ZBX_STYLE_GREY),
			$badges,
			$messages
		]))
			->addClass('radio-card tem-target')
			->setAttribute('data-issue', $issue)
	);
}

$host_ms = (new CMultiSelect([
	'name' => 'hostid',
	'object_name' => 'hosts',
	'multiple' => false,
	'data' => $data['host'] !== null ? [$data['host']] : [],
	'popup' => [
		'parameters' => [
			'srctbl' => 'hosts',
			'srcfld1' => 'hostid',
			'dstfrm' => $form->getName(),
			'dstfld1' => 'hostid',
			'editable' => true
		]
	]
]))
	->setWidth(ZBX_TEXTAREA_STANDARD_WIDTH)
	->setAriaRequired();

$severity_select = (new CSelect('trigger_priority'))
	->setId('trigger_priority')
	->setFocusableElementId('trigger-priority-focusable')
	->setValue($data['defaults']['trigger_priority']);

foreach ($data['severities'] as $severity => $name) {
	$severity_select->addOption(new CSelectOption($severity, $name));
}

$grid
	->addItem([
		new CLabel(_('Scope')),
		new CFormField([
			$cards,
			(new CLabel([
				(new CCheckBox('match_message'))->setId('tem-match-message'),
				' ',
				(new CSpan())->addClass('tem-match-message-label'),
				' ',
				(new CSpan())->addClass('tem-match-message-text '.ZBX_STYLE_GREY)
			], 'tem-match-message'))->addClass('tem-match-message')
		])
	])
	->addItem([
		(new CLabel(_('Host'), 'hostid_ms'))->setAsteriskMark(),
		new CFormField([
			$host_ms,
			(new CDiv(_('The item is created on this host. Use a host that represents the service.')))
				->addClass(ZBX_STYLE_GREY)
				->addClass('tem-help')
		])
	])
	->addItem([
		(new CLabel(_('Name'), 'tem-name'))->setAsteriskMark(),
		new CFormField(
			(new CTextBox('name', ''))
				->setId('tem-name')
				->setWidth(ZBX_TEXTAREA_STANDARD_WIDTH)
				->setAriaRequired()
		)
	])
	->addItem([
		(new CLabel(_('Key'), 'tem-key'))->setAsteriskMark(),
		new CFormField(
			(new CTextBox('key', ''))
				->setId('tem-key')
				->setWidth(ZBX_TEXTAREA_STANDARD_WIDTH)
				->setAriaRequired()
		)
	])
	// Same ids as the item form, so that the "Telemetry query preview" module (if installed) shows its preview here.
	->addItem([
		(new CLabel(_('Update interval'), 'delay'))->setAsteriskMark()->setId('js-item-delay-label'),
		(new CFormField(
			(new CTextBox('delay', $data['defaults']['delay']))->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
		))->setId('js-item-delay-field')
	])
	->addItem([
		(new CLabel(_('Time shift'), 'time_shift'))->setAsteriskMark()->setId('js-item-time-shift-label'),
		(new CFormField(
			(new CTextBox('time_shift', $data['defaults']['time_shift']))->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
		))->setId('js-item-time-shift-field')
	])
	->addItem([
		(new CLabel(_('Lookback limit'), 'lookback_limit'))->setAsteriskMark()->setId('js-item-lookback-limit-label'),
		(new CFormField(
			(new CTextBox('lookback_limit', $data['defaults']['lookback_limit']))->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
		))->setId('js-item-lookback-limit-field')
	])
	->addItem([
		(new CLabel(_('Granularity'), 'granularity'))->setAsteriskMark()->setId('js-item-granularity-label'),
		(new CFormField(
			(new CTextBox('granularity', $data['defaults']['granularity']))->setWidth(ZBX_TEXTAREA_SMALL_WIDTH)
		))->setId('js-item-granularity-field')
	])
	->addItem([
		new CLabel(_('Create trigger'), 'tem-create-trigger'),
		new CFormField([
			(new CCheckBox('create_trigger'))->setId('tem-create-trigger')->setChecked(true),
			(new CDiv([
				(new CSpan(_('Problem when the count in the last')))->addClass('tem-inline-text'),
				(new CTextBox('trigger_period', $data['defaults']['trigger_period']))
					->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
					->setAttribute('aria-label', _('Period')),
				(new CSpan(_('is greater than')))->addClass('tem-inline-text'),
				(new CTextBox('trigger_threshold', $data['defaults']['trigger_threshold']))
					->setWidth(ZBX_TEXTAREA_TINY_WIDTH)
					->setAttribute('aria-label', _('Threshold')),
				(new CSpan(_('Severity')))->addClass('tem-inline-text'),
				$severity_select
			]))->addClass('tem-trigger-fields')
		])
	])
	->addItem([
		new CLabel(_('Result')),
		new CFormField((new CDiv())->addClass('tem-summary'))
	]);

$form->addItem($grid);

$js_data = [
	'level_names' => $data['level_names'],
	'count_context' => $data['count_context']
];

$output = [
	'header' => $data['source'] === 'trace' ? _('Monitor trace issues') : _('Monitor log records'),
	'body' => $form->toString(),
	'buttons' => [
		[
			'title' => _('Create item'),
			'class' => 'js-submit',
			'keepOpen' => true,
			'isSubmit' => true,
			'action' => 'trace_error_item_edit.submit();'
		]
	],
	'script_inline' => getPagePostJs().$this->readJsFile('traceerror.item.edit.js.php')
		.'trace_error_item_edit.init('.json_encode($js_data).');',
	'dialogue_class' => 'modal-popup-generic tem-dialogue'
];

if ($data['user']['debug_mode'] == GROUP_DEBUG_MODE_ENABLED) {
	CProfiler::getInstance()->stop();
	$output['debug'] = CProfiler::getInstance()->make()->toString();
}

echo json_encode($output);
