<?php

declare(strict_types=1);

namespace Cbox\Telemetry;

use Cbox\Telemetry\Contracts\Exporter;
use Cbox\Telemetry\Contracts\RedactsTelemetry;
use Cbox\Telemetry\Contracts\TelemetryProvider;
use Cbox\Telemetry\Directives\DirectiveStore;
use Cbox\Telemetry\Events\TelemetryEvent;
use Cbox\Telemetry\Metrics\Instruments\Counter;
use Cbox\Telemetry\Metrics\Instruments\Gauge;
use Cbox\Telemetry\Metrics\Instruments\Histogram;
use Cbox\Telemetry\Metrics\Instruments\Observable;
use Cbox\Telemetry\Metrics\MetricFamily;
use Cbox\Telemetry\Metrics\MetricType;
use Cbox\Telemetry\Metrics\Registry;
use Cbox\Telemetry\Metrics\Stores\BufferedMetricStore;
use Cbox\Telemetry\Support\Cast;
use Cbox\Telemetry\Support\ExportOutcome;
use Cbox\Telemetry\Support\ExportReport;
use Cbox\Telemetry\Support\ExportResult;
use Cbox\Telemetry\Support\FailSafe;
use Cbox\Telemetry\Support\Signal;
use Cbox\Telemetry\Support\TelemetryBatch;
use Cbox\Telemetry\Support\TraceParent;
use Cbox\Telemetry\Tracing\Span;
use Cbox\Telemetry\Tracing\SpanKind;
use Cbox\Telemetry\Tracing\SpanRules;
use Cbox\Telemetry\Tracing\SpanStatus;
use Cbox\Telemetry\Tracing\Tracer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Throwable;
use WeakMap;

/**
 * The telemetry entry point, resolved behind the Telemetry facade.
 *
 * Providers register lazily — only when a consumer (scrape, flush) needs
 * the instruments. Spans and events buffer in memory and flush once at
 * terminate; metrics live in the shared store and are pulled on demand.
 */
class TelemetryManager
{
    /** @var list<TelemetryProvider> */
    private array $pendingProviders = [];

    private int $bootedProviders = 0;

    /** @var list<Exporter> */
    private array $exporters = [];

    /** @var list<TelemetryEvent> */
    private array $events = [];

    private bool $flushing = false;

    private ?Closure $requestLabelResolver = null;

    private ?Closure $userAttributeResolver = null;

    private ?Closure $requestNameResolver = null;

    private ?Closure $routeResolver = null;

    private ?Closure $requestEnricher = null;

    private ?Closure $cacheKeyClassifier = null;

    private ?Closure $httpHostClassifier = null;

    private ?Closure $queueClassifier = null;

    private ?Closure $jobClassifier = null;

    private ?Closure $sessionResolver = null;

    private ?Closure $clientGeoResolver = null;

    /** @var array{id: string, type: string, guard: string|null}|null */
    private ?array $rememberedUser = null;

    /** @var list<string> request-path patterns registered via ignorePaths() */
    private array $ignoredPaths = [];

    /** @var array{0: mixed, 1: mixed, 2: list<string>}|null the config values last normalized, and the merged list */
    private ?array $ignoredPathsCache = null;

    /**
     * @param  array<string, scalar>  $resource
     */
    public function __construct(
        private readonly bool $enabled,
        private readonly Registry $registry,
        private readonly Tracer $tracer,
        private readonly array $resource = [],
        private readonly int $maxBufferedEvents = 5000,
        private readonly bool $tailDetails = false,
        private readonly float $slowRequestMs = 1000.0,
        private readonly float $slowSpanMs = 100.0,
        private readonly ?RedactsTelemetry $redactor = null,
        private readonly bool $selfMetrics = true,
        private readonly ?SpanRules $keepTracesWhen = null,
        private readonly ?SpanRules $keepDetailSpans = null,
    ) {
        // A buffer-cap flush means the trace is pathological — keep every
        // detail for it.
        $this->tracer->onBufferFull(function (): void {
            $this->flush(forceDetails: true);
        });
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /*
    |--------------------------------------------------------------------------
    | Instruments
    |--------------------------------------------------------------------------
    */

    public function counter(string $name, string $description = '', string $unit = ''): Counter
    {
        return $this->registry->counter($name, $description, $unit);
    }

    /**
     * Without a callback: a push gauge (`->set(42)`).
     * With a callback: an observable gauge evaluated at scrape time.
     *
     * @return ($callback is null ? Gauge : Observable)
     */
    public function gauge(
        string $name,
        ?Closure $callback = null,
        string $description = '',
        string $unit = '',
    ): Gauge|Observable {
        return $this->registry->gauge($name, $callback, $description, $unit);
    }

    /**
     * A push instrument of any scalar shape — `gauge()` without a
     * callback, with the instrument type spelled out. Use it when the
     * absolute value you are setting is a sum rather than a level.
     */
    public function pushed(
        string $name,
        MetricType $type = MetricType::Gauge,
        string $description = '',
        string $unit = '',
    ): Gauge {
        return $this->registry->pushed($name, $type, $description, $unit);
    }

    /**
     * An observed reading of any shape — the callback form of `gauge()`,
     * with the instrument type spelled out. Use it when what you are
     * reading is a sum rather than a level: bytes in use add across hosts,
     * a fraction does not.
     */
    public function observable(
        string $name,
        Closure $callback,
        MetricType $type = MetricType::Gauge,
        string $description = '',
        string $unit = '',
    ): Observable {
        return $this->registry->observable($name, $callback, $type, $description, $unit);
    }

    /**
     * @param  list<float>|null  $buckets
     */
    public function histogram(
        string $name,
        ?array $buckets = null,
        string $description = '',
        string $unit = '',
    ): Histogram {
        return $this->registry->histogram($name, $buckets, $description, $unit);
    }

    /*
    |--------------------------------------------------------------------------
    | Spans
    |--------------------------------------------------------------------------
    */

    /**
     * With a callback, measures it inside the span and returns its result;
     * exceptions are recorded and rethrown. Without a callback, returns a
     * started Span you must ->end() yourself.
     *
     * @template T
     *
     * @param  (Closure(Span): T)|null  $callback
     * @param  array<string, scalar|null>  $attributes
     * @return ($callback is null ? Span : T)
     */
    public function span(
        string $name,
        ?Closure $callback = null,
        array $attributes = [],
        SpanKind $kind = SpanKind::Internal,
    ): mixed {
        if ($callback === null) {
            return $this->tracer->startSpan($name, $kind, $attributes);
        }

        return $this->tracer->span($name, $callback, $attributes, $kind);
    }

    /**
     * The innermost open span, or null — also null inside a request whose
     * path is ignored (`instrument.http_ignore_paths`): spans there are
     * context only, never exported, so there is nothing to annotate and no
     * trace id worth stamping on an exception record or a log line.
     */
    public function currentSpan(): ?Span
    {
        return $this->tracer->suppressed() ? null : $this->tracer->currentSpan();
    }

    public function traceId(): ?string
    {
        return $this->tracer->traceId();
    }

    /**
     * The W3C traceparent header value to propagate downstream, or null
     * when no trace is active.
     */
    public function traceparent(): ?string
    {
        return $this->tracer->currentTraceParent()?->toString();
    }

    /**
     * Continue a trace from an incoming W3C traceparent header.
     *
     * With $trustSampling disabled, the caller's ids are kept for
     * correlation but the sampling decision is made locally.
     */
    public function continueTrace(?string $traceparent, bool $trustSampling = true): void
    {
        $parent = TraceParent::parse($traceparent);

        if ($parent !== null) {
            $this->tracer->continueFrom($parent, $trustSampling);
        }
    }

    /**
     * Forget the active trace context (between Octane requests / jobs).
     */
    public function resetContext(): void
    {
        $this->tracer->resetContext();
        $this->rememberedUser = null;
        $this->directiveFacts = [];
        $this->appliedDirectives = [];
        $this->profileRequested = false;
        $this->directiveStore?->forgetLoaded();
    }

    /**
     * Time-limited "record more of this" rules — see Directive.
     */
    public function directives(): DirectiveStore
    {
        return $this->directiveStore ??= new DirectiveStore(static fn () => app('cache')->store());
    }

    public function useDirectives(?DirectiveStore $store, bool $apply = true): void
    {
        $this->directiveStore = $store;
        $this->applyDirectives = $apply && $store !== null;
    }

    /**
     * Facts about the current unit of work, as they become known — the
     * path at request start, the route once matched, the user once
     * authenticated, the job class, context dimensions as they are set.
     * A directive matching them keeps the whole trace (sampling forced
     * on, detail retained) and may ask for a CPU profile.
     *
     * Spans that already ENDED in an unsampled trace before the match are
     * gone; path and job matches apply before any, route and user matches
     * after routing and authentication.
     *
     * @param  array<string, scalar|null>  $facts
     */
    public function applyDirectives(array $facts): void
    {
        if (! $this->enabled || ! $this->applyDirectives || $this->directiveStore === null) {
            return;
        }

        FailSafe::guard(function () use ($facts): void {
            $active = $this->directiveStore?->active() ?? [];

            if ($active === []) {
                return;
            }

            $this->directiveFacts = array_merge($this->directiveFacts, array_filter($facts, static fn ($value): bool => $value !== null && $value !== ''));

            foreach ($active as $directive) {
                if (isset($this->appliedDirectives[$directive->id]) || ! $directive->matches($this->directiveFacts)) {
                    continue;
                }

                $this->appliedDirectives[$directive->id] = true;

                $this->tracer->force();
                // On every span from here, so the tail policy keeps the
                // trace's detail and a reader can see why it was recorded.
                $this->tracer->addContext(['telemetry.directive' => $directive->id]);

                if ($directive->profile && ! $this->profileRequested) {
                    $this->profileRequested = true;

                    if ($this->onProfileRequested !== null) {
                        ($this->onProfileRequested)();
                    }
                }
            }
        });
    }

    public function profilingRequested(): bool
    {
        return $this->profileRequested;
    }

    /**
     * @param  (Closure(): void)|null  $callback  starts a profiler for the current unit of work, if it can
     */
    public function onProfileRequested(?Closure $callback): void
    {
        $this->onProfileRequested = $callback;
    }

    /**
     * Remember the identity that authenticated during THIS request — the
     * Login event fires on the login POST itself, before the request
     * span's user attribution runs, and Logout empties the guard before
     * terminate. Without this, exactly those two request types would be
     * anonymous.
     *
     * @param  array{id: string, type: string, guard: string|null}  $identity
     */
    public function rememberAuthenticatedUser(array $identity): void
    {
        $this->rememberedUser = $identity;
    }

    /**
     * @internal used by the request middleware as a fallback
     *
     * @return array{id: string, type: string, guard: string|null}|null
     */
    public function rememberedAuthenticatedUser(): ?array
    {
        return $this->rememberedUser;
    }

    /**
     * Publish the trace id to the wider ecosystem so error trackers and
     * logs can correlate back to the trace:
     *
     * - Laravel's Context facade (`trace_id`) — picked up automatically
     *   by sentry-laravel (>= 4.x), Flare and every log channel.
     * - An explicit Sentry scope tag when the SDK is installed, so the
     *   issue page shows trace_id even on older SDK versions.
     *
     * Called by the request/job/task instrumentation at trace start.
     */
    public function publishTraceContext(): void
    {
        if (! $this->enabled || ! config('telemetry.traces.share_context', true)) {
            return;
        }

        $traceId = $this->tracer->traceId();

        if ($traceId === null) {
            return;
        }

        FailSafe::guard(function () use ($traceId) {
            if (class_exists(Context::class)) {
                Context::add('trace_id', $traceId);
            }

            if (function_exists('\Sentry\configureScope')) {
                \Sentry\configureScope(function ($scope) use ($traceId): void {
                    $scope->setTag('trace_id', $traceId);
                });
            }
        });
    }

    /**
     * Add custom dimensions (team, tenant, plan, …) that merge into every
     * span, event and telemetry-channel log record for the rest of the
     * request/job — and travel with dispatched jobs:
     *
     *     Telemetry::context(['team.id' => $team->id, 'plan' => $plan]);
     *
     * Traces/events/logs only — never metric labels (cardinality safety);
     * use labelRequestsUsing() for bounded metric dimensions.
     *
     * A null value REMOVES the dimension, so mirroring an optional value needs
     * no filtering at the call site and a dimension can be cleared without
     * resetContext():
     *
     *     Telemetry::context(['tenant.id' => $tenant?->id]);
     *
     * @param  array<string, scalar|null>  $attributes
     */
    public function context(array $attributes): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->tracer->addContext($attributes);

        if ($this->applyDirectives) {
            $facts = [];

            foreach ($attributes as $key => $value) {
                if ($value !== null) {
                    $facts['context:'.$key] = $value;
                }
            }

            $this->applyDirectives($facts);
        }
    }

    /**
     * Re-decide sampling for the active trace from application code —
     * the `Sample` middleware's decision, where a route is the wrong place
     * to make it:
     *
     *     if ($request->user()?->isAdmin()) {
     *         Telemetry::sample(true);   // keep every admin trace
     *     }
     *     Telemetry::sample(0.01);       // or a rate
     *
     * Applies to the whole active trace from here on, the open root span
     * included. Error spans still escape sampling when
     * `traces.always_sample_errors` is on.
     */
    public function sample(bool|float $decision): void
    {
        if (! $this->enabled) {
            return;
        }

        FailSafe::guard(fn () => is_bool($decision)
            ? $this->tracer->resample($decision)
            : $this->tracer->resampleAt($decision));
    }

    /**
     * Opt in to reading Laravel's own `Context` repository — what the app
     * put there with `Context::add()` — onto root spans, log records and
     * exception records as `laravel.context.*`. Hidden context
     * (`addHidden`) is never read: hiding it is the app saying so.
     *
     * Not the same as Telemetry::context(): that is the package's own
     * dimension set, deliberately small. Laravel's Context is whatever the
     * app keeps there, so it is limited to the listed keys (empty = all),
     * to MAX_LARAVEL_CONTEXT_KEYS of them, and stays off metric labels.
     *
     * @param  list<string>  $only
     */
    public function captureLaravelContext(array $only = []): void
    {
        $this->laravelContextKeys = $only;
        $this->tracer->enrichRootWith(fn (): array => $this->laravelContextAttributes());
    }

    /**
     * @return array<string, scalar|null>
     */
    public function laravelContextAttributes(): array
    {
        $keys = $this->laravelContextKeys;

        if ($keys === null || ! class_exists(Context::class)) {
            return [];
        }

        return FailSafe::guard(function () use ($keys): array {
            $values = Context::all();

            // Ours — the trace id is already on everything.
            unset($values['trace_id']);

            if ($keys !== []) {
                $values = array_intersect_key($values, array_flip($keys));
            }

            $attributes = [];

            foreach (array_slice($values, 0, self::MAX_LARAVEL_CONTEXT_KEYS, true) as $key => $value) {
                $name = 'laravel.context.'.trim(Cast::string(preg_replace('/[^a-z0-9._]+/', '_', Str::snake(Cast::string($key)))), '_');

                if ($value === null || is_scalar($value)) {
                    $attributes[$name] = $value;

                    continue;
                }

                // Redacted BEFORE encoding — see TelemetryLogHandler.
                $value = is_array($value) ? $this->redactStructure($value) : $value;
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);

                $attributes[$name] = $encoded === false ? get_debug_type($value) : $encoded;
            }

            return $attributes;
        }) ?? [];
    }

    /**
     * @return array<string, scalar>
     */
    public function contextAttributes(): array
    {
        return $this->tracer->contextAttributes();
    }

    /**
     * Context as it was when a unit of work failed, keyed by the throwable it
     * belongs to.
     *
     * @var WeakMap<Throwable, array<string, scalar|null>>|null
     */
    private ?WeakMap $failureContext = null;

    /** Laravel Context keys read per record — a ceiling, not a target. */
    private const MAX_LARAVEL_CONTEXT_KEYS = 32;

    private ?DirectiveStore $directiveStore = null;

    private bool $applyDirectives = false;

    /** @var array<string, scalar> */
    private array $directiveFacts = [];

    /** @var array<string, true> directive ids already applied to this unit of work */
    private array $appliedDirectives = [];

    private bool $profileRequested = false;

    /** @var (Closure(): void)|null */
    private ?Closure $onProfileRequested = null;

    /** @var list<string>|null null = Laravel Context is not read */
    private ?array $laravelContextKeys = null;

    /**
     * Keep the current dimensions for whoever reports THIS throwable.
     *
     * A queue worker tears the job down before the exception reaches the
     * handler: Laravel dispatches JobFailed (or JobReleasedAfterException)
     * from inside Worker::handleJobException(), and only rethrows afterwards,
     * so by the time report() runs the job's context is gone and the error
     * record cannot say whose failure it was.
     *
     * Keyed by the throwable, because "the next exception to be reported" is
     * not the same thing as "this exception". A listener on the same failure
     * — a notification that itself fails, say — reports first and would
     * otherwise collect a tenant that was never its own, while the failure it
     * belongs to gets none.
     *
     * A snapshot rather than leaving the live context alive, because "alive"
     * means every later span, log, event and outgoing baggage header in that
     * worker process inherits a dead job's tenant.
     *
     * @param  array<string, scalar|null>  $attributes
     */
    public function rememberFailureContext(Throwable $e, array $attributes): void
    {
        $this->failureContext ??= new WeakMap;

        $this->failureContext[$e] = $attributes;
    }

    /**
     * The snapshot for this throwable, if one was taken. Nothing has to clear
     * it — the WeakMap holds no reference of its own, so an entry dies with
     * the exception it describes, which is why this reads rather than takes.
     *
     * The `previous` chain is walked because the throwable that reaches the
     * handler is not always the one the queue listener saw: an app that
     * registers an exception mapper (`Handler::map()`) has its replacement
     * reported instead, with the original kept as `previous`. Bounded, so a
     * deep or self-referential chain cannot spin here.
     *
     * @return array<string, scalar|null>
     */
    public function failureContextFor(Throwable $e): array
    {
        if ($this->failureContext === null) {
            return [];
        }

        $seen = 0;

        for ($current = $e; $current !== null && $seen < 16; $current = $current->getPrevious(), $seen++) {
            $context = $this->failureContext[$current] ?? null;

            if (is_array($context)) {
                return $context;
            }
        }

        return [];
    }

    /**
     * Name request root spans yourself — essential behind catch-all
     * routes (Statamic, wildcard APIs) where the route pattern names
     * every request identically. Return null to keep the default
     * "METHOD /route/{pattern}" name. Keep names BOUNDED — never ids:
     *
     *     Telemetry::nameRequestsUsing(function ($request, $response) {
     *         $entry = $request->attributes->get('statamic.entry');
     *
     *         return $entry ? 'GET entry:'.$entry->collectionHandle() : null;
     *     });
     *
     * A span renamed explicitly during the request (updateName) always
     * wins over both this resolver and the default.
     *
     * @param  (Closure(mixed, mixed): ?string)|null  $resolver
     */
    public function nameRequestsUsing(?Closure $resolver): void
    {
        $this->requestNameResolver = $resolver;
    }

    /**
     * @internal used by the request middleware
     */
    public function resolveRequestName(mixed $request, mixed $response): ?string
    {
        $requestNameResolver = $this->requestNameResolver;

        if ($requestNameResolver === null) {
            return null;
        }

        $name = FailSafe::guard(fn () => $requestNameResolver($request, $response));

        return is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * Supply the logical route identity for catch-all frameworks — a
     * CMS's single "/{segments?}" names every page the same. The return
     * value replaces the `http.route` span attribute AND metric label, so
     * the whole ecosystem — dashboards, route tables, TraceQL — groups by
     * the logical route, not the useless catch-all template. The literal
     * Laravel route template is preserved as the `http.route.template`
     * attribute.
     *
     * MUST be bounded: `http.route` is a metric label, so return a value
     * from a fixed, small set (a content type, a collection), never an id
     * or slug. Return null to keep the literal route template. This is the
     * route counterpart to nameRequestsUsing (which shapes the span name);
     * an instrumentation for a catch-all framework typically sets both.
     *
     *     Telemetry::resolveRouteUsing(function ($request, $response) {
     *         $entry = $request->attributes->get('statamic.entry');
     *
     *         return $entry ? 'entry:'.$entry->collectionHandle() : null;
     *     });
     *
     * @param  (Closure(mixed, mixed): ?string)|null  $resolver
     */
    public function resolveRouteUsing(?Closure $resolver): void
    {
        $this->routeResolver = $resolver;
    }

    /**
     * @internal used by the request middleware
     */
    public function resolveRoute(mixed $request, mixed $response): ?string
    {
        $routeResolver = $this->routeResolver;

        if ($routeResolver === null) {
            return null;
        }

        $route = FailSafe::guard(fn () => $routeResolver($request, $response));

        return is_string($route) && $route !== '' ? $route : null;
    }

    /**
     * Add attributes to the request root span at terminate — the
     * response is final, so status-dependent enrichment works:
     *
     *     Telemetry::enrichRequestsUsing(fn ($request, $response) => [
     *         'statamic.static_cache' => $response->headers->get('X-Statamic-Cache', 'miss'),
     *     ]);
     *
     * Runs before the tail-detail decision and the redaction engine.
     *
     * @param  (Closure(mixed, mixed): array<string, scalar|null>)|null  $resolver
     */
    public function enrichRequestsUsing(?Closure $resolver): void
    {
        $this->requestEnricher = $resolver;
    }

    /**
     * @internal used by the request middleware
     *
     * @return array<string, scalar|null>
     */
    public function resolveRequestEnrichment(mixed $request, mixed $response): array
    {
        $requestEnricher = $this->requestEnricher;

        if ($requestEnricher === null) {
            return [];
        }

        return FailSafe::guard(fn (): array => $requestEnricher($request, $response)) ?? [];
    }

    /**
     * Classify cache keys into bounded groups — or drop them. With a
     * classifier registered, every recorded cache operation carries the
     * returned group (counter label `key_group`, span attribute
     * `cache.key.group`); returning null drops the operation entirely.
     * This is how a Stache-heavy CMS turns thousands of raw keys into
     * "stache.index" instead of flooding the timeline:
     *
     *     Telemetry::classifyCacheKeysUsing(function (string $store, string $key) {
     *         return str_starts_with($key, 'stache::') ? 'stache' : 'app';
     *     });
     *
     * @param  (Closure(string, string): ?string)|null  $classifier
     */
    public function classifyCacheKeysUsing(?Closure $classifier): void
    {
        $this->cacheKeyClassifier = $classifier;
    }

    /**
     * @internal used by the cache instrumentation
     */
    public function hasCacheKeyClassifier(): bool
    {
        return $this->cacheKeyClassifier !== null;
    }

    /**
     * @internal used by the cache instrumentation
     */
    public function classifyCacheKey(string $store, string $key): ?string
    {
        $cacheKeyClassifier = $this->cacheKeyClassifier;

        if ($cacheKeyClassifier === null) {
            return null;
        }

        $group = FailSafe::guard(fn () => $cacheKeyClassifier($store, $key));

        return is_string($group) ? $group : null;
    }

    /**
     * Classify outgoing HTTP hosts into bounded groups — or drop them from
     * the metrics. `server.address` is a metric label on
     * http.client.request.duration and http.client.connection_failures, so
     * an app that calls a host the USER supplied — an OAuth issuer pasted
     * into a form, a customer webhook, a tenant's own API — grows a
     * permanent series per hostname, and the connection-failure counter
     * grows one even for hosts that never answered.
     *
     *     Telemetry::classifyHttpHostsUsing(function (string $host) {
     *         return str_ends_with($host, '.stripe.com') ? 'stripe' : 'other';
     *     });
     *
     * The returned group replaces `server.address` on the METRICS only;
     * spans keep the real hostname, because per-occurrence it costs
     * nothing and it is what you need when reading a trace. Returning null
     * drops the metrics for that host entirely, span still recorded.
     *
     * @param  (Closure(string): ?string)|null  $classifier
     */
    public function classifyHttpHostsUsing(?Closure $classifier): void
    {
        $this->httpHostClassifier = $classifier;
    }

    /**
     * @internal used by the http-client instrumentation
     *
     * @return array{0: bool, 1: string} [record, label]
     */
    public function classifyHttpHost(string $host): array
    {
        $httpHostClassifier = $this->httpHostClassifier;

        if ($httpHostClassifier === null) {
            return [true, $host];
        }

        $group = FailSafe::guard(fn () => $httpHostClassifier($host));

        return is_string($group) && $group !== '' ? [true, $group] : [false, $host];
    }

    /**
     * Classify queue names into bounded groups — or drop them from the
     * metrics.
     *
     * `queue` is a label on every queue metric this package emits, and
     * Laravel lets an application name a queue at dispatch time:
     * `->onQueue("tenant-{$id}")` is an ordinary thing to write and a
     * permanent series per tenant on half a dozen metrics, several of
     * them histograms. On a platform with thousands of tenants that is
     * not a slow dashboard, it is the metrics backend falling over.
     *
     *     Telemetry::classifyQueuesUsing(function (string $queue) {
     *         return str_starts_with($queue, 'tenant-') ? 'tenant' : $queue;
     *     });
     *
     * The group replaces `queue` on the METRICS only; spans keep the
     * real name, because per-occurrence it costs nothing and it is what
     * you need when reading one.
     *
     * Unlike the host classifier this one cannot drop a series — it
     * collapses to `other` instead. Dropping an outgoing host is
     * reasonable because you may genuinely not care about a customer's
     * webhook endpoint; dropping a queue would silently remove work the
     * application actually did from its own throughput numbers.
     *
     * @param  (Closure(string): ?string)|null  $classifier
     */
    public function classifyQueuesUsing(?Closure $classifier): void
    {
        $this->queueClassifier = $classifier;
    }

    /**
     * @internal used by the queue instrumentation
     */
    /**
     * Group job names before they become a metric label.
     *
     * `job.name` comes from the payload's displayName, which Laravel
     * lets a job set for itself — and a job that names itself after
     * what it is working on ("SyncTenant tenant-4812") is one
     * permanent series per tenant on several histograms. The class
     * name is bounded by the code and needs nothing; a displayName
     * built at dispatch is bounded only by the application's
     * discipline, and this is where it gets some.
     *
     *     Telemetry::classifyJobsUsing(fn (string $job) => Str::before($job, ' '));
     *
     * @param  (Closure(string): ?string)|null  $classifier
     */
    public function classifyJobsUsing(?Closure $classifier): void
    {
        $this->jobClassifier = $classifier;
    }

    public function classifyJob(?string $job): string
    {
        $job ??= 'unknown';

        $jobClassifier = $this->jobClassifier;

        if ($jobClassifier === null) {
            return $job;
        }

        $group = FailSafe::guard(fn () => $jobClassifier($job));

        return is_string($group) && $group !== '' ? $group : 'other';
    }

    public function classifyQueue(?string $queue): string
    {
        $queue ??= 'default';

        $queueClassifier = $this->queueClassifier;

        if ($queueClassifier === null) {
            return $queue;
        }

        $group = FailSafe::guard(fn () => $queueClassifier($queue));

        return is_string($group) && $group !== '' ? $group : 'other';
    }

    /**
     * Add BOUNDED extra labels (plan, tier, team — never ids with
     * unbounded cardinality) to the http.server.request.duration metric:
     *
     *     Telemetry::labelRequestsUsing(fn ($request) => [
     *         'plan' => $request->user()?->plan ?? 'guest',
     *     ]);
     *
     * Enables p95/p99 per plan/team in PromQL.
     *
     * @param  (Closure(Request): array<string, scalar|null>)|null  $resolver
     */
    public function labelRequestsUsing(?Closure $resolver): void
    {
        $this->requestLabelResolver = $resolver;
    }

    /**
     * @internal used by the request middleware
     *
     * @return array<string, scalar|null>
     */
    public function resolveRequestLabels(mixed $request): array
    {
        $requestLabelResolver = $this->requestLabelResolver;

        if ($requestLabelResolver === null) {
            return [];
        }

        return FailSafe::guard(fn (): array => $requestLabelResolver($request)) ?? [];
    }

    /**
     * Skip HTTP request instrumentation for these paths — no server span,
     * no http.server.* metrics, no analytics page view, and no trace for
     * anything that runs inside the request. For packages that mount their
     * own routes (a dashboard, a health probe) and would otherwise drown
     * the host's real traffic:
     *
     *     Telemetry::ignorePaths(['telemetry-ui', 'telemetry-ui/*']);
     *
     * Patterns are Str::is() globs matched against the request path
     * WITHOUT its leading slash ("health", "horizon*", "api/internal/*");
     * "/" matches the site root. Merged with `instrument.http_ignore_paths`
     * from config. Data only: call it from a service provider's boot(),
     * nothing is resolved or matched until a request arrives.
     *
     * @param  string|list<string>  $patterns
     */
    public function ignorePaths(string|array $patterns): void
    {
        foreach ((array) $patterns as $pattern) {
            $normalized = self::normalizePathPattern($pattern);

            if ($normalized !== null && ! in_array($normalized, $this->ignoredPaths, true)) {
                $this->ignoredPaths[] = $normalized;
            }
        }

        $this->ignoredPathsCache = null;
    }

    /**
     * Every ignored-path pattern in force: config first, then this
     * package's own routes (the scrape endpoints, the browser ingest and
     * its asset, the source map upload — unless
     * `instrument.http_ignore_own_routes` is off), then the ones
     * registered with ignorePaths().
     *
     * @return list<string>
     */
    public function ignoredPaths(): array
    {
        $configured = config('telemetry.instrument.http_ignore_paths', []);

        // Written by the service provider as it registers each of the
        // package's own routes, from that route's configured path.
        $own = config('telemetry.instrument.http_ignore_own_routes', true)
            ? config('telemetry.instrument.http_own_route_paths', [])
            : [];

        // Normalized once per distinct pair of config values, not once per
        // request.
        if ($this->ignoredPathsCache !== null
            && $this->ignoredPathsCache[0] === $configured
            && $this->ignoredPathsCache[1] === $own) {
            return $this->ignoredPathsCache[2];
        }

        $patterns = [];

        foreach ([$configured, $own] as $source) {
            foreach (is_array($source) ? $source : [$source] as $pattern) {
                $normalized = is_string($pattern) ? self::normalizePathPattern($pattern) : null;

                if ($normalized !== null) {
                    $patterns[] = $normalized;
                }
            }
        }

        $merged = array_values(array_unique([...$patterns, ...$this->ignoredPaths]));

        $this->ignoredPathsCache = [$configured, $own, $merged];

        return $merged;
    }

    /**
     * Whether requests to this path are left uninstrumented.
     *
     * @param  string  $path  as Request::path() returns it — no leading slash, "/" for the root
     */
    public function ignoresPath(string $path): bool
    {
        $patterns = $this->ignoredPaths();

        if ($patterns === []) {
            return false;
        }

        $path = $path === '/' ? '/' : trim($path, '/');

        return Str::is($patterns, $path === '' ? '/' : $path);
    }

    private static function normalizePathPattern(string $pattern): ?string
    {
        $pattern = trim($pattern);

        if ($pattern === '') {
            return null;
        }

        $trimmed = trim($pattern, '/');

        return $trimmed === '' ? '/' : $trimmed;
    }

    /**
     * Opt in to richer user attribution on request spans (PII is off by
     * default — only user.id/type/guard ship out of the box). The
     * resolver receives the user AND the guard that authenticated, so
     * multi-guard apps can attribute per model:
     *
     *     Telemetry::resolveUserUsing(fn ($user, ?string $guard) => [
     *         'user.plan' => $user->plan,
     *     ]);
     *
     * @param  (Closure(mixed, ?string): array<string, scalar|null>)|null  $resolver
     */
    public function resolveUserUsing(?Closure $resolver): void
    {
        $this->userAttributeResolver = $resolver;
    }

    /**
     * Register a custom redaction hook, run after the built-in key and
     * pattern strategies on every string attribute at flush time:
     *
     *     Telemetry::redactUsing(function (string $key, string $value) {
     *         return str_contains($key, 'cpr') ? '[REDACTED]' : null;
     *     });
     *
     * Return a replacement string, or null to keep the value.
     *
     * @param  (Closure(string, string): ?string)|null  $hook
     */
    public function redactUsing(?Closure $hook): void
    {
        $this->redactor?->redactUsing($hook);
    }

    /**
     * Redact the values of sensitive keys in a structure before it is flattened.
     *
     * For a caller that still holds the array — the log channel encodes a
     * non-scalar context value to JSON, and once encoded there is nothing left
     * for key-based redaction to recognise. Returns the structure unchanged
     * when redaction is off or no redactor is configured.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function redactStructure(array $values): array
    {
        if ($this->redactor === null) {
            return $values;
        }

        return FailSafe::guard(fn (): array => $this->redactor->redactStructure($values)) ?? $values;
    }

    /**
     * @internal used by the request middleware
     *
     * @return array<string, scalar|null>
     */
    public function resolveUserAttributes(mixed $user, ?string $guard = null): array
    {
        $userAttributeResolver = $this->userAttributeResolver;

        if ($userAttributeResolver === null) {
            return [];
        }

        return FailSafe::guard(fn (): array => $userAttributeResolver($user, $guard)) ?? [];
    }

    /**
     * Override how the analytics `session.id` (the shared visit key across
     * browser + server) is derived from the request. The built-in default
     * is a cookieless, daily-rotating salted hash; a hook lets you source it
     * from Cloudflare (e.g. `CF-Ray`), a first-party cookie, or your own
     * logic:
     *
     *     Telemetry::resolveSessionUsing(fn ($request) =>
     *         $request->header('CF-Ray') ?: $request->cookie('visit'));
     *
     * Return null to fall back to the cookieless default.
     *
     * @param  (Closure(Request): ?string)|null  $resolver
     */
    public function resolveSessionUsing(?Closure $resolver): void
    {
        $this->sessionResolver = $resolver;
    }

    /**
     * @internal used by the request middleware / browser snippet
     */
    public function resolveSessionId(Request $request): ?string
    {
        $sessionResolver = $this->sessionResolver;

        if ($sessionResolver === null) {
            return null;
        }

        $id = FailSafe::guard(fn (): ?string => $sessionResolver($request));

        return ($id === null || $id === '') ? null : $id;
    }

    /**
     * Provide `geo.*` for the request span and analytics events —
     * e.g. from Cloudflare's edge headers, so no geo database is needed:
     *
     *     Telemetry::resolveClientGeoUsing(
     *         fn ($request) => CloudflareHeaders::geo($request)
     *     );
     *
     * Rolling your own: an ISO 3166-2 region is country + region CODE, not
     * CF-Region (a NAME), and a missing code must not mint "US-". Return an
     * EMPTY array when the edge gave you nothing — a non-empty result wins
     * outright and suppresses the built-in resolvers, MaxMind included.
     *
     * @param  (Closure(Request): array<string, scalar|null>)|null  $resolver
     */
    public function resolveClientGeoUsing(?Closure $resolver): void
    {
        $this->clientGeoResolver = $resolver;
    }

    /**
     * @internal used by the request middleware
     *
     * @return array<string, scalar|null>
     */
    public function resolveClientGeo(Request $request): array
    {
        $clientGeoResolver = $this->clientGeoResolver;

        if ($clientGeoResolver === null) {
            return [];
        }

        return FailSafe::guard(fn (): array => $clientGeoResolver($request)) ?? [];
    }

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    */

    /**
     * Emit a structured event, correlated to the active trace.
     *
     * @param  array<string, scalar|null>  $attributes
     */
    public function event(string $name, array $attributes = []): void
    {
        $span = $this->currentSpan();

        $this->recordEvent(new TelemetryEvent(
            name: $name,
            timeUnixNano: (int) (microtime(true) * 1e9),
            // Ambient context dimensions ride along; explicit wins.
            attributes: [...$this->tracer->contextAttributes(), ...$attributes],
            traceId: $span->traceId ?? $this->tracer->traceId(),
            spanId: $span?->spanId,
        ));
    }

    /**
     * Buffer a pre-built event (used by the `telemetry` log channel).
     *
     * Events emitted while a flush is exporting are dropped — a failing
     * exporter that logs through the telemetry channel must not feed
     * itself.
     */
    public function recordEvent(TelemetryEvent $event): void
    {
        if (! $this->enabled || $this->flushing) {
            return;
        }

        $this->events[] = $event;

        // Cap like the span buffer — long-running workers must not grow
        // memory without bound.
        if (count($this->events) >= $this->maxBufferedEvents) {
            $this->flush();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    */

    /**
     * Register a telemetry provider. Registration is lazy: register() runs
     * the first time instruments are actually needed.
     */
    public function provider(TelemetryProvider $provider): void
    {
        if (! $this->enabled) {
            return;
        }

        $this->pendingProviders[] = $provider;
    }

    /**
     * Inline provider registration for quick package integrations:
     *
     *     Telemetry::contributes('my-package', function (Registry $registry) {
     *         $registry->gauge('my_package.things', fn () => Thing::count());
     *     });
     *
     * @param  Closure(Registry): void  $register
     */
    public function contributes(string $name, Closure $register): void
    {
        $this->provider(new InlineProvider($name, $register));
    }

    /*
    |--------------------------------------------------------------------------
    | Export
    |--------------------------------------------------------------------------
    */

    public function addExporter(Exporter $exporter): void
    {
        $this->exporters[] = $exporter;
    }

    /**
     * Flush buffered spans and events to every exporter that supports them.
     * Called from terminable middleware and after each queue job.
     *
     * Returns what each exporter did with the batch. Request-path callers
     * ignore it — a rejection there is counted in the export self-metrics,
     * never surfaced to the user's request — but `telemetry:flush` reports
     * and exits on it.
     */
    public function flush(bool $forceDetails = false): ExportReport
    {
        // Buffered stores push their aggregated metric writes at the same
        // points spans flush — request terminate, after each queue job —
        // even when no spans or events are pending.
        $store = $this->registry->store();

        if ($store instanceof BufferedMetricStore) {
            FailSafe::guard(fn () => $store->flushBuffer());
        }

        $spans = $this->tracer->drain();

        $this->recordDroppedSpans();

        if (! $forceDetails) {
            $spans = $this->applyTailDetailPolicy($spans);
        }

        $events = $this->events;
        $this->events = [];

        // The redaction engine — the last hands on every attribute value
        // before an exporter sees it.
        //
        // A redactor that THREW is a redactor that did not redact, so
        // the batch is dropped rather than exported. This used to fall
        // back to the original, which meant a bug in a custom
        // RedactsTelemetry — or in this package's own — shipped
        // passwords to a third-party backend. Losing a batch costs a
        // gap in a dashboard; the other costs a disclosure, and only
        // one of those can be undone.
        if ($this->redactor !== null) {
            $spans = FailSafe::guard(fn (): array => $this->redactor->spans($spans)) ?? [];
            $events = FailSafe::guard(fn (): array => $this->redactor->events($events)) ?? [];
        }

        if ($spans === [] && $events === []) {
            return new ExportReport;
        }

        $this->flushing = true;

        try {
            return $this->export(new TelemetryBatch(
                resource: $this->resource,
                spans: $spans,
                events: $events,
            ), Signal::Traces, Signal::Events);
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Export externally-produced spans (browser RUM) directly, under their
     * own trace/span ids — so they join the SAME trace as the backend when
     * the browser propagated its traceparent. Redacted like any span.
     *
     * @param  list<Span>  $spans
     */
    public function ingestSpans(array $spans): ExportReport
    {
        if (! $this->enabled || $spans === []) {
            return new ExportReport;
        }

        if ($this->redactor !== null) {
            $spans = FailSafe::guard(fn (): array => $this->redactor->spans($spans)) ?? [];
        }

        $this->flushing = true;

        try {
            return $this->export(new TelemetryBatch(resource: $this->resource, spans: $spans), Signal::Traces);
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Export externally-produced events (browser analytics: SPA page views,
     * engagement, custom track() calls) directly as OTLP log records —
     * unsampled, so a page view is never undercounted. Redacted like any
     * event.
     *
     * @param  list<TelemetryEvent>  $events
     */
    public function ingestEvents(array $events): ExportReport
    {
        if (! $this->enabled || $events === []) {
            return new ExportReport;
        }

        if ($this->redactor !== null) {
            $events = FailSafe::guard(fn (): array => $this->redactor->events($events)) ?? [];
        }

        $this->flushing = true;

        try {
            return $this->export(new TelemetryBatch(resource: $this->resource, events: $events), Signal::Events);
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Push metrics from the shared store (plus observable gauges) to every
     * exporter that supports metrics. Run by the `telemetry:flush` command.
     *
     * The report's `items` is the number of metric families collected —
     * how many were *offered*. Whether a backend took them is the
     * outcomes' business, and the two are no longer conflated.
     */
    public function flushMetrics(): ExportReport
    {
        $metrics = $this->collect();

        if ($metrics === []) {
            return new ExportReport;
        }

        return $this->export(new TelemetryBatch(
            resource: $this->resource,
            metrics: $metrics,
        ), Signal::Metrics);
    }

    /**
     * Every current metric family — used by the Prometheus endpoint and
     * the OTLP metrics flush.
     *
     * @return list<MetricFamily>
     */
    public function collect(): array
    {
        if (! $this->enabled) {
            return [];
        }

        $this->bootProviders();

        return $this->registry->collect();
    }

    /*
    |--------------------------------------------------------------------------
    | Introspection & configuration
    |--------------------------------------------------------------------------
    */

    public function registry(): Registry
    {
        $this->bootProviders();

        return $this->registry;
    }

    public function tracer(): Tracer
    {
        return $this->tracer;
    }

    /**
     * @return array<string, scalar>
     */
    public function resource(): array
    {
        return $this->resource;
    }

    /**
     * @return list<Exporter>
     */
    public function exporters(): array
    {
        return $this->exporters;
    }

    /**
     * @param  Closure(Throwable): void|null  $handler
     */
    public function handleExceptionsUsing(?Closure $handler): void
    {
        FailSafe::handleExceptionsUsing($handler);
    }

    /**
     * Tail detail retention: MANY details for traces that failed or were
     * slow, a lean skeleton (+ the always-flowing aggregates) when all
     * was well. Possible because the whole trace sits in memory until
     * terminate.
     *
     * A trace keeps its detail spans (cache ops, queries) when it has an
     * error span, any span at/over slow_request_ms, or a DETAIL span
     * at/over slow_span_ms (a slow query makes its trace interesting), or
     * a repeated query (N+1 or duplicate) or an N+1 of outgoing calls —
     * the trace that shows the loop is the one worth keeping, even when
     * every call in it was fast.
     *
     * The app adds its own reasons: any span matching
     * `traces.details.keep_when` keeps its trace's detail, and a detail span
     * matching `traces.details.keep_spans` is kept in every trace.
     *
     * @param  list<Span>  $spans
     * @return list<Span>
     */
    private function applyTailDetailPolicy(array $spans): array
    {
        if (! $this->tailDetails || $spans === []) {
            return $spans;
        }

        /** @var array<string, bool> $interesting */
        $interesting = [];

        foreach ($spans as $span) {
            if (
                $span->status() === SpanStatus::Error
                || $span->durationMs() >= $this->slowRequestMs
                || ($span->isDetail() && $span->durationMs() >= $this->slowSpanMs)
                || ($span->isDetail() && isset($span->attributes()['laravel.db.query.repeat']))
                || isset($span->attributes()['laravel.http.client.repeat'])
                // Recorded on purpose — a directive asked for this slice.
                || isset($span->attributes()['telemetry.directive'])
                || ($this->keepTracesWhen?->matches($span) ?? false)
            ) {
                $interesting[$span->traceId] = true;
            }
        }

        return array_values(array_filter(
            $spans,
            fn (Span $span): bool => ! $span->isDetail()
                || ($interesting[$span->traceId] ?? false)
                || ($this->keepDetailSpans?->matches($span) ?? false),
        ));
    }

    private function bootProviders(): void
    {
        // Only providers added since the last boot run — register() must
        // never execute twice for the same provider.
        while ($this->bootedProviders < count($this->pendingProviders)) {
            $provider = $this->pendingProviders[$this->bootedProviders++];

            FailSafe::guard(fn () => $provider->register($this->registry));
        }
    }

    /**
     * Offer a batch to every exporter and report what each one did with
     * it. Nothing throws out of here — a failure is a value, not an
     * exception — but it is no longer silently dropped either: callers
     * that can act on a rejection (the flush command) get told.
     */
    private function export(TelemetryBatch $batch, Signal ...$signals): ExportReport
    {
        $report = new ExportReport(items: $batch->count());

        foreach ($this->exporters as $exporter) {
            // The whole per-exporter interaction is guarded — a custom
            // exporter throwing from supports()/name() must not take the
            // flush (and with it kernel terminate) down. One bad exporter
            // never blocks the others.
            $outcome = FailSafe::guard(fn (): ExportOutcome => $this->exportTo($exporter, $batch, $signals))
                ?? ExportOutcome::threw($this->nameOf($exporter));

            $report = $report->with($outcome);
        }

        return $report;
    }

    /**
     * @param  array<Signal>  $signals
     */
    private function exportTo(Exporter $exporter, TelemetryBatch $batch, array $signals): ExportOutcome
    {
        $supports = $exporter->supports();

        $relevant = false;

        foreach ($signals as $signal) {
            if ($supports->contains($signal)) {
                $relevant = true;
                break;
            }
        }

        if (! $relevant) {
            return ExportOutcome::skipped($exporter->name());
        }

        $narrowed = $batch->only($supports);

        if ($narrowed->isEmpty()) {
            return ExportOutcome::skipped($exporter->name());
        }

        $startedAt = microtime(true);
        $result = FailSafe::guard(fn () => $exporter->export($narrowed));
        $this->recordExportMetrics($exporter->name(), $signals, $startedAt, $result);

        return $result === null
            ? ExportOutcome::threw($exporter->name())
            : ExportOutcome::of($exporter->name(), $result);
    }

    /**
     * name() is the exporter's own code and may throw like anything else;
     * an unnameable exporter still has to appear in the report.
     */
    private function nameOf(Exporter $exporter): string
    {
        return FailSafe::guard(fn (): string => $exporter->name()) ?? $exporter::class;
    }

    /**
     * Spans the tracer refused because its buffer was full and would
     * not drain. Silence here would be the worst kind: a trace with
     * holes in it that looks complete.
     */
    private function recordDroppedSpans(): void
    {
        if (! $this->selfMetrics) {
            return;
        }

        $dropped = $this->tracer->takeDroppedSpans();

        if ($dropped === 0) {
            return;
        }

        FailSafe::guard(fn () => $this->registry
            ->counter('telemetry.spans.dropped', 'Spans discarded because the buffer was full')
            ->inc((float) $dropped));
    }

    /**
     * Self-observability: how the exporters themselves are doing. These
     * are plain store writes (no export inline), so there is no feedback
     * loop — they ship on the next metrics flush like any counter.
     *
     * @param  array<Signal>  $signals
     */
    private function recordExportMetrics(string $exporter, array $signals, float $startedAt, ?ExportResult $result): void
    {
        if (! $this->selfMetrics) {
            return;
        }

        FailSafe::guard(function () use ($exporter, $signals, $startedAt, $result) {
            $kind = in_array(Signal::Metrics, $signals, true) ? 'metrics' : 'traces_logs';
            $labels = ['exporter' => $exporter, 'signal' => $kind];

            $outcome = match (true) {
                $result === null => 'error',           // exporter threw
                $result->rejected > 0 => 'partial',
                $result->success => 'ok',
                $result->retryable => 'retryable',
                default => 'failed',
            };

            $this->registry->histogram('telemetry.export.duration', description: 'Telemetry export duration', unit: 's')
                ->record(microtime(true) - $startedAt, $labels);

            $this->registry->counter('telemetry.export.count', 'Telemetry export attempts by outcome')
                ->inc(1, $labels + ['outcome' => $outcome]);

            if ($result !== null && $result->rejected > 0) {
                $this->registry->counter('telemetry.export.rejected', 'Data points the backend rejected (OTLP partial success)')
                    ->inc($result->rejected, $labels);
            }
        });
    }
}
