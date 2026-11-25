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
	->addItem((new CSubmitButton())->addClass(ZBX_STYLE_FORM_SUBMIT_HIDDEN));

// What to count.
$targets = (new CList())->addClass('tem-targets');

foreach ($data['targets'] as $index => $target) {
	switch ($target['match']) {
		case 'operation':
			$title = [
				(new CSpan($target['service']))->addClass('tem-service'),
				' · ',
				(new CSpan($target['operation']))->addClass('tem-operation')
			];
			$hint = _('error spans of this operation');
			break;

		case 'service':
			$title = [_('All operations of'), ' ', (new CSpan($target['service']))->addClass('tem-service')];
			$hint = _('error spans of any operation of this service');
			break;

		default:
			$title = _('All services');
			$hint = _('error spans of any service');
	}

	$value = json_encode([
		'match' => $target['match'],
		'service' => $target['service'],
		'operation' => $target['operation'],
		'message' => $target['messages'][0] ?? ''
	]);

	$targets->addItem(
		(new CLabel([
			(new CInput('radio', 'target', $value))
				->setId('tem-target-'.$index)
				->setAttribute('checked', $index == 0 ? 'checked' : null),
			(new CDiv([
				(new CDiv([
					(new CSpan($title))->addClass('tem-target-title'),
					$target['count'] > 0
						? (new CSpan(_n('%1$s error in this trace', '%1$s errors in this trace', $target['count'])))
							->addClass('tem-badge')
						: null
				]))->addClass('tem-target-head'),
				(new CDiv($hint))->addClass(ZBX_STYLE_GREY),
				$target['messages']
					? (new CDiv(implode(' · ', $target['messages'])))
						->addClass('tem-message')
						->setTitle(implode("\n", $target['messages']))
					: null
			]))->addClass('tem-target-body')
		], 'tem-target-'.$index))->addClass('tem-target')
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

$grid = (new CFormGrid())
	->addItem([
		new CLabel(_('Count errors of')),
		new CFormField([
			$targets,
			(new CLabel([
				(new CCheckBox('match_message'))->setId('tem-match-message'),
				' ',
				_('Only spans with the same status message'),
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
				(new CSpan(_('Problem when the number of error spans in the last')))->addClass('tem-inline-text'),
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

$output = [
	'header' => $data['error_count'] > 0
		? _n('Monitor %1$s error of this trace', 'Monitor %1$s errors of this trace', $data['error_count'])
		: _('Monitor errors of this trace'),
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
	'script_inline' => getPagePostJs().$this->readJsFile('traceerror.item.edit.js.php'),
	'dialogue_class' => 'modal-popup-generic tem-dialogue'
];

if ($data['user']['debug_mode'] == GROUP_DEBUG_MODE_ENABLED) {
	CProfiler::getInstance()->stop();
	$output['debug'] = CProfiler::getInstance()->make()->toString();
}

echo json_encode($output);
