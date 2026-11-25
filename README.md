# Trace error monitor for Zabbix

A Zabbix frontend module that turns an error you are looking at in **APM → Traces** into monitoring with one
click. It adds a **Monitor errors** button to the trace view header, next to *Errors: N*. The button opens a
form that is already filled in from the trace and creates:

- a **telemetry query item** that counts error spans (`StatusCode = Error`) of the operation, the service or all
  services, and
- optionally a **trigger** that fires when the number of errors in a period exceeds a threshold.

After creating, the new item opens in the standard item form so you can review or adjust it.

![Monitor errors button in the trace view](docs/screenshot-trace.png)

## The form

![Preconfigured telemetry query item](docs/screenshot-popup.png)

| Field | Prefilled with |
|---|---|
| **Count errors of** | Every service · operation that has error spans in this trace (with the number of errors and the status message), all operations of each of those services, or all services. If the trace has no errors, the entry operation is offered. |
| **Only spans with the same status message** | Optional extra condition `StatusMessage = <message>` for one specific error |
| **Host** | A host you can edit whose technical or visible name equals the span resource attribute `host.name` (or the service name) |
| **Name / Key** | `APM: errors in <service> <operation>` / `apm.span.errors["<service>","<operation>"]` (updated when you change the target, until you edit them) |
| **Update interval / Time shift / Lookback limit / Granularity** | `1m` / `1m` / `10m` / `1m` – each run counts the errors of the last complete minute, one minute behind, without gaps |
| **Create trigger** | `sum(/<host>/<key>,5m)>0`, severity *Average* |

If the [Telemetry query preview](https://github.com/<your-account>/zabbix-module-telemetry-query-preview) module
is installed, the form also shows the collection preview for the chosen interval settings.

## What is created

![Created item in the standard item form](docs/screenshot-item.png)

**Item** (type *Telemetry query*, *Numeric (unsigned)*):

| Setting | Value |
|---|---|
| Category | Traces |
| Aggregated columns | `count()` as `errors` |
| Conditions (And/Or) | `StatusCode = Error` and, depending on the choice, `ServiceName = …`, `SpanName = …`, `StatusMessage = …` |
| Preprocessing | JSONPath `$[*].errors.sum()`, custom on fail: set value to `0` (no rows = no errors) |
| Tags | `component: apm`, `service: <service>` |

**Trigger** (optional): `sum(/<host>/<key>,<period>)><threshold>` with operational data
`Error spans: {ITEM.LASTVALUE1}` and the same tags.

The item and the trigger are created in one transaction through the Zabbix API, so normal permissions and
validation apply (for example, a duplicate key is reported in the form).

## Requirements

- Zabbix frontend **8.0** with APM configured (*Administration → General → APM*), developed and tested with
  8.0.1rc1 (`release/8.0`) and ClickHouse 24.8.
- The user role needs access to **APM → Traces** and **Data collection → Hosts**, and write permission to the host.
  Without access to *Data collection → Hosts* the button is not shown.

## Installation

1. Copy the module to the frontend `modules` directory (next to `zabbix.php`):

   ```bash
   cd /usr/share/zabbix/modules            # Docker images and most packages; <sources>/ui/modules from sources
   git clone https://github.com/<your-account>/zabbix-module-trace-error-monitor.git trace-error-monitor
   # or: unzip trace-error-monitor-1.0.0.zip
   chmod -R o+rX trace-error-monitor
   ```

   Docker/Podman: mount a host directory to `/usr/share/zabbix/modules`
   (e.g. `-v /opt/zabbix/modules:/usr/share/zabbix/modules:ro,Z`).

2. In Zabbix open **Administration → General → Modules**, click **Scan directory** and enable
   **Trace error monitor**.

3. Open **APM → Traces**, click a trace, then **Monitor errors** in the trace header.

## Files

```
trace-error-monitor/
├── manifest.json
├── actions/
│   ├── TraceErrorItemEdit.php      popup: reads the trace's spans, builds the choices, suggests a host
│   └── TraceErrorItemCreate.php    creates the item (+ trigger) through the API
├── views/
│   ├── traceerror.item.edit.php    popup form
│   └── js/traceerror.item.edit.js.php
├── assets/
│   ├── js/trace-error-monitor.js   adds the button to the trace view header
│   └── css/trace-error-monitor.css
└── docs/                           screenshots
```

## License

Copyright (C) 2026 Trace error monitor module contributors.

Licensed under the **GNU Affero General Public License v3.0** (`AGPL-3.0-only`), the same license as Zabbix.
See [LICENSE](LICENSE).

Zabbix is a registered trademark of Zabbix SIA.
