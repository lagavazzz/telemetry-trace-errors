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
*/

namespace Modules\TraceErrorMonitor\Actions;

use API,
	CController,
	CControllerResponseData,
	CItemTypeTelemetryQuery,
	CRoleHelper,
	DBException,
	Exception;

/**
 * Creates the telemetry query item (and optionally a trigger) configured in the popup.
 */
class TraceErrorItemCreate extends CController {

	private const AGGREGATE_ALIAS = 'errors';

	protected function checkInput(): bool {
		$fields = [
			'traceid' =>			'string',
			'target' =>				'required|string|not_empty',
			'match_message' =>		'in 1',
			'hostid' =>				'required|db hosts.hostid',
			'name' =>				'required|string|not_empty',
			'key' =>				'required|string|not_empty',
			'delay' =>				'required|string|not_empty',
			'time_shift' =>			'required|string|not_empty',
			'lookback_limit' =>		'required|string|not_empty',
			'granularity' =>		'required|string|not_empty',
			'create_trigger' =>		'in 1',
			'trigger_period' =>		'string',
			'trigger_threshold' =>	'string',
			'trigger_priority' =>	'in '.implode(',', range(TRIGGER_SEVERITY_NOT_CLASSIFIED, TRIGGER_SEVERITY_COUNT - 1))
		];

		$ret = $this->validateInput($fields);

		if ($ret) {
			$target = json_decode($this->getInput('target'), true);

			if (!is_array($target) || !in_array($target['match'] ?? null, ['operation', 'service', 'all'], true)
					|| !is_string($target['service'] ?? null) || !is_string($target['operation'] ?? null)
					|| !is_string($target['message'] ?? null)
					|| ($target['match'] !== 'all' && $target['service'] === '')
					|| ($target['match'] === 'operation' && $target['operation'] === '')) {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Count errors of'), _('invalid value')));
				$ret = false;
			}
		}

		if ($ret && $this->hasInput('create_trigger')) {
			if (!preg_match('/^\d+[smhdw]?$/', $this->getInput('trigger_period', ''))) {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Period'), _('a time unit is expected')));
				$ret = false;
			}

			if (!preg_match('/^\d+$/', $this->getInput('trigger_threshold', ''))) {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Threshold'), _('an integer is expected')));
				$ret = false;
			}
		}

		if (!$ret) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot add item'),
					'messages' => array_column(get_and_clear_messages(), 'message')
				]
			])]));
		}

		return $ret;
	}

	protected function checkPermissions(): bool {
		return $this->checkAccess(CRoleHelper::UI_APM_TRACES)
			&& $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	protected function doAction(): void {
		$target = json_decode($this->getInput('target'), true);
		$hostid = $this->getInput('hostid');

		$conditions = [
			['column' => 'StatusCode', 'operator' => CONDITION_OPERATOR_EQUAL, 'value' => 'Error']
		];

		if ($target['match'] !== 'all') {
			$conditions[] = ['column' => 'ServiceName', 'operator' => CONDITION_OPERATOR_EQUAL,
				'value' => $target['service']
			];
		}

		if ($target['match'] === 'operation') {
			$conditions[] = ['column' => 'SpanName', 'operator' => CONDITION_OPERATOR_EQUAL,
				'value' => $target['operation']
			];

			if ($this->hasInput('match_message') && $target['message'] !== '') {
				$conditions[] = ['column' => 'StatusMessage', 'operator' => CONDITION_OPERATOR_EQUAL,
					'value' => mb_substr($target['message'], 0, 255)
				];
			}
		}

		$tags = [['tag' => 'component', 'value' => 'apm']];

		if ($target['service'] !== '') {
			$tags[] = ['tag' => 'service', 'value' => $target['service']];
		}

		$item = [
			'hostid' => $hostid,
			'name' => $this->getInput('name'),
			'key_' => $this->getInput('key'),
			'type' => ITEM_TYPE_TELEMETRY_QUERY,
			'value_type' => ITEM_VALUE_TYPE_UINT64,
			'delay' => $this->getInput('delay'),
			'time_shift' => $this->getInput('time_shift'),
			'lookback_limit' => $this->getInput('lookback_limit'),
			'granularity' => $this->getInput('granularity'),
			'query' => [
				'signal_type' => CItemTypeTelemetryQuery::SIGNAL_TYPE_TRACES,
				'columns' => [],
				'aggregated_columns' => [
					['function' => AGGREGATE_COUNT, 'alias' => self::AGGREGATE_ALIAS]
				],
				'filter' => [
					'evaltype' => CONDITION_EVAL_TYPE_AND_OR,
					'conditions' => $conditions
				]
			],
			'preprocessing' => [[
				'type' => ZBX_PREPROC_JSONPATH,
				'params' => '$[*].'.self::AGGREGATE_ALIAS.'.sum()',
				'error_handler' => ZBX_PREPROC_FAIL_SET_VALUE,
				'error_handler_params' => '0'
			]],
			'tags' => $tags,
			'description' => _s('Number of error spans (StatusCode = Error) per run. Created from trace %1$s.',
				$this->getInput('traceid', '')
			)
		];

		try {
			DBstart();

			$result = API::Item()->create([$item]);

			if (!$result) {
				throw new Exception();
			}

			$itemid = $result['itemids'][0];
			$triggerid = null;

			if ($this->hasInput('create_trigger')) {
				$hosts = API::Host()->get([
					'output' => ['host'],
					'hostids' => [$hostid]
				]);

				if (!$hosts) {
					throw new Exception();
				}

				$item_ref = '/'.$hosts[0]['host'].'/'.$this->getInput('key');
				$period = $this->getInput('trigger_period');
				$threshold = $this->getInput('trigger_threshold');

				$trigger_name = $target['match'] === 'all'
					? _('Errors in traces')
					: ($target['match'] === 'service'
						? _s('Errors in %1$s', $target['service'])
						: _s('Errors in %1$s %2$s', $target['service'], $target['operation'])
					);

				$result = API::Trigger()->create([[
					'description' => mb_substr($trigger_name, 0, 255),
					'expression' => 'sum('.$item_ref.','.$period.')>'.$threshold,
					'priority' => $this->getInput('trigger_priority', TRIGGER_SEVERITY_AVERAGE),
					'opdata' => _('Error spans').': {ITEM.LASTVALUE1}',
					'comments' => _s('More than %1$s error spans in the last %2$s.', $threshold, $period),
					'tags' => $tags
				]]);

				if (!$result) {
					throw new Exception();
				}

				$triggerid = $result['triggerids'][0];
			}

			DBend(true);
		}
		catch (Exception $e) {
			DBend(false);

			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot add item'),
					'messages' => array_column(get_and_clear_messages(), 'message')
				]
			])]));

			return;
		}

		$messages = [_s('Item "%1$s" added.', $this->getInput('name'))];

		if ($triggerid !== null) {
			$messages[] = _('Trigger added.');
		}

		$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
			'success' => [
				'title' => $triggerid !== null ? _('Item and trigger added') : _('Item added'),
				'messages' => $messages
			],
			'itemid' => $itemid,
			'hostid' => $hostid,
			'triggerid' => $triggerid
		])]));
	}
}
