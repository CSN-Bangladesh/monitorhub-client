# MonitorHub Client

Composer package for sending reportable Laravel exceptions and HTTP access logs
to a central MonitorHub installation. The package supports Laravel 7 through
14 and PHP 7.2.5 through PHP 8.x. It is registered through Laravel package
discovery.

## Install

Install the latest stable release from Packagist:

```bash
composer require monitorhub/client
```

## Configure

Create a project in MonitorHub and add its generated settings to the consumer
application's `.env`:

```dotenv
MONITOR_URL=https://monitor.example.com
MONITOR_PROJECT_KEY=generated-project-api-key
MONITOR_ENABLED=true
MONITOR_CAPTURE_ACCESS_LOGS=true
```

Laravel discovers `CsnMonitor\MonitorClientServiceProvider` automatically. No
manual provider, exception handler, or middleware registration is required.

After installing or updating the package, clear cached bootstrap data and
restart long-running queue workers:

```bash
php artisan optimize:clear
php artisan queue:restart
```

Publish the configuration only when the defaults need to be customized:

```bash
php artisan vendor:publish --tag=monitor-config
```

## Queue

Exception and access-log payloads are queued so telemetry does not add latency
to the monitored request. Run a queue worker in production:

```bash
php artisan queue:work
```

Use `QUEUE_CONNECTION=sync` only for local testing when no worker is running.

The package dispatches one access-log job for each actual HTTP request. A
request that throws an exception also dispatches one separate error job. A
single browser action may make multiple HTTP requests, but duplicate middleware
execution for the same request is ignored.

Set `MONITOR_CAPTURE_ACCESS_LOGS=false` to collect exceptions only and avoid an
access-log job for every request.

## Query Issues (N+1 Detection)

The package listens to database queries and groups identical query shapes by
their application caller. A query reported only after repeating
`MONITOR_QUERY_ISSUE_THRESHOLD` times (default `15`) in a single request, and
only a bounded summary (query, count, total/average time, file and line, a few
sample bindings, and an eager-loading suggestion) is attached to the access
log. Full query lists are never sent.

Collection is in-memory during the request and flushed after the response is
sent through the terminating middleware, then dispatched on the queue — the
monitored request never waits on telemetry. Per-query overhead is a single
array increment plus one bounded backtrace per unique query shape.

```dotenv
MONITOR_CAPTURE_QUERY_ISSUES=true
MONITOR_QUERY_ISSUE_THRESHOLD=15
```

Set `MONITOR_CAPTURE_QUERY_ISSUES=false` to disable query listening entirely.

## Captured Data

- Reportable exceptions, stack frames, request URL, method, and sanitized input
- 15 source lines before and after the failing application stack frames
- Request IP, browser, platform, device type, sanitized URL/input, response status/body, and duration
- Client-side timestamps with timezone offsets

MonitorHub automatically enriches public IP addresses with cached country,
region, city, timezone, and ISP details. No client environment variables are
required. IP geolocation is approximate and cannot provide a verified street
or home address.

Sensitive fields listed in `monitor.except_fields` are recursively redacted.
Binary responses are not captured, and text responses are truncated to the
configured maximum length.

## Manual Capture (Sentry-style)

Report a handled exception from a `catch` block without breaking the app.
Reporting never throws, so the original flow continues:

```php
use CsnMonitor\Monitor;
use Throwable;

try {
    Http::post("{$socketUrl}/event-notify", [...]);
} catch (Throwable $e) {
    Monitor::captureException($e, Monitor::LEVEL_WARNING);
}
```

Levels: `critical` (system-breaking/unhandled), `error` (codebase failure),
`warning`, `info`. Unhandled exceptions captured automatically are `critical`;
manual captures default to `error` when no level is given.

## Updating

```bash
composer update monitorhub/client
```

## Error Tracking (culprit frame)

Every error payload now pinpoints the exact app code that caused it, so the
MonitorHub UI can show a clear view without vendor noise:

- `culprit` — first in-app frame (throw site when app code threw, otherwise
  the app call site): `relative_path`, `line`, `class`, `function`, and
  source context around the line. Vendor frames are marked `in_app: false`
  and can be hidden; in-app frames are never truncated away by vendor depth
  (`MONITOR_MAX_FRAMES`, default `100`).
- `frames[]` — every frame carries `in_app` and `relative_path`.
- `fingerprint` — stable grouping key (exception class + culprit location +
  normalized message), so the same bug groups together.
- `previous[]` — chained exception chain.
- `context.route` (name/action/controller/uri), `context.user` (id/email),
  `context.job` (queue/job/attempts for console failures), `environment`
  (`MONITOR_ENVIRONMENT`) and `release` (`MONITOR_RELEASE`).

Payload changes are additive only; older MonitorHub servers keep working.

## Mail Failure Tracking

With `MONITOR_CAPTURE_MAIL=true` (default), mail sending is tracked so a
failure reports full mail info in the error payload's `mail` field:

- `mailable` class, `subject`, `from`/`to`/`cc`/`bcc`/`reply_to`, `mailer`,
  attachment names/types
- `call_site` — the exact app file/line/controller that called
  `Mail::send()`/`queue()`, with source context
- `error_class` / `error_message` and `status: failed`

Sync send failures attach this to the thrown exception's report. Queued
mailable failures are captured from the queue job-failed event (the mailable
class is parsed from the job payload without unserializing it). Set
`MONITOR_CAPTURE_MAIL=false` to disable.

## Manual Capture Context & Tags

```php
Monitor::captureException($e, Monitor::LEVEL_WARNING, null,
    ['order_id' => $order->id],   // context (sanitized)
    ['feature' => 'checkout']);   // tags
```

## Tests

```bash
composer install
composer test
```
