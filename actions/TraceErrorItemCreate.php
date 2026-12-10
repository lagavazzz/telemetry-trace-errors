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
	CApmLogHelper,
	CController,
	CControllerResponseData,
	CItemTypeTelemetryQuery,
	CRoleHelper,
	Exception;

/**
 * Creates the telemetry query item (and optionally a trigger) configured in the popup.
 */
class TraceErrorItemCreate extends CController {

	private const ISSUES = ['errors', 'exceptions', 'logs'];
	private const SCOPES = ['operation', 'service', 'all'];

	// Maximum length of a telemetry query condition value.
	private const CONDITION_VALUE_LENGTH = 255;

	protected function checkInput(): bool {
		$fields = [
			'traceid' =>			'string',
			'target' =>				'required|string|not_empty',
			'match_message' =>		'in 1',
			'message' =>			'string',
			'log_severity' =>		'string',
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

			if (!is_array($target) || !in_array($target['issue'] ?? null, self::ISSUES, true)
					|| !in_array($target['scope'] ?? null, self::SCOPES, true)
					|| !is_string($target['service'] ?? null) || !is_string($target['operation'] ?? null)
					|| ($target['scope'] !== 'all' && $target['service'] === '')
					|| ($target['scope'] === 'operation' && $target['operation'] === '')
					|| ($target['issue'] === 'logs' && $target['scope'] === 'operation')) {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Scope'), _('invalid value')));
				$ret = false;
			}
			elseif ($target['issue'] === 'logs' && self::parseLogSeverity($this->getInput('log_severity', '')) === null) {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Severity'), _('invalid value')));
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
		return ($this->checkAccess(CRoleHelper::UI_APM_TRACES) || $this->checkAccess(CRoleHelper::UI_APM_LOGS))
			&& $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	/**
	 * Parse the "log_severity" field: "1".."6" - severity level and higher, "text:<text>" - exact severity text.
	 *
	 * @return array|null  ['level' => int] or ['text' => string], null if invalid
	 */
	private static function parseLogSeverity(string $value): ?array {
		if (preg_match('/^[1-6]$/', $value)) {
			return ['level' => (int) $value];
		}

		if (str_starts_with($value, 'text:') && trim(substr($value, 5)) !== '') {
			return ['text' => mb_substr(trim(substr($value, 5)), 0, self::CONDITION_VALUE_LENGTH)];
		}

		return null;
	}

	protected function doAction(): void {
		$target = json_decode($this->getInput('target'), true);
		$hostid = $this->getInput('hostid');
		$issue = $target['issue'];
		$message = $this->hasInput('match_message') ? trim($this->getInput('message', '')) : '';
		$severity = $issue === 'logs' ? self::parseLogSeverity($this->getInput('log_severity')) : null;

		[$signal_type, $alias, $conditions, $description, $value_label] = match ($issue) {
			'errors' => $this->getSpanErrorQuery($target, $message),
			'exceptions' => $this->getSpanExceptionQuery($target, $message),
			'logs' => $this->getLogQuery($target, $severity, $message)
		};

		$tags = [['tag' => 'component', 'value' => 'apm'], ['tag' => 'issue', 'value' => $issue]];

		if ($target['service'] !== '') {
			$tags[] = ['tag' => 'service', 'value' => $target['service']];
		}

		if ($severity !== null) {
			$tags[] = ['tag' => 'severity', 'value' => array_key_exists('level', $severity)
				? mb_strtolower(CApmLogHelper::getName($severity['level']))
				: mb_substr($severity['text'], 0, 255)
			];
		}

		$traceid = $this->getInput('traceid', '');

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
				'signal_type' => $signal_type,
				'columns' => [],
				'aggregated_columns' => [
					['function' => AGGREGATE_COUNT, 'alias' => $alias]
				],
				'filter' => [
					'evaltype' => CONDITION_EVAL_TYPE_AND_OR,
					'conditions' => $conditions
				]
			],
			'preprocessing' => [[
				'type' => ZBX_PREPROC_JSONPATH,
				'params' => '$[*].'.$alias.'.sum()',
				'error_handler' => ZBX_PREPROC_FAIL_SET_VALUE,
				'error_handler_params' => '0'
			]],
			'tags' => $tags,
			'description' => $traceid !== ''
				? _s('%1$s per run. Created from trace %2$s.', $description, $traceid)
				: _s('%1$s per run. Created from APM log records.', $description)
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

				$result = API::Trigger()->create([[
					'description' => mb_substr($this->getTriggerName($target, $severity), 0, 255),
					'expression' => 'sum('.$item_ref.','.$period.')>'.$threshold,
					'priority' => $this->getInput('trigger_priority', TRIGGER_SEVERITY_AVERAGE),
					'opdata' => $value_label.': {ITEM.LASTVALUE1}',
					'comments' => _s('More than %1$s (%2$s) in the last %3$s.', $threshold, mb_strtolower($value_label),
						$period
					),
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

	private static function addScopeConditions(array &$conditions, array $target): void {
		if ($target['scope'] !== 'all') {
			$conditions[] = self::condition('ServiceName', CONDITION_OPERATOR_EQUAL, $target['service']);
		}

		if ($target['scope'] === 'operation') {
			$conditions[] = self::condition('SpanName', CONDITION_OPERATOR_EQUAL, $target['operation']);
		}
	}

	private static function condition(string $column, int $operator, string $value, string $attribute_key = ''): array {
		$condition = [
			'column' => $column,
			'operator' => $operator,
			'value' => mb_substr($value, 0, self::CONDITION_VALUE_LENGTH)
		];

		if ($attribute_key !== '') {
			$condition['attribute_key'] = $attribute_key;
		}

		return $condition;
	}

	/**
	 * Condition matching a text: equal when it fits into a condition value, otherwise "contains" its beginning.
	 */
	private static function textCondition(string $column, string $text): array {
		return mb_strlen($text) <= self::CONDITION_VALUE_LENGTH
			? self::condition($column, CONDITION_OPERATOR_EQUAL, $text)
			: self::condition($column, CONDITION_OPERATOR_LIKE, mb_substr($text, 0, self::CONDITION_VALUE_LENGTH));
	}

	private function getSpanErrorQuery(array $target, string $message): array {
		$conditions = [self::condition('StatusCode', CONDITION_OPERATOR_EQUAL, 'Error')];
		self::addScopeConditions($conditions, $target);

		if ($target['scope'] === 'operation' && $message !== '') {
			$conditions[] = self::textCondition('StatusMessage', $message);
		}

		return [CItemTypeTelemetryQuery::SIGNAL_TYPE_TRACES, 'errors', $conditions,
			_('Number of error spans (StatusCode = Error)'), _('Error spans')
		];
	}

	private function getSpanExceptionQuery(array $target, string $message): array {
		$conditions = [self::condition('Events.Name', CONDITION_OPERATOR_EQUAL, 'exception')];
		self::addScopeConditions($conditions, $target);

		if ($message !== '') {
			$conditions[] = self::condition('Events.Attributes', CONDITION_OPERATOR_EQUAL, $message,
				'exception.type'
			);
		}

		return [CItemTypeTelemetryQuery::SIGNAL_TYPE_TRACES, 'exceptions', $conditions,
			_('Number of spans with an exception event (Events.Name = exception)'), _('Exception spans')
		];
	}

	private function getLogQuery(array $target, array $severity, string $message): array {
		if (array_key_exists('level', $severity)) {
			// OpenTelemetry severity numbers: level L covers 4L-3 .. 4L, so "L and higher" is >= 4L-3.
			$conditions = [self::condition('SeverityNumber', CONDITION_OPERATOR_MORE_EQUAL,
				(string) ($severity['level'] * 4 - 3)
			)];
			$description = _s('Number of log records with severity %1$s or higher (SeverityNumber >= %2$s)',
				CApmLogHelper::getName($severity['level']), $severity['level'] * 4 - 3
			);
		}
		else {
			$conditions = [self::condition('SeverityText', CONDITION_OPERATOR_EQUAL, $severity['text'])];
			$description = _s('Number of log records with severity text "%1$s"', $severity['text']);
		}

		self::addScopeConditions($conditions, $target);

		if ($message !== '') {
			$conditions[] = self::textCondition('Body', $message);
		}

		return [CItemTypeTelemetryQuery::SIGNAL_TYPE_LOGS, 'records', $conditions, $description, _('Log records')];
	}

	private function getTriggerName(array $target, ?array $severity): string {
		$where = match ($target['scope']) {
			'operation' => $target['service'].' '.$target['operation'],
			'service' => $target['service'],
			default => null
		};

		switch ($target['issue']) {
			case 'errors':
				return $where !== null ? _s('Errors in %1$s', $where) : _('Errors in traces');

			case 'exceptions':
				return $where !== null ? _s('Exceptions in %1$s', $where) : _('Exceptions in traces');

			default:
				$what = array_key_exists('level', $severity)
					? _s('%1$s or higher log records', CApmLogHelper::getName($severity['level']))
					: _s('"%1$s" log records', $severity['text']);

				return $where !== null ? _s('%1$s in %2$s', $what, $where) : _s('%1$s in all services', $what);
		}
	}
}
