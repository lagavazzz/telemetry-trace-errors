# Trace error monitor for Zabbix

A Zabbix frontend module that turns an issue you are looking at in **APM → Traces** or **APM → Logs** into
monitoring with one click. It adds a **Monitor** link button (bell icon, standard Zabbix `btn-link` style):

- in the **trace view header**, next to *Errors: N* – for the span errors, span exceptions and the log records of
  the trace, by severity;
- in the **log details header** of APM → Logs – for log records of the record's service with its severity or higher.

The button opens a form that is already filled in and creates:

- a **telemetry query item** that counts the chosen issue for an operation, a service or all services, and
- optionally a **trigger** that fires when the count in a period exceeds a threshold.

After creating, the new item opens in the standard item form so you can review or adjust it.

## What can be monitored

| Monitor | Counts | Source of the counts shown in the form |
|---|---|---|
| **Span errors** | spans with `StatusCode = Error` | error spans of the trace |
| **Exceptions** | spans with an `exception` span event (`Events.Name = exception`), also when the status is not *Error* | exception events of the trace |
| **Log records** | log records with the chosen OpenTelemetry severity **or higher** (`SeverityNumber >= …`): *Trace*, *Debug*, *Info*, *Warning*, *Error*, *Fatal*. Records without a severity number can be matched by their severity text (`SeverityText = …`). | from a trace: log records with the trace's `TraceId`; from APM → Logs: records of the last hour |

OpenTelemetry severity numbers map to levels in steps of four (TRACE 1–4, DEBUG 5–8, INFO 9–12, WARN 13–16,
ERROR 17–20, FATAL 21–24), so "Warning and higher" is `SeverityNumber >= 13`.

## The form

| Field | Prefilled with |
|---|---|
| **Monitor** | *Span errors*, *Exceptions* or *Log records* (with the number found in the trace). Preselected: span errors if the trace has any, otherwise log records if it has warnings or worse, otherwise exceptions. Not shown when opened from APM → Logs. |
| **Severity** (log records) | The most severe level seen (at least *Warning*), or the level of the log record the form was opened from |
| **Scope** | Cards in the Zabbix *radio card* style. Span errors and exceptions: every service · operation with the issue (count and status message / exception type), all operations of each service, all services. Log records: every service of the trace with its records per severity, and all services. |
| **Only … with the same status message / exception type / body** | Optional extra condition `StatusMessage = …`, `Events.Attributes[exception.type] = …` or `Body = …` (`contains` for texts longer than 255 characters) |
| **Host** | A host you can edit whose technical or visible name equals the resource attribute `host.name` (or the service name) |
| **Name / Key** | e.g. `APM: errors in <service> <operation>` / `apm.span.errors["<service>","<operation>"]`, `apm.span.exceptions[…]`, `APM: Warning+ logs in <service>` / `apm.logs["<service>","warning+"]` (updated when you change the choice, until you edit them) |
| **Update interval / Time shift / Lookback limit / Granularity** | `1m` / `1m` / `10m` / `1m` – each run counts the last complete minute, one minute behind, without gaps |
| **Create trigger** | `sum(/<host>/<key>,5m)>0`. Severity: *Average* for errors and exceptions; for log records it follows the log level (Info → *Information*, Warning → *Warning*, Error → *Average*, Fatal → *High*) until you change it. |

If the [Telemetry query preview](https://github.com/<your-account>/zabbix-module-telemetry-query-preview) module
is installed, the form also shows the collection preview for the chosen interval settings.

## What is created

![Created item in the standard item form](docs/screenshot-item.png)

**Item** (type *Telemetry query*, *Numeric (unsigned)*):

| Setting | Span errors | Exceptions | Log records |
|---|---|---|---|
| Category | Traces | Traces | Logs |
| Aggregated columns | `count()` as `errors` | `count()` as `exceptions` | `count()` as `records` |
| Conditions (And/Or) | `StatusCode = Error` | `Events.Name = exception` | `SeverityNumber >= N` or `SeverityText = …` |
| | plus, depending on the scope, `ServiceName = …`, `SpanName = …` and the optional message condition | | |
| Preprocessing | JSONPath `$[*].<alias>.sum()`, custom on fail: set value to `0` (no rows = nothing found) | | |
| Tags | `component: apm`, `issue: errors\|exceptions\|logs`, `service: <service>`, for logs `severity: <level>` | | |

**Trigger** (optional): `sum(/<host>/<key>,<period>)><threshold>` with operational data
`Error spans|Exception spans|Log records: {ITEM.LASTVALUE1}` and the same tags.

The item and the trigger are created in one transaction through the Zabbix API, so normal permissions and
validation apply (for example, a duplicate key is reported in the form).

## Requirements

- Zabbix frontend **8.0** with APM configured (*Administration → General → APM*), developed and tested with
  8.0.1rc1 (`release/8.0`) and ClickHouse 24.8.
- The user role needs access to **APM → Traces** or **APM → Logs**, and to **Data collection → Hosts**, and write
  permission to the host. Without access to *Data collection → Hosts* the button is not shown.

## Installation

1. Copy the module to the frontend `modules` directory (next to `zabbix.php`):

   ```bash
   cd /usr/share/zabbix/modules            # Docker images and most packages; <sources>/ui/modules from sources
   git clone https://github.com/<your-account>/zabbix-module-trace-error-monitor.git trace-error-monitor
   # or: unzip trace-error-monitor-1.1.0.zip
   chmod -R o+rX trace-error-monitor
   ```

   Docker/Podman: mount a host directory to `/usr/share/zabbix/modules`
   (e.g. `-v /opt/zabbix/modules:/usr/share/zabbix/modules:ro,Z`).

2. In Zabbix open **Administration → General → Modules**, click **Scan directory** and enable
   **Trace error monitor**.

3. Open **APM → Traces**, click a trace, then **Monitor** in the trace header – or open **APM → Logs**, click a log
   record, then **Monitor** in the *Log details* header.

## Upgrading from 1.0

Replace the files and reload the page; the module id, actions and the items created by 1.0 are unchanged.

## Files

```
trace-error-monitor/
├── manifest.json
├── actions/
│   ├── TraceErrorItemEdit.php      popup: reads the trace's spans and log records (or the log record), builds the
│   │                               choices, suggests a host
│   └── TraceErrorItemCreate.php    creates the item (+ trigger) through the API
├── views/
│   ├── traceerror.item.edit.php    popup form
│   └── js/traceerror.item.edit.js.php
├── assets/
│   ├── js/trace-error-monitor.js   adds the Monitor button to the trace view and log details headers
│   └── css/trace-error-monitor.css
└── docs/                           screenshots
```

## License

Copyright (C) 2026 Trace error monitor module contributors.

Licensed under the **GNU Affero General Public License v3.0** (`AGPL-3.0-only`), the same license as Zabbix.
See [LICENSE](LICENSE).

Zabbix is a registered trademark of Zabbix SIA.
