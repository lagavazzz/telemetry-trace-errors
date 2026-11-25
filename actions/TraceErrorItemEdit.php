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
	CRoleHelper,
	Throwable;

/**
 * Popup: preconfigured telemetry query item for the errors of a trace.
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

	protected function init(): void {
		$this->disableCsrfValidation();
	}

	protected function checkInput(): bool {
		$fields = [
			'traceid' =>	'required|string|not_empty',
			'timestamp' =>	'required|ge 0'
		];

		$ret = $this->validateInput($fields);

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
		return $this->checkAccess(CRoleHelper::UI_APM_TRACES)
			&& $this->checkAccess(CRoleHelper::UI_CONFIGURATION_HOSTS);
	}

	protected function doAction(): void {
		$traceid = $this->getInput('traceid');
		$timestamp = (int) $this->getInput('timestamp');

		$spans = [];

		try {
			$spans = API::ApmSpan()->get([
				'output' => ['spanid', 'parent_spanid', 'service_name', 'span_name', 'resource_attributes',
					'status_code', 'status_message'
				],
				'time_from' => $timestamp - APM_TRACE_MAX_DURATION,
				'time_till' => $timestamp + APM_TRACE_MAX_DURATION,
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

			$this->setResponse(new CControllerResponseData(['main_block' => json_encode([
				'error' => [
					'title' => _('Cannot load trace'),
					'messages' => array_column(get_and_clear_messages(), 'message')
				]
			])]));

			return;
		}

		$spanids = array_flip(array_column($spans, 'spanid'));
		$root = null;
		$targets = [];
		$host_names = [];
		$services = [];

		foreach ($spans as $span) {
			$services[$span['service_name']] = true;

			if ($root === null && ($span['parent_spanid'] === '' || !array_key_exists($span['parent_spanid'], $spanids))) {
				$root = $span;
			}

			if ($span['status_code'] !== 'Error') {
				continue;
			}

			$key = $span['service_name']."\n".$span['span_name'];

			$targets[$key] ??= [
				'match' => 'operation',
				'service' => $span['service_name'],
				'operation' => $span['span_name'],
				'count' => 0,
				'messages' => []
			];
			$targets[$key]['count']++;

			if ($span['status_message'] !== '' && count($targets[$key]['messages']) < 3
					&& !in_array($span['status_message'], $targets[$key]['messages'], true)) {
				$targets[$key]['messages'][] = $span['status_message'];
			}

			foreach (['host.name', 'service.instance.id'] as $attribute) {
				if (isset($span['resource_attributes'][$attribute]) && $span['resource_attributes'][$attribute] !== '') {
					$host_names[$span['resource_attributes'][$attribute]] = true;
				}
			}
		}

		$targets = array_values($targets);
		$error_count = array_sum(array_column($targets, 'count'));

		// No errors in this trace: offer the entry (root) operation.
		if (!$targets && $root !== null) {
			$targets[] = [
				'match' => 'operation',
				'service' => $root['service_name'],
				'operation' => $root['span_name'],
				'count' => 0,
				'messages' => []
			];
		}

		// Service level and "any service" options.
		foreach (array_unique(array_column($targets, 'service')) as $service) {
			$targets[] = [
				'match' => 'service',
				'service' => $service,
				'operation' => '',
				'count' => array_sum(array_map(
					static fn(array $t): int => $t['service'] === $service && $t['match'] === 'operation'
						? $t['count']
						: 0,
					$targets
				)),
				'messages' => []
			];
		}

		$targets[] = [
			'match' => 'all',
			'service' => '',
			'operation' => '',
			'count' => $error_count,
			'messages' => []
		];

		$first_target = $targets[0];

		if ($root !== null) {
			foreach ($root['resource_attributes'] ?? [] as $attribute => $value) {
				if ($attribute === 'host.name' && $value !== '') {
					$host_names[$value] = true;
				}
			}
		}

		$data = [
			'traceid' => $traceid,
			'error_count' => $error_count,
			'targets' => $targets,
			'host' => $this->suggestHost(array_keys($host_names), $first_target['service']),
			'defaults' => self::DEFAULTS,
			'severities' => array_map(
				static fn(int $severity): string => \CSeverityHelper::getName($severity),
				array_combine(range(TRIGGER_SEVERITY_NOT_CLASSIFIED, TRIGGER_SEVERITY_COUNT - 1),
					range(TRIGGER_SEVERITY_NOT_CLASSIFIED, TRIGGER_SEVERITY_COUNT - 1)
				)
			),
			'user' => ['debug_mode' => $this->getDebugMode()]
		];

		$this->setResponse(new CControllerResponseData($data));
	}

	/**
	 * Suggest a host: one whose technical or visible name equals a resource "host.name" of the error spans or the
	 * service name. Only hosts the user can edit are suggested.
	 */
	private function suggestHost(array $host_names, string $service): ?array {
		$names = array_values(array_unique(array_filter(array_merge($host_names, [$service]))));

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
