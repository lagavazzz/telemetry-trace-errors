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
	CRoleHelper,
	CSeverityHelper,
	Throwable;

/**
 * Popup: preconfigured telemetry query item for the issues of a trace or of a log record.
 *
 * Issues:
 *   errors     - spans with StatusCode = Error (traces);
 *   exceptions - spans with an "exception" span event (traces);
 *   logs       - log records with a chosen OpenTelemetry severity or higher (logs).
 *
 * Sources:
 *   trace - opened from APM > Traces (trace view header): all three issues are offered;
 *   log   - opened from APM > Logs (log details): log records are offered.
 */
class TraceErrorItemEdit extends CController {

	public const DEFAULTS = [
		'delay' => '1m',
		'time_shift' => '1m',
		'lookback_limit' => '10m',
		'granularity' => '1m',
		'trigger_period' => '5m',
		'trigger_threshold' => '0',
		'trigger_priority' => TRIGGER_SEVERITY_AVERAGE
	];

	// Default minimum log severity when nothing more severe is seen.
	public const DEFAULT_LOG_LEVEL = APM_LOG_SEVERITY_WARNING;

	// Frontend CSS classes of the OpenTelemetry severity levels (0 - unspecified, 1..6 - TRACE..FATAL).
	public const LEVEL_CLASSES = [
		APM_LOG_SEVERITY_UNSPECIFIED => 'status-grey',
		APM_LOG_SEVERITY_TRACE => 'status-amp-severity-trace',
		APM_LOG_SEVERITY_DEBUG => 'status-amp-severity-debug',
		APM_LOG_SEVERITY_INFO => 'status-amp-severity-info',
		APM_LOG_SEVERITY_WARNING => 'status-amp-severity-warn',
		APM_LOG_SEVERITY_ERROR => 'status-amp-severity-error',
		APM_LOG_SEVERITY_FATAL => 'status-amp-severity-fatal'
	];

	private const MAX_MESSAGES = 3;
	private const MAX_LOG_RECORDS = 5000;
	private const MAX_SEVERITY_TEXTS = 3;
	private const LOG_SOURCE_PERIOD = SEC_PER_HOUR;

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'source' =>				'in trace,log',
			'traceid' =>			'string',
			'timestamp' =>			'ge 0',
			'service' =>			'string',
			'severity_number' =>	'int32|ge 0|le 24',
			'severity_text' =>		'string',
			'body' =>				'string',
			'host_name' =>			'string'
		];

		$ret = $this->validateInput($fields);

		if ($ret) {
			if ($this->getInput('source', 'trace') === 'trace') {
				if ($this->getInput('traceid', '') === '' || !$this->hasInput('timestamp')) {
					error(_s('Incorrect value for field "%1$s": %2$s.', 'traceid', _('cannot be empty')));
					$ret = false;
				}
			}
			elseif ($this->getInput('service', '') === '') {
				error(_s('Incorrect value for field "%1$s": %2$s.', _('Service name'), _('cannot be empty')));
				$ret = false;
			}
		}

		if (!$ret) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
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

	protected function doAction(): void {
		$source = $this->getInput('source', 'trace');

		$result = $source === 'trace' ? $this->collectFromTrace() : $this->collectFromLogRecord();

		if ($result === null) {
			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot load trace'),
					'messages' => array_column(get_and_clear_messages(), 'message')
				]
			])]));

			return;
		}

		$severity_options = [];

		foreach (range(APM_LOG_SEVERITY_TRACE, APM_LOG_SEVERITY_FATAL) as $level) {
			$severity_options[(string) $level] = CApmLogHelper::getName($level);
		}

		// Records without a severity number can only be matched by their severity text.
		foreach ($result['severity_texts'] as $text) {
			$severity_options['text:'.$text] = '"'.$text.'"';
		}

		$level_names = [];

		foreach (range(APM_LOG_SEVERITY_UNSPECIFIED, APM_LOG_SEVERITY_FATAL) as $level) {
			$level_names[$level] = CApmLogHelper::getName($level);
		}

		$data = [
			'source' => $source,
			'traceid' => $this->getInput('traceid', ''),
			'issue' => $result['issue'],
			'issue_counts' => $result['issue_counts'],
			'targets' => $result['targets'],
			'count_context' => $source === 'trace' ? _('in this trace') : _('in the last hour'),
			'log_severity' => $result['log_severity'],
			'severity_options' => $severity_options,
			'level_names' => $level_names,
			'level_classes' => self::LEVEL_CLASSES,
			'host' => $this->suggestHost($result['host_names'], $result['service']),
			'defaults' => self::DEFAULTS,
			'severities' => array_map(
				static fn(int $severity): string => CSeverityHelper::getName($severity),
				array_combine(range(TRIGGER_SEVERITY_NOT_CLASSIFIED, TRIGGER_SEVERITY_COUNT - 1),
					range(TRIGGER_SEVERITY_NOT_CLASSIFIED, TRIGGER_SEVERITY_COUNT - 1)
				)
			),
			'user' => ['debug_mode' => $this->getDebugMode()]
		];

		$this->setResponse(new CControllerResponseData($data));
	}

	/**
	 * Collect span errors, span exceptions and log records of a trace.
	 */
	private function collectFromTrace(): ?array {
		$traceid = $this->getInput('traceid');
		$timestamp = (int) $this->getInput('timestamp');
		$time_from = max(0, $timestamp - APM_TRACE_MAX_DURATION);
		$time_till = $timestamp + APM_TRACE_MAX_DURATION;

		try {
			$spans = API::ApmSpan()->get([
				'output' => ['spanid', 'parent_spanid', 'service_name', 'span_name', 'resource_attributes',
					'status_code', 'status_message', 'events'
				],
				'time_from' => $time_from,
				'time_till' => $time_till,
				'traceids' => [$traceid],
				'sortfield' => 'timestamp',
				'sortorder' => ZBX_SORT_UP
			]);
		}
		catch (Throwable $e) {
			$spans = false;
		}

		if (!$spans) {
			error(_('Trace not found.'));

			return null;
		}

		// Log records correlated with the trace (same TraceId). Optional: without them only span issues are offered.
		try {
			$logs = API::ApmLog()->get([
				'output' => ['service_name', 'severity_number', 'severity_text', 'body', 'resource_attributes'],
				'time_from' => $time_from,
				'time_till' => $time_till,
				'traceids' => [$traceid],
				'sortfield' => 'timestamp',
				'sortorder' => ZBX_SORT_UP,
				'limit' => self::MAX_LOG_RECORDS
			]) ?: [];
		}
		catch (Throwable $e) {
			$logs = [];
		}

		$spanids = array_flip(array_column($spans, 'spanid'));
		$root = null;
		$services = [];
		$host_names = [];
		$errors = [];
		$exceptions = [];

		foreach ($spans as $span) {
			$services[$span['service_name']] = true;

			if ($root === null
					&& ($span['parent_spanid'] === '' || !array_key_exists($span['parent_spanid'], $spanids))) {
				$root = $span;
			}

			$has_issue = false;

			if ($span['status_code'] === 'Error') {
				self::addOperationIssue($errors, 'errors', $span, (string) $span['status_message']);
				$has_issue = true;
			}

			$exception_types = [];

			foreach ($span['events'] ?? [] as $event) {
				if (($event['name'] ?? '') === 'exception') {
					$exception_types[] = (string) ($event['attributes']['exception.type'] ?? '');
				}
			}

			if ($exception_types) {
				self::addOperationIssue($exceptions, 'exceptions', $span, $exception_types[0]);

				foreach (array_slice($exception_types, 1) as $type) {
					self::addMessage($exceptions[$span['service_name']."\n".$span['span_name']]['messages'], $type);
				}

				$has_issue = true;
			}

			if ($has_issue) {
				self::collectHostNames($host_names, $span['resource_attributes'] ?? []);
			}
		}

		if ($root !== null) {
			self::collectHostNames($host_names, $root['resource_attributes'] ?? [], ['host.name']);
		}

		$error_count = array_sum(array_column($errors, 'count'));
		$exception_count = array_sum(array_column($exceptions, 'count'));

		$targets = array_merge(
			self::expandOperationTargets('errors', array_values($errors), $root),
			self::expandOperationTargets('exceptions', array_values($exceptions), $root)
		);

		// Log records: one card per service of the trace (also without records) and one for all services.
		$log_services = array_fill_keys(array_keys($services), self::emptyLogTarget('service'));
		$log_all = self::emptyLogTarget('all');
		$severity_texts = [];
		$max_level = APM_LOG_SEVERITY_UNSPECIFIED;

		foreach ($logs as $log) {
			$service = (string) $log['service_name'];
			$level = self::getLevel((int) $log['severity_number']);
			$text = trim((string) $log['severity_text']);
			$body = (string) $log['body'];

			$log_services[$service] ??= self::emptyLogTarget('service');

			self::addLogRecord($log_services[$service], $level, $text, $body);
			self::addLogRecord($log_all, $level, $text, $body);

			if ($level == APM_LOG_SEVERITY_UNSPECIFIED && $text !== '' && count($severity_texts) < self::MAX_SEVERITY_TEXTS
					&& !in_array($text, $severity_texts, true)) {
				$severity_texts[] = $text;
			}

			$max_level = max($max_level, $level);

			if ($level >= APM_LOG_SEVERITY_WARNING) {
				self::collectHostNames($host_names, $log['resource_attributes'] ?? []);
			}
		}

		// Services with the most severe records first.
		uasort($log_services, static fn(array $a, array $b): int =>
			[self::maxLevel($b), $b['count']] <=> [self::maxLevel($a), $a['count']]
		);

		foreach ($log_services as $service => $target) {
			$target['service'] = (string) $service;
			$targets[] = $target;
		}

		$targets[] = $log_all;

		$log_issue_count = array_sum(array_filter($log_all['levels'],
			static fn(int $level): bool => $level >= APM_LOG_SEVERITY_WARNING, ARRAY_FILTER_USE_KEY
		));

		if ($error_count > 0) {
			$issue = 'errors';
		}
		elseif ($log_issue_count > 0) {
			$issue = 'logs';
		}
		elseif ($exception_count > 0) {
			$issue = 'exceptions';
		}
		else {
			$issue = 'errors';
		}

		$first_service = '';

		foreach ($targets as $target) {
			if ($target['issue'] === $issue && $target['service'] !== '') {
				$first_service = $target['service'];
				break;
			}
		}

		return [
			'issue' => $issue,
			'issue_counts' => [
				'errors' => $error_count,
				'exceptions' => $exception_count,
				'logs' => $log_all['count']
			],
			'targets' => $targets,
			'log_severity' => (string) max(self::DEFAULT_LOG_LEVEL, $max_level),
			'severity_texts' => $severity_texts,
			'host_names' => array_keys($host_names),
			'service' => $first_service
		];
	}

	/**
	 * Collect the log record opened in APM > Logs, with the number of records per severity level of its service
	 * and of all services in the last hour.
	 */
	private function collectFromLogRecord(): array {
		$service = $this->getInput('service');
		$severity_text = trim($this->getInput('severity_text', ''));
		$body = mb_substr($this->getInput('body', ''), 0, 1000);
		$level = self::getLevel((int) $this->getInput('severity_number', 0));

		$service_target = self::emptyLogTarget('service');
		$service_target['service'] = $service;

		$targets = [$service_target, self::emptyLogTarget('all')];

		$time_till = time() + 1;
		$time_from = $time_till - self::LOG_SOURCE_PERIOD;

		foreach ($targets as &$target) {
			foreach (range(APM_LOG_SEVERITY_TRACE, APM_LOG_SEVERITY_FATAL) as $count_level) {
				try {
					$count = (int) API::ApmLog()->get([
						'countOutput' => true,
						'time_from' => $time_from,
						'time_till' => $time_till,
						'severity_numbers' => range($count_level * 4 - 3, $count_level * 4),
						'filter' => $target['scope'] === 'service' ? ['service_name' => $service] : null
					]);
				}
				catch (Throwable $e) {
					$count = 0;
				}

				if ($count > 0) {
					$target['levels'][$count_level] = $count;
					$target['count'] += $count;
				}
			}

			if ($body !== '') {
				$target['level_messages'][$level] = $body;
			}
		}
		unset($target);

		$host_name = $this->getInput('host_name', '');
		$use_text = $level == APM_LOG_SEVERITY_UNSPECIFIED && $severity_text !== '';

		return [
			'issue' => 'logs',
			'issue_counts' => ['errors' => 0, 'exceptions' => 0, 'logs' => $targets[0]['count']],
			'targets' => $targets,
			'log_severity' => $use_text
				? 'text:'.$severity_text
				: (string) ($level == APM_LOG_SEVERITY_UNSPECIFIED ? self::DEFAULT_LOG_LEVEL : $level),
			'severity_texts' => $use_text ? [$severity_text] : [],
			'host_names' => $host_name !== '' ? [$host_name] : [],
			'service' => $service
		];
	}

	/**
	 * Map an OpenTelemetry severity number (1..24) to a severity level (1 - TRACE .. 6 - FATAL), 0 - unspecified.
	 */
	public static function getLevel(int $severity_number): int {
		if ($severity_number < 1) {
			return APM_LOG_SEVERITY_UNSPECIFIED;
		}

		return min(APM_LOG_SEVERITY_FATAL, intdiv($severity_number - 1, 4) + 1);
	}

	private static function emptyLogTarget(string $scope): array {
		return [
			'issue' => 'logs',
			'scope' => $scope,
			'service' => '',
			'operation' => '',
			'count' => 0,
			'levels' => [],
			'texts' => [],
			'level_messages' => [],
			'messages' => []
		];
	}

	private static function addLogRecord(array &$target, int $level, string $text, string $body): void {
		$target['count']++;
		$target['levels'][$level] = ($target['levels'][$level] ?? 0) + 1;

		if ($level == APM_LOG_SEVERITY_UNSPECIFIED && $text !== '') {
			$target['texts'][$text] = ($target['texts'][$text] ?? 0) + 1;
		}

		if ($body !== '' && !array_key_exists($level, $target['level_messages'])) {
			$target['level_messages'][$level] = mb_substr($body, 0, 1000);
		}
	}

	private static function maxLevel(array $target): int {
		return $target['levels'] ? max(array_keys($target['levels'])) : -1;
	}

	private static function addOperationIssue(array &$targets, string $issue, array $span, string $message): void {
		$key = $span['service_name']."\n".$span['span_name'];

		$targets[$key] ??= [
			'issue' => $issue,
			'scope' => 'operation',
			'service' => $span['service_name'],
			'operation' => $span['span_name'],
			'count' => 0,
			'messages' => []
		];
		$targets[$key]['count']++;

		self::addMessage($targets[$key]['messages'], $message);
	}

	private static function addMessage(array &$messages, string $message): void {
		if ($message !== '' && count($messages) < self::MAX_MESSAGES && !in_array($message, $messages, true)) {
			$messages[] = $message;
		}
	}

	/**
	 * Add the service level and "all services" targets to the operation targets of an issue. Without operation
	 * targets the entry (root) operation of the trace is offered.
	 */
	private static function expandOperationTargets(string $issue, array $targets, ?array $root): array {
		$total = array_sum(array_column($targets, 'count'));

		if (!$targets && $root !== null) {
			$targets[] = [
				'issue' => $issue,
				'scope' => 'operation',
				'service' => $root['service_name'],
				'operation' => $root['span_name'],
				'count' => 0,
				'messages' => []
			];
		}

		foreach (array_unique(array_column($targets, 'service')) as $service) {
			$targets[] = [
				'issue' => $issue,
				'scope' => 'service',
				'service' => $service,
				'operation' => '',
				'count' => array_sum(array_map(
					static fn(array $t): int => $t['service'] === $service && $t['scope'] === 'operation'
						? $t['count']
						: 0,
					$targets
				)),
				'messages' => []
			];
		}

		$targets[] = [
			'issue' => $issue,
			'scope' => 'all',
			'service' => '',
			'operation' => '',
			'count' => $total,
			'messages' => []
		];

		return $targets;
	}

	private static function collectHostNames(array &$host_names, array $attributes,
			array $keys = ['host.name', 'service.instance.id']): void {
		foreach ($keys as $key) {
			if (isset($attributes[$key]) && $attributes[$key] !== '') {
				$host_names[$attributes[$key]] = true;
			}
		}
	}

	/**
	 * Suggest a host: one whose technical or visible name equals a resource "host.name" of the issues or the
	 * service name. Only hosts the user can edit are suggested.
	 */
	private function suggestHost(array $host_names, string $service): ?array {
		$names = array_values(array_unique(array_filter(array_merge($host_names, [$service]), 'strlen')));

		if (!$names) {
			return null;
		}

		foreach (['host', 'name'] as $field) {
			$hosts = API::Host()->get([
				'output' => ['hostid', 'name'],
				'filter' => [$field => $names],
				'editable' => true,
				'limit' => 1
			]);

			if ($hosts) {
				return ['id' => $hosts[0]['hostid'], 'name' => $hosts[0]['name']];
			}
		}

		return null;
	}
}
