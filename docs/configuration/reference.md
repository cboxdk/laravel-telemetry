---
title: Configuration reference
description: Every config key in config/telemetry.php
weight: 1
---

# Configuration reference

Publish with `php artisan vendor:publish --tag=telemetry-config`.

**Env-var convention:** every variable is prefixed `TELEMETRY_` and mirrors
its config path (`otlp.spool.key` → `TELEMETRY_OTLP_SPOOL_KEY`). The
package additionally honors the OpenTelemetry-standard variables
(`OTEL_EXPORTER_OTLP_ENDPOINT`, `OTEL_EXPORTER_OTLP_HEADERS`,
`OTEL_SERVICE_NAME`, `OTEL_RESOURCE_ATTRIBUTES`) as fallbacks for interop —
`TELEMETRY_*` wins when both are set.

## Master switch

| Key | Env | Default |
|---|---|---|
| `enabled` | `TELEMETRY_ENABLED` | `true` |

Disabled: no-op instruments, no listeners, no routes, no providers.

## Service resource

Attached to every exported signal (OTel resource conventions).

| Key | Env | Default |
|---|---|---|
| `service.name` | `TELEMETRY_SERVICE_NAME` | `APP_NAME` |
| `service.namespace` | `TELEMETRY_SERVICE_NAMESPACE` | — |
| `service.version` | `TELEMETRY_SERVICE_VERSION` | — |
| `service.environment` | `TELEMETRY_SERVICE_ENVIRONMENT` | `APP_ENV` |
| `service.deployment` | `TELEMETRY_SERVICE_DEPLOYMENT` | auto — explicit value wins; otherwise the current git sha is detected from `.git/HEAD` (no exec). Becomes `deployment.id` on every signal |
| `service.instance_id` | `TELEMETRY_SERVICE_INSTANCE_ID` | auto, always set — explicit value wins, then `service.instance.id` from `OTEL_RESOURCE_ATTRIBUTES`; otherwise `host.name` when the metric store lives on this host (APCu, SQLite, array, Redis on loopback or a socket), or `redis-<fingerprint>` of a shared Redis (host, port, database and prefixes — never credentials), identical on every host. Prometheus's and Mimir's OTLP receivers derive `instance` from it |
| `resource_detection` | `TELEMETRY_RESOURCE_DETECTION` | `true` — auto-detect container/k8s/cloud attributes (`container.id`, `k8s.pod.name`, `k8s.namespace.name`, `cloud.region`, …) from cgroup facts, downward-API env vars and `OTEL_RESOURCE_ATTRIBUTES`. Config `service.*` keys always win |
| `self_metrics` | `TELEMETRY_SELF_METRICS` | `true` — emit the package's own health as metrics (`telemetry.export.*`, `telemetry.spool.depth`, `telemetry.spool.circuit_open`) |

### Container / Kubernetes / cloud detection

With `resource_detection` on, every signal carries where it ran:

- **From cgroups** (via `cboxdk/system-metrics`): `container.id`,
  `container.runtime`.
- **From env vars** (the common downward-API injections):
  `k8s.pod.name` (`K8S_POD_NAME`/`POD_NAME`, or the pod's `HOSTNAME`),
  `k8s.namespace.name`, `k8s.node.name`, `cloud.region`
  (`AWS_REGION`/`GOOGLE_CLOUD_REGION`/…), and more.
- **From `OTEL_RESOURCE_ATTRIBUTES`** — the OpenTelemetry standard
  (`key1=val1,key2=val2`, percent-decoded). Operator-explicit, overrides
  the env-var conventions. This is the cleanest way to inject arbitrary
  attributes; k8s operators set it automatically.
- **From AWS Lambda's own runtime env vars** (Vapor included — it
  deploys on Bref's PHP-FPM Lambda layer, so the same vars are always
  present): `cloud.provider=aws`, `cloud.platform=aws_lambda`,
  `faas.name`/`.version`/`.instance`/`.max_memory`, and a per-invocation
  `faas.coldstart` (true only on the first request served by a given
  execution environment — the PHP-FPM worker is reused across warm
  invocations, so this is re-evaluated on every call, unlike the rest
  of the detected resource which is memoized for the process). Vapor
  itself is flagged with `vapor.detected` (from `VAPOR_SSM_PATH`) —
  there's no standardized OTel value for "which PaaS wraps this Lambda".

Precedence: the package's own `service.*` config is authoritative;
`OTEL_RESOURCE_ATTRIBUTES` beats the env-var conventions; both fill in
around the config. Filter any of these in Tempo:
`{ resource.k8s.namespace.name = "production" }`,
`{ resource.faas.name = "my-app-production-http" }`.

### Self-observability metrics

With `self_metrics` on, the package reports on itself (bounded labels):

| Metric | Type | Labels | Meaning |
|---|---|---|---|
| `telemetry.export.duration` | histogram (ms) | exporter, signal | how long exports take |
| `telemetry.export.count` | counter | exporter, signal, outcome | export attempts by outcome (ok/partial/retryable/failed/error) |
| `telemetry.export.rejected` | counter | exporter, signal | data points the backend rejected (OTLP partial success) |
| `telemetry.export.circuit_open` | gauge (0/1) | — | OTLP breaker open (only when OTLP is a configured exporter) |
| `telemetry.spool.depth` | gauge | — | pending OTLP spool payloads (only when the spool is enabled) |
| `telemetry.spool.circuit_open` | gauge (0/1) | — | spool push breaker open after a failed push (only when the spool is enabled) |

The bundled **System** dashboard renders these under a "Telemetry
health" row — alert on a sustained open circuit or a climbing spool.

## Metric store

| Key | Env | Default |
|---|---|---|
| `store` | `TELEMETRY_STORE` | `redis` |
| `buffer_writes` | `TELEMETRY_BUFFER_WRITES` | `true` — aggregate writes in memory, flush at terminate |
| `stores.redis.connection` | `TELEMETRY_REDIS_CONNECTION` | `default` |
| `stores.redis.prefix` | `TELEMETRY_REDIS_PREFIX` | `telemetry` |
| `stores.apcu.prefix` | `TELEMETRY_APCU_PREFIX` | `telemetry` |

## Exporters

| Key | Env | Default |
|---|---|---|
| `exporters` | `TELEMETRY_EXPORTERS` (comma-separated) | `[]` |

Valid entries: `otlp`, `null`, or a fully-qualified class name implementing
`Cbox\Telemetry\Contracts\Exporter` (resolved from the container).

### OTLP

| Key | Env | Default |
|---|---|---|
| `otlp.endpoint` | `TELEMETRY_OTLP_ENDPOINT` | `http://localhost:4318` — also honors the OTel-standard `OTEL_EXPORTER_OTLP_ENDPOINT` as a fallback |
| `otlp.headers` | `TELEMETRY_OTLP_TOKEN` | sent as `Authorization: Bearer <token>` for an auth-gated endpoint; extra headers via the OTel-standard `OTEL_EXPORTER_OTLP_HEADERS` (`k1=v1,k2=v2`) |
| `otlp.timeout` | `TELEMETRY_OTLP_TIMEOUT` | `3.0` s |
| `otlp.connect_timeout` | `TELEMETRY_OTLP_CONNECT_TIMEOUT` | `1.0` s |
| `otlp.compression` | `TELEMETRY_OTLP_COMPRESSION` | `true` (gzip bodies > 1 KB) |

| `otlp.spool.enabled` | `TELEMETRY_OTLP_SPOOL` | `false` — spans/events go to a Redis list instead of POSTing at terminate; `telemetry:flush` (cron or `--daemon`) ships merged batches |
| `otlp.spool.connection` | `TELEMETRY_OTLP_SPOOL_CONNECTION` | `default` |
| `otlp.spool.key` | `TELEMETRY_OTLP_SPOOL_KEY` | `telemetry:spool` |
| `otlp.spool.max_items` | `TELEMETRY_OTLP_SPOOL_MAX_ITEMS` | `20000` (drop-oldest above) |

Daemon mode for high traffic:
`telemetry:flush --daemon --interval=1 --metrics-interval=15 --max-batch=200`
(one process under supervisor; graceful SIGTERM drain).

After a retryable transport failure (429/5xx, network), an in-process
circuit breaker skips exports for 30 s (or the server's `Retry-After`).

### Prometheus

| Key | Env | Default |
|---|---|---|
| `prometheus.enabled` | `TELEMETRY_PROMETHEUS_ENABLED` | `true` |
| `prometheus.endpoints.*.path` | `TELEMETRY_PROMETHEUS_PATH` | `telemetry/metrics` |
| `prometheus.endpoints.*.middleware` | — | `[AllowIps::class]` |
| `prometheus.endpoints.*.only` | — | `null` (all metrics) |
| `prometheus.allowed_ips` | `TELEMETRY_ALLOWED_IPS` (comma-separated, CIDR ok) | `[]` |
| `prometheus.token` | `TELEMETRY_PROMETHEUS_TOKEN` | — bearer token accepted as an alternative to the IP allowlist, checked with `hash_equals()` |

`AllowIps` (the default endpoint middleware) is **closed outside
`local`/`testing`** unless `allowed_ips` or `token` is set — the same
convention as Horizon/Telescope/Pulse.

Multiple named endpoints are supported — e.g. an `internal` endpoint with
everything and a `public` endpoint filtered to a prefix list:

```php
'endpoints' => [
    'internal' => ['path' => 'internal/metrics', 'middleware' => [AllowIps::class]],
    'public' => ['path' => 'metrics', 'middleware' => ['auth:metrics'], 'only' => ['http', 'queue']],
],
```

#### Exemplars

Every histogram observation made inside a sampled trace carries that
trace's id as an exemplar — click a slow bucket in Grafana, land on the
actual trace that landed in it. No config toggle: it follows
`traces.sample_rate` automatically, and costs nothing when a trace isn't
sampled (the exemplar is simply omitted).

Exemplars have no grammar in the classic Prometheus text format
(`text/plain; version=0.0.4`), so they only render when the scraper
negotiates OpenMetrics via its `Accept` header — content negotiation, not
a setting. Prometheus does this itself when `--enable-feature=exemplar-storage`
is set; scraping with `curl` always gets the classic format unless you
pass `-H 'Accept: application/openmetrics-text'`.

## Traces

| Key | Env | Default |
|---|---|---|
| `traces.sample_rate` | `TELEMETRY_TRACES_SAMPLE_RATE` | `1.0` |
| `traces.max_buffer` | `TELEMETRY_TRACES_MAX_BUFFER` | `5000` |
| `directives.enabled` | `TELEMETRY_DIRECTIVES` | `true` — apply time-limited "record this slice" rules (`telemetry:watch`). See [Directives](../core-concepts/traces.md#directives-record-more-of-one-slice-for-a-while) |
| `directives.store` | `TELEMETRY_DIRECTIVES_STORE` | `null` — cache store holding them (default store); must be shared by every host |
| `directives.recheck_seconds` | — | `15` — how long an empty list is remembered (APCu) before the cache is read again |
| `directives.max` / `directives.max_minutes` | — | `50` / `1440` |
| `directives.secret` | `TELEMETRY_DIRECTIVES_SECRET` | `null` — set it to expose the HMAC-signed `telemetry/directives` endpoint (`directives.path`) for a UI or insights install elsewhere |
| `traces.continue_incoming` | `TELEMETRY_TRACES_CONTINUE_INCOMING` | `true` |
| `traces.continue_incoming_parent` | `TELEMETRY_TRACES_CONTINUE_INCOMING_PARENT` | `true` — `false` adopts the incoming trace id but starts the request span as the root and links the incoming span id. For an edge that injects `traceparent` without exporting a span of its own |
| `traces.trust_incoming_sampling` | `TELEMETRY_TRACES_TRUST_INCOMING_SAMPLING` | `true` — disable on public edges so clients can't force sampling |
| `traces.always_sample_errors` | `TELEMETRY_TRACES_ALWAYS_SAMPLE_ERRORS` | `true` — error spans export even from unsampled traces |
| `traces.share_context` | `TELEMETRY_TRACES_SHARE_CONTEXT` | `true` — publishes `trace_id` into Laravel `Context` (Sentry/Flare/logs pick it up) + a Sentry scope tag |
| `traces.response_header` | `TELEMETRY_TRACES_RESPONSE_HEADER` | `X-Trace-Id` — the support reference id on every response; `null` disables. Skipped on publicly cacheable responses (`Cache-Control: public`/`s-maxage`) so caches never replay a stale id |
| `traces.traceresponse` | `TELEMETRY_TRACES_TRACERESPONSE` | `true` — W3C `traceresponse` header (trace id + server span id) on the same responses; only while `response_header` is on |
| `traces.server_timing` | `TELEMETRY_TRACES_SERVER_TIMING` | `false` — `Server-Timing` header with db/cache/redis time and counts, telemetry overhead and app time |
| `traces.label_header` | `TELEMETRY_TRACES_LABEL_HEADER` | `X-Telemetry-Label` — request header copied to the root span as `laravel.trace.label` (64 safe chars) for before/after comparison; `null` disables |
| `traces.propagate_to_processes` | `TELEMETRY_TRACES_PROPAGATE_TO_PROCESSES` | `true` — `TRACEPARENT` in the environment of children started via the `Process` facade |
| `traces.continue_from_environment` | `TELEMETRY_TRACES_CONTINUE_FROM_ENVIRONMENT` | `true` — an artisan command started with `TRACEPARENT` set continues that trace (needs `instrument.commands`) |
| `traces.details.mode` | `TELEMETRY_TRACES_DETAILS` | `always` — `tail` keeps cache/query detail spans only for failing or slow traces |
| `traces.details.slow_request_ms` | `TELEMETRY_TRACES_SLOW_REQUEST_MS` | `1000` |
| `traces.details.slow_span_ms` | `TELEMETRY_TRACES_SLOW_SPAN_MS` | `100` |
| `traces.details.keep_when` | — | `[]` — in tail mode, rules (attribute => pattern(s), `name` = span name) whose matching span keeps its whole trace's detail. See [Your own keep rules](../core-concepts/traces.md#your-own-keep-rules) |
| `traces.details.keep_spans` | — | `[]` — in tail mode, rules whose matching detail span is kept in every trace |

## Redaction engine

| Key | Env | Default |
|---|---|---|
| `redaction.enabled` | `TELEMETRY_REDACTION` | `true` |
| `redaction.keys` | — | `Redactor::defaultKeys()` — password, secret, token, api_key, authorization, cvv, ssn, … (whole key segments) |
| `redaction.patterns` | — | `Redactor::defaultPatterns()` — JWTs, Bearer/Basic credentials, url userinfo (regex ⇒ replacement) |
| `redaction.safe_keys` | — | `Redactor::defaultSafeKeys()` — exact keys exempt from key-based redaction (`session.driver`, `session.hash`); patterns/hook still apply |
| `redaction.replacement` | — | `[REDACTED]` |

Applied to span attributes, span events, telemetry events AND log
records (message + context) at flush. Custom last-pass hook:
`Telemetry::redactUsing(fn ($key, $value) => ...)` — log messages arrive
with the key `log.message`.

## Events

| Key | Env | Default |
|---|---|---|
| `events.max_buffer` | `TELEMETRY_EVENTS_MAX_BUFFER` | `5000` (force-flush above) |

## Histograms

| Key | Default |
|---|---|
| `default_buckets` | `[0.001, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1, 2.5, 5, 10]` (seconds) |

The ladder tops out at **10 seconds**, which is right for a request and
wrong for a job, a scheduled task or an artisan command — and the failure
is silent. A classic histogram reports the highest finite boundary for
anything past it, so a queue an hour behind answers `p95 = 10` and an
alert set at 30 never fires. The package's own long-running instruments
(`queue.job.wait_time`, `queue.job.duration`, `schedule.task.duration`,
`command.duration`) therefore pass their own ladders; do the same for
yours.

## Analytics (optional)

An additive layer on top of the telemetry already collected — a shared
`session.id` across browser + server so a whole visit, not just one trace,
can be analysed. Off by default; changes nothing when disabled. See
[Analytics](../production/analytics.md).

| Key | Env | Default |
|---|---|---|
| `analytics.enabled` | `TELEMETRY_ANALYTICS` | `false` |
| `analytics.page_views` | `TELEMETRY_ANALYTICS_PAGE_VIEWS` | `true` — unsampled `analytics.page_view` event per top-level document load |
| `analytics.session.salt` | `TELEMETRY_ANALYTICS_SALT` | — the daily-rotating, salted hash that keeps the built-in `session.id` cookieless; override entirely via `Telemetry::resolveSessionUsing()` |
| `analytics.geo.enabled` | `TELEMETRY_ANALYTICS_GEO` | `false` — resolve `geo.country.iso_code` at collection time. Precedence: `Telemetry::resolveClientGeoUsing()` hook → Cloudflare `CF-IPCountry` → MaxMind database. Applies to server page views and the browser ingest endpoint |
| `analytics.geo.cloudflare` | `TELEMETRY_ANALYTICS_GEO_CF` | `true` — prefer Cloudflare's `CF-IPCountry` header (free, no database). Only trusted when the request is from a trusted proxy — set Laravel `TrustProxies` to the immediate hop (CF ranges if CF connects directly, or your load balancer in a `CF→LB→app` chain); spoofable and ignored otherwise |
| `analytics.geo.database` | `TELEMETRY_ANALYTICS_GEO_DB` | — path to the MaxMind `.mmdb` file (`composer require geoip2/geoip2`) |
| `analytics.user_agent` | `TELEMETRY_ANALYTICS_UA` | `false` — parse `user_agent.original` into low-cardinality `user_agent.name`/`os.name`/`device.type` (families only, never versions) |
| `analytics.utm` | `TELEMETRY_ANALYTICS_UTM` | `false` — capture campaign attribution from the landing URL: `analytics.utm.source`/`medium`/`campaign`/`content`/`term`, plus a low-cardinality `analytics.click_id` (the paid ad-network param NAME — `gclid`/`msclkid`/… — never its value; `fbclid` excluded). Applies to server and browser page views |

## Browser span ingest (optional)

| Key | Env | Default |
|---|---|---|
| `ingest.spans.enabled` | `TELEMETRY_INGEST_SPANS` | `false` — a `POST` endpoint the browser sends its spans to (RUM → distributed tracing) |
| `ingest.spans.path` | `TELEMETRY_INGEST_SPANS_PATH` | `telemetry/spans` |
| `ingest.spans.middleware` | — | `['throttle:300,1']` — add `auth` etc. for logged-in apps |
| `ingest.spans.max_spans` | — | `128` per batch (excess dropped) |
| `ingest.spans.max_attributes` | — | `32` per span |
| `ingest.spans.sample_rate` | — | `1.0` — server-side head sampling (0–1) to cap volume |
| `ingest.spans.asset_path` | `TELEMETRY_INGEST_SPANS_ASSET` | `telemetry/browser.js` — where the vendored `@cboxdk/telemetry-browser` bundle that `@telemetryBrowser` loads is served (the tag adds `?v=<sdk version>`) |
| `ingest.spans.browser.{fetch,xhr,errors,vitals,navigation,frameworks,server_timing}` | — | all `true` — which SDK instrumentations run: fetch / XHR spans with same-origin `traceparent`, exception spans, `browser.web_vital` spans (LCP/CLS/INP/FCP/TTFB), `history` route changes, Livewire / Inertia soft navigations (needs `navigation`), `Server-Timing` on spans |
| `ingest.spans.browser.sample` | — | `1.0` — client-side head sampling (0–1), decided once per page |
| `ingest.spans.browser.debug` | — | `false` — `console.debug` the SDK's activity |

Add `@telemetryBrowser` to your layout for turnkey RUM (or `@telemetryTraceparent` + your own script). See
[Browser tracing](../production/browser-tracing.md).

## Source map upload (optional)

A `POST` endpoint the build pipeline uploads source maps to (via the
`@cboxdk/telemetry-browser` uploader / Vite plugin), keyed by release, so
minified browser stacks can be symbolicated back to original source.
Uploads come from CI — which *can* hold a secret — so unlike the browser
span ingest this endpoint is bearer-token gated: without a configured
token every upload is rejected (`403`), so it is never accidentally open.
Only valid v3 source maps within the size limit are stored. See
[Browser tracing](../production/browser-tracing.md).

| Key | Env | Default |
|---|---|---|
| `sourcemaps.enabled` | `TELEMETRY_SOURCEMAPS` | `false` |
| `sourcemaps.token` | `TELEMETRY_SOURCEMAPS_TOKEN` | — required bearer token, checked with `hash_equals()`; uploads are rejected until one is set |
| `sourcemaps.path` | `TELEMETRY_SOURCEMAPS_PATH` | `telemetry/sourcemaps` — the upload route |
| `sourcemaps.disk` | `TELEMETRY_SOURCEMAPS_DISK` | `local` — the filesystem disk maps are stored on |
| `sourcemaps.prefix` | — | `telemetry/sourcemaps` — storage path prefix; maps land at `{prefix}/{release}/{name}` |
| `sourcemaps.middleware` | — | `[]` — extra route middleware for the upload endpoint |
| `sourcemaps.max_bytes` | — | `20971520` (20 MB) — larger uploads are dropped |

## Automatic instrumentation

| Key | Env | Default |
|---|---|---|
| `instrument.requests` | `TELEMETRY_INSTRUMENT_REQUESTS` | `true` |
| `instrument.http_ignore_paths` | `TELEMETRY_HTTP_IGNORE_PATHS` (comma-separated) | `[]` — request paths left completely uninstrumented: no server span, no `http.server.*` metrics, no analytics page view, and nothing inside the request is traced. Exceptions are still recorded (without a trace id). `Str::is()` globs on the path without its leading slash (`health`, `horizon*`, `telemetry-ui/*`; `/` is the root). Merged with `Telemetry::ignorePaths()`. See [Ignoring request paths](../core-concepts/traces.md#ignoring-request-paths) |
| `instrument.http_ignore_own_routes` | `TELEMETRY_HTTP_IGNORE_OWN_ROUTES` | `true` — this package's own routes (Prometheus scrape endpoints, browser span ingest, RUM asset, source map upload) are left uninstrumented, at whatever path each is configured with. A 15s scrape is ~5,700 requests a day measuring nothing about the app; Prometheus already times its own scrapes. Set `false` to instrument them like any other route |
| `instrument.host_label` | `TELEMETRY_INSTRUMENT_HOST_LABEL` | `true` — `server.address` label on `http.server.*` metrics; routes with a domain pattern report the pattern (`{tenant}.app.example`), keeping wildcard cardinality bounded |
| `instrument.request_headers` | — | `accept, accept-language, content-type, origin, referer, x-forwarded-for, x-requested-with` — span attrs `http.request.header.*`; credentials/session headers are denylisted and never captured |
| `instrument.response_headers` | — | `content-type, cache-control` — span attrs `http.response.header.*` |
| `instrument.jobs` | `TELEMETRY_INSTRUMENT_JOBS` | `true` |
| `instrument.queue_retry_links` | `TELEMETRY_INSTRUMENT_QUEUE_RETRY_LINKS` | `true` — OTel span links between a retried job's attempts (a link, never a parent — attempt N+1 is a sibling of attempt N, both children of the original dispatch). Bridged via the app's own cache, since a retry can land on a different worker (`queue.retry_link_store`/`queue.retry_link_ttl`, default TTL 86400s); a null/array cache driver just means retries go unlinked |
| `instrument.queries` | `TELEMETRY_INSTRUMENT_QUERIES` | `true` |
| `instrument.queries_min_duration` | `TELEMETRY_INSTRUMENT_QUERIES_MIN_DURATION` | `0` ms (record everything; raise as a noise floor) |
| `instrument.query_duplicates` | `TELEMETRY_INSTRUMENT_QUERY_DUPLICATES` | `true` — flags repeated queries within one trace as **N+1** (same shape, different values; reads only) or **duplicate** (same SQL, same values): `db.query.n_plus_one.count` / `db.query.duplicate.count` root-span tallies, `db.queries.n_plus_one{connection}` / `db.queries.duplicated{connection}` counters, and `db.query.n_plus_one_detected` / `db.query.duplicate_detected` OTLP log events carrying the query text, shape and origin. Fires once per distinct query, at the threshold crossing; spans from then on carry `laravel.db.query.repeat`. See [Query diagnostics](../core-concepts/traces.md#query-diagnostics) |
| `instrument.query_duplicates_threshold` | `TELEMETRY_INSTRUMENT_QUERY_DUPLICATES_THRESHOLD` | `3` repeats before flagging |
| `instrument.query_origin` | `TELEMETRY_INSTRUMENT_QUERY_ORIGIN` | `flagged` — `code.file.path`/`code.line.number`/`code.function.name` of the app line that ran the query on slow and repeated queries; `all` = every query span; `off` |
| `instrument.laravel_context` | `TELEMETRY_INSTRUMENT_LARAVEL_CONTEXT` | `false` — read Laravel `Context` (not hidden context) onto root spans, log records and exception records as `laravel.context.*` |
| `instrument.laravel_context_keys` | — | `[]` — only these Laravel Context keys (empty = all, max 32 per record) |
| `instrument.commands` | `TELEMETRY_INSTRUMENT_COMMANDS` | `false` |
| `instrument.gates` | `TELEMETRY_INSTRUMENT_GATES` | `true` — `authorization.checks{ability,result}` counter (gates AND policies) + `gate.check.count`/`gate.denied.count` root-span tallies |
| `instrument.auth` | `TELEMETRY_INSTRUMENT_AUTH` | `true` — `auth.events{event,guard}` (login/logout/failed/lockout/password_reset/registered/verified) |
| `instrument.transactions` | `TELEMETRY_INSTRUMENT_TRANSACTIONS` | `true` — DB transaction spans (nested via savepoints) + `db.transactions.rolled_back` |
| `instrument.models` | `TELEMETRY_INSTRUMENT_MODELS` | `true` — `model.hydrations` root tally (N+1 smell) + `models.events{model,event}` writes + `models.pruned` |
| `instrument.batches` | `TELEMETRY_INSTRUMENT_BATCHES` | `true` — `bus.batches{event,name}` job-batch lifecycle |
| `instrument.redis` | `TELEMETRY_INSTRUMENT_REDIS` | `false` — Redis command spans (key only, never values) + `redis.commands` counter; telemetry's own connections auto-ignored |
| `instrument.redis_ignore_connections` | — | `null` — extra connections to leave uninstrumented, unioned with the package's own: the metric store's connection when `store` is `redis`, the spool's when a redis spool is on |
| `instrument.redis_failures` | `TELEMETRY_INSTRUMENT_REDIS_FAILURES` | `true` — `redis.commands.failed` counter + an errored client span per Redis command that raised. Separate from `redis` above: per-command spans profile Redis, failures tell you Redis is why everything else is failing. Costs one event dispatch per command (Laravel fires both events from one switch); opens no connection at boot |
| `instrument.migrations` | `TELEMETRY_INSTRUMENT_MIGRATIONS` | `true` — `db.migration.duration` histogram + `db.migrations.started` / `db.migration.ran` / `db.migrations.finished` events. The most common answer to "what changed at 14:32", and the only way a migration holding a lock for four minutes is visible |
| `instrument.maintenance_mode` | `TELEMETRY_INSTRUMENT_MAINTENANCE_MODE` | `true` — `app.maintenance_mode` events on both edges, so a planned window reads as a window and not an outage |
| `instrument.connection_pool` | `TELEMETRY_INSTRUMENT_CONNECTION_POOL` | `true` — `db.connections.over_threshold` counter + event from Laravel's `DatabaseBusy` (the server's connection count crossed `db:monitor --max`; not a failed checkout). Separates "the database is slow" from "everyone is queuing to talk to it" |
| `instrument.db_connect` | `TELEMETRY_INSTRUMENT_DB_CONNECT` | `true` — `db.connect` span per PDO handshake + `db.client.connection.create_time` histogram. Fires once per connection per request, not per query |
| `instrument.redis_connect` | `TELEMETRY_INSTRUMENT_REDIS_CONNECT` | `true` — `redis.connect` span per Redis handshake (phpredis and predis, including each Sentinel and master node predis connects to); honours `redis_ignore_connections` and always skips the connections telemetry itself uses (redis store, redis spool) |
| `instrument.user` | `TELEMETRY_INSTRUMENT_USER` | `true` — tag request spans with `user.id` + `user.type` (model) + `user.guard` (multi-guard safe; never PII) |
| `instrument.resources` | `TELEMETRY_INSTRUMENT_RESOURCES` | `true` — peak memory + CPU per request/job/task, from PHP built-ins that cost nothing |
| `instrument.resources_process` | `TELEMETRY_INSTRUMENT_RESOURCES_PROCESS` | unset → decide by platform. Adds real RSS + CPU utilization from cboxdk/system-metrics, which reads `/proc` on Linux (microseconds) and shells out to `ps` elsewhere (~28ms, twice per request). Taken only where it is cheap; set `true`/`false` to override |
| `instrument.profiling` | `TELEMETRY_INSTRUMENT_PROFILING` | `true` — CPU profiling via cboxdk/telemetry-native, or ext-excimer as a fallback; a silent no-op without either. See [Profiling](#profiling) below |
| `instrument.scheduled_tasks` | `TELEMETRY_INSTRUMENT_SCHEDULED_TASKS` | `true` — task spans + processed/failed/skipped counters |
| `instrument.schedule_monitoring` | `TELEMETRY_INSTRUMENT_SCHEDULE_MONITORING` | `true` — due / last-seen / running-since gauges + `schedule.task.start_delay` for missed, late and overrunning alerts. See [Scheduled task monitoring](../cookbook/scheduled-task-monitoring.md) |
| `instrument.views` | `TELEMETRY_INSTRUMENT_VIEWS` | `true` — nested render spans per Blade/PHP view/partial/component (detail-marked); `view.render.count` tally on the root span |
| `instrument.session` | `TELEMETRY_INSTRUMENT_SESSION` | `true` — `session.driver` + `session.hash` (truncated sha256, never the raw id) on request spans; journey queries via TraceQL |
| `instrument.cache` | `TELEMETRY_INSTRUMENT_CACHE` | `false` — cache.operations counters (hit/miss/write/forget) |
| `instrument.cache_spans` | `TELEMETRY_INSTRUMENT_CACHE_SPANS` | `false` — timeline spans per cache op with key/store/duration |
| `instrument.cache_ignore_stores` | — | `[]` — stores never recorded (counters or spans); key-level control via `Telemetry::classifyCacheKeysUsing()` |
| `instrument.mail` | `TELEMETRY_INSTRUMENT_MAIL` | `true` — mail.send spans + `mail.sent` / `mail.failed` counters; a send the transport refuses ends its span as an error with the exception |
| `instrument.mail_recipients` | `TELEMETRY_INSTRUMENT_MAIL_RECIPIENTS` | `false` — record who each message went to on its mail.send span (`mail.to`, `mail.cc`, `mail.bcc`, comma-separated, first 50 each), so sends can be found by recipient. Personal data, kept as long as your traces; `redaction.pii`'s email detector redacts them again at flush |
| `instrument.notifications` | `TELEMETRY_INSTRUMENT_NOTIFICATIONS` | `true` — notification.send spans + counters; a failed delivery carries its exception |
| `instrument.http_client` | `TELEMETRY_INSTRUMENT_HTTP_CLIENT` | `true` — outgoing Http-client spans + duration by host/method/status |
| `instrument.http_client_n_plus_one` | `TELEMETRY_INSTRUMENT_HTTP_CLIENT_N_PLUS_ONE` | `true` — flags an N+1 of outgoing calls: one endpoint shape (`{id}` for id-like path segments, query values dropped) called with different URLs one after another within one trace; reads only, pagination and `Http::pool` batches excluded. `http.client.n_plus_one.count` root tally, `http.client.requests.n_plus_one{server.address}` counter, `http.client.n_plus_one_detected` OTLP log event with origin; client spans carry `url.template` + `laravel.http.client.shape`, flagged ones `laravel.http.client.repeat`. See [N+1 outgoing calls](../core-concepts/traces.md#n1-outgoing-calls) |
| `instrument.http_client_n_plus_one_threshold` | `TELEMETRY_INSTRUMENT_HTTP_CLIENT_N_PLUS_ONE_THRESHOLD` | `3` sequential calls before flagging |
| `instrument.http_client_origin` | `TELEMETRY_INSTRUMENT_HTTP_CLIENT_ORIGIN` | `flagged` — `code.*` of the app line that made the call on the call crossing the N+1 threshold; `all` = every client span; `off` |
| `instrument.exceptions` | `TELEMETRY_INSTRUMENT_EXCEPTIONS` | `true` — `exceptions.reported` counter + a structured, fingerprinted exception record (OTLP log) on every `report()`, incl. handled ones |
| `instrument.exception_source` | `TELEMETRY_INSTRUMENT_EXCEPTION_SOURCE` | `false` — attach the source lines around the throw site (`exception.source`); reads the file, so opt-in |
| `instrument.exception_arguments` | `TELEMETRY_INSTRUMENT_EXCEPTION_ARGUMENTS` | `false` — bounded named stack arguments in `exception.chain`, redacted before buffering; also requires PHP `zend.exception_ignore_args=0` and the allowlist below. See [Exception arguments](../core-concepts/traces.md#opt-in-exception-arguments) |
| `instrument.exception_argument_allowlist` | — | `[]` — exact PHP parameter names without `$`, across all resolvable callables; no wildcards. Sensitive parameters and credential rules always win |
| `instrument.pennant` | `TELEMETRY_INSTRUMENT_PENNANT` | `true` — `feature.checks{feature,result}` + `feature.unknown{feature}` via `laravel/pennant`'s own events, plus a `feature.unknown` event (`feature_flag.key`) once per feature per trace; auto-activates when the package is installed |
| `instrument.horizon` | `TELEMETRY_INSTRUMENT_HORIZON` | `true` — supervisor/master state, long-wait detection, process restarts and OOM via `laravel/horizon`'s own events; auto-activates when installed. Job-level tracing already works without this |
| `instrument.reverb` | `TELEMETRY_INSTRUMENT_REVERB` | `true` — `reverb.messages{direction}`, `reverb.channels{event,type}`, `reverb.connections.pruned` via `laravel/reverb`'s own events, plus live occupancy (`reverb.connections.active`, `reverb.channels.subscribers{type}`) sampled every 15s off message/connection traffic. Auto-activates when installed. Channel names and connection ids are never used as labels |
| `instrument.ai` | `TELEMETRY_INSTRUMENT_AI` | `true` — OpenTelemetry GenAI spans and metrics for `laravel/ai` (the official Laravel AI SDK) via its own events: `invoke_agent {agent}` → `chat {model}` / `execute_tool {tool}`, `embeddings {model}`, plus `gen_ai.client.operation.duration` and `gen_ai.client.token.usage{gen_ai.token.type}`. Auto-activates when installed. See [Cookbook: Laravel AI SDK](../cookbook/laravel-ai.md) |
| `instrument.ai_content` | `TELEMETRY_INSTRUMENT_AI_CONTENT` | `false` — also record prompts, completions, system instructions and tool arguments/results (`gen_ai.input.messages`, `gen_ai.output.messages`, `gen_ai.system_instructions`, `gen_ai.tool.call.arguments`/`.result`). User data: opt-in, and still redacted at flush |
| `instrument.ai_pricing.currency` | `TELEMETRY_AI_CURRENCY` | `USD` — the currency of the prices below; the unit of `gen_ai.client.cost` |
| `instrument.ai_pricing.models` | — | `[]` — your model prices per 1M tokens (`input`, `output`, `cache_read`, `cache_write`), keyed by model or `provider/model`, `*` allowed. Priced calls get `gen_ai.usage.cost` and the `gen_ai.client.cost` counter. See [Laravel AI SDK → Costs](../cookbook/laravel-ai.md#costs) |
| `instrument.ai_metric_labels` | — | `[]` — `Telemetry::context()` keys added as labels on the `gen_ai.client.*` metrics. Bounded values only (plan, region), never ids |
| `instrument.ai_usage_events` | `TELEMETRY_INSTRUMENT_AI_USAGE_EVENTS` | `false` — one `gen_ai.client.inference.operation.details` log record per model call (tokens, cost, models, `user.id`, context dimensions; never content) for exact per-user/tenant totals in the log backend |
| `instrument.ai_content_max_bytes` | `TELEMETRY_INSTRUMENT_AI_CONTENT_MAX_BYTES` | `2048` — byte budget per captured content attribute, shared across the messages it carries and cut on UTF-8 boundaries so the JSON stays valid (minimum 256). Keep it under `redaction.max_value_length` |
| `instrument.inertia` | `TELEMETRY_INSTRUMENT_INERTIA` | `true` — `inertia.request` span attribute from the `X-Inertia` header, plus `inertia.version_mismatches` counter + `inertia.version_mismatch` span attribute when the response carries `X-Inertia-Location` (Inertia forcing a full reload after an asset-version bump). Pure response inspection — no `inertiajs/inertia-laravel` dependency needed |
| `instrument.rate_limiting` | `TELEMETRY_INSTRUMENT_RATE_LIMITING` | `true` — `rate_limit.exceeded{limiter}` counter from a 429 response, the driver-agnostic signal (Laravel's `RateLimiter` fires no event). Labeled by the `throttle:<name>` route middleware's limiter name when present, `default` for an inline `throttle:60,1` spec, `unknown` with no throttle middleware at all |
| `instrument.baggage` | `TELEMETRY_INSTRUMENT_BAGGAGE` | `true` — inherit the caller's `Telemetry::context()` dimensions from an incoming W3C `baggage` header (traceparent's standard sibling). Gated on `traces.continue_incoming` too, since baggage is caller-supplied, unvalidated data. Outbound: `Http::withTraceparent()` attaches both headers |
| `instrument.livewire` | `TELEMETRY_INSTRUMENT_LIVEWIRE` | `true` — Livewire component lifecycle via `livewire/livewire`'s own `ComponentHook` API, auto-activates when installed. `livewire.components.mounted`/`.hydrated` counters (mount/hydrate have no "after" phase in that API, so they're counted, not timed); `livewire.render`/`.update`/`.call` detail spans (these DO wrap the real work) carrying `livewire.component` + `livewire.property`/`.method`. The request middleware also names Livewire update requests after their component — `livewire:{component}` (`livewire:batch` for multi-component batches) becomes the span name and `http.route` label, with the component list on the root span as `livewire.components` |
| `instrument.native_screens` | `TELEMETRY_INSTRUMENT_NATIVE_SCREENS` | `true` — NativePHP for Mobile v4 screens, in two halves. **Automatic:** `screen.view` events, `screen.views` counter and `screen.view.duration` histogram, driven by the upstream `Native\Mobile\Events\Screen\*` lifecycle events on `nativephp/mobile` ^4.1, behind a `class_exists` guard — 4.0.x never arms them. **Opt-in:** `screen.interaction`/`screen.native_event` spans carrying `screen.name` + `screen.event.type`, plus `screen.interaction.duration{screen,type}` and `screen.interactions.failed`, which need the app to forward `dispatch()`/`dispatchNativeEvent()` from a `NativeComponent` base class — upstream announces no interaction, and that is exactly where the flush has to happen because the runloop holds one request open for the whole screen. See the [NativePHP cookbook](../cookbook/nativephp.md) |
| `instrument.broadcasting` | `TELEMETRY_INSTRUMENT_BROADCASTING` | `true` — `broadcast.count` root-span tally + a `broadcast {event}` detail span per `Broadcaster::broadcast()` call, driver-agnostic (Pusher, Ably, Reverb, Redis, Log, …) via a `Factory`/`Broadcaster` decorator. Carries `broadcasting.driver`, `broadcasting.event`, `broadcasting.channel.count` and a bounded `broadcasting.channels` shape (`public`/`private`/`presence`) — never raw channel names. Reverb's own richer connection/channel-occupancy metrics (`instrument.reverb`) are separate and unaffected |
| `instrument.filesystem` | `TELEMETRY_INSTRUMENT_FILESYSTEM` | `true` — `storage.operations{disk,operation}` counter + a `storage {operation}` detail span per disk operation (put, get, delete, copy, move, …), driver-agnostic (local, S3, whatever Flysystem supports) via a `Factory`/`Filesystem` decorator. Instruments both `Storage::disk('x')->put(...)` and the `Storage::put(...)` default-disk shorthand. Paths are safe on spans (per-occurrence) but never metric labels — same rule as query text. An instrumented disk is a real `Illuminate\Filesystem\FilesystemAdapter`, so code that type-hints the concrete adapter rather than the contract (Statamic's imaging, for one) keeps working |
| `instrument.filesystem_ignore_disks` | — | `[]` — disks left entirely uninstrumented, by name. An instrumented disk satisfies `instanceof FilesystemAdapter`, but PHP cannot choose a parent class at runtime, so it can never BE an adapter *subclass* (`AwsS3V3Adapter`, or a package's own). List a disk here if something type-hints the exact subclass and breaks |
| `queue.propagate` | `TELEMETRY_QUEUE_PROPAGATE` | `true` |
| `queue.retry_link_store` | `TELEMETRY_QUEUE_RETRY_LINK_STORE` | `null` — the app's default cache store |
| `queue.retry_link_ttl` | `TELEMETRY_QUEUE_RETRY_LINK_TTL` | `86400` seconds |
| `queue.linked_traces` | — | `[]` — job, listener, mailable or notification classes (or parents/interfaces of them) that start a new trace linked to the dispatching span, like implementing `Contracts\StartsLinkedTrace`. Sync jobs ignore it |

## Host & process monitor

| Key | Env | Default |
|---|---|---|
| `monitor.interval` | `TELEMETRY_MONITOR_INTERVAL` | `15` s (daemon mode) |
| `monitor.processes` | — | `[]` — name => pgrep pattern (e.g. `'reverb' => 'reverb:start'`) |

`telemetry:monitor --once` from the scheduler (cron mode) or without
`--once` under supervisor (daemon mode). Queue workers additionally
self-report `queue.worker.memory.{php,rss}{queue} (By)` as a histogram after every job —
no monitor required for worker leak tracking.

## Profiling

| Key | Env | Default |
|---|---|---|
| `profiling.period` | `TELEMETRY_PROFILING_PERIOD` | `0.001` s sampling interval (excimer only — the native profiler uses `native.period_us`) |
| `profiling.min_duration_ms` | `TELEMETRY_PROFILING_MIN_DURATION_MS` | `500` — only slower requests/jobs keep their profile (tail-based, like `traces.details.slow_request_ms`). Shared by both profilers |
| `profiling.top_functions` | `TELEMETRY_PROFILING_TOP_FUNCTIONS` | `20` functions kept per profile |

Two profilers can back this, both optional and both
`extension_loaded()`-guarded everywhere:

- **[cboxdk/telemetry-native](../production/native-runtime.md)**
  (`pie install cboxdk/telemetry-native`) — preferred where installed. Adds
  connection/cURL timing, GC counters and crash records on top of the
  profile, and reports how much of each profile was really sampled.
- **ext-excimer** (`pecl install excimer`) — the fallback, profile only.

Never both at once: two samplers running together mostly measure each
other, so the native one wins when it is available and
`native.profile` is on. Without either, `instrument.profiling` is a silent
no-op; `telemetry:doctor` reports which is active.

Profiling always runs on a sampled trace (the sampling itself keeps the
overhead low and roughly constant), but the result — a bounded "top
functions by sample count" `profile.captured` event — is only kept for
requests/jobs slower than `min_duration_ms`. This is not a full pprof
export; the package has no opinion on a profiling backend.

## Native runtime

| Key | Env | Default |
|---|---|---|
| `native.enabled` | `TELEMETRY_NATIVE` | `true` — master switch; off means no unit of work is ever opened |
| `native.profile` | `TELEMETRY_NATIVE_PROFILE` | `true` — use the native profiler instead of excimer |
| `native.period_us` | `TELEMETRY_NATIVE_PERIOD_US` | `null` — leaves the extension's INI period (1000 µs) alone |
| `native.max_depth` | `TELEMETRY_NATIVE_MAX_DEPTH` | `null` — leaves the extension's INI depth (64 frames) alone |
| `native.stacks` | `TELEMETRY_NATIVE_STACKS` | `false` — the full call tree alongside the top functions |
| `native.max_stack_nodes` | `TELEMETRY_NATIVE_MAX_STACK_NODES` | `2048` |
| `native.operations` | `TELEMETRY_NATIVE_OPERATIONS` | `true` — `pdo.connect.*`/`curl.exec.*` span attributes, `runtime.operations` + `runtime.operation.duration` metrics |
| `native.counters` | `TELEMETRY_NATIVE_COUNTERS` | `true` — `php.gc.runs`/`php.gc.collected` |
| `native.crashes` | `TELEMETRY_NATIVE_CRASHES` | `true` — drain crash records in `telemetry:flush`, report them as `crash.recorded` events |
| `native.crash_max` | `TELEMETRY_NATIVE_CRASH_MAX` | `32` records per drain |
| `native.crash_breadcrumbs` | `TELEMETRY_NATIVE_CRASH_BREADCRUMBS` | `32` breadcrumbs kept per record |
| `native.exclude_commands` | — | `queue:work`, `queue:listen`, `horizon*`, `octane:*`, `schedule:run`, `schedule:work`, `reverb:*` — commands that host their own units of work, matched with `Str::is()` |

See [Native runtime](../production/native-runtime.md) for what each signal
looks like, why units must not nest, and when `cbox_telemetry.auto` is the
right setting.

## Built-in providers

| Key | Env | Default |
|---|---|---|
| `providers.system.enabled` | `TELEMETRY_SYSTEM_METRICS` | `true` |
| `providers.system.cpu_interval` | `TELEMETRY_SYSTEM_CPU_INTERVAL` | `0.1` s (`0` disables CPU utilization) |

The system provider only activates when `cboxdk/system-metrics` is
installed.
