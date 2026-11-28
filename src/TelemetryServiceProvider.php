<?php

declare(strict_types=1);

namespace Cbox\Telemetry;

use Cbox\SystemMetrics\SystemMetrics;
use Cbox\Telemetry\Console\CrashesCommand;
use Cbox\Telemetry\Console\DashboardsCommand;
use Cbox\Telemetry\Console\DeployCommand;
use Cbox\Telemetry\Console\DoctorCommand;
use Cbox\Telemetry\Console\FlushCommand;
use Cbox\Telemetry\Console\MonitorCommand;
use Cbox\Telemetry\Console\WatchCommand;
use Cbox\Telemetry\Contracts\Exporter;
use Cbox\Telemetry\Contracts\ManagesRequestState;
use Cbox\Telemetry\Contracts\MetricStore;
use Cbox\Telemetry\Contracts\NativeRuntime;
use Cbox\Telemetry\Contracts\RedactsTelemetry;
use Cbox\Telemetry\Directives\DirectiveStore;
use Cbox\Telemetry\Events\TelemetryEvent;
use Cbox\Telemetry\Exporters\NullExporter;
use Cbox\Telemetry\Exporters\Otlp\OtlpExporter;
use Cbox\Telemetry\Exporters\Otlp\OtlpSerializer;
use Cbox\Telemetry\Exporters\Otlp\OtlpTransport;
use Cbox\Telemetry\Exporters\Prometheus\PrometheusRenderer;
use Cbox\Telemetry\Exporters\Spool\RedisSpool;
use Cbox\Telemetry\Exporters\Spool\Spool;
use Cbox\Telemetry\Exporters\Spool\SpoolingOtlpExporter;
use Cbox\Telemetry\Exporters\Spool\SqliteSpool;
use Cbox\Telemetry\Http\Controllers\BrowserAssetController;
use Cbox\Telemetry\Http\Controllers\DirectivesController;
use Cbox\Telemetry\Http\Controllers\PrometheusController;
use Cbox\Telemetry\Http\Controllers\SourcemapController;
use Cbox\Telemetry\Http\Controllers\SpanIngestController;
use Cbox\Telemetry\Http\Middleware\FlushBrowserIngest;
use Cbox\Telemetry\Http\Middleware\TraceRequest;
use Cbox\Telemetry\Http\RequestPhases;
use Cbox\Telemetry\Instrumentation\AuthInstrumentation;
use Cbox\Telemetry\Instrumentation\BroadcastingInstrumentation;
use Cbox\Telemetry\Instrumentation\BusInstrumentation;
use Cbox\Telemetry\Instrumentation\CacheInstrumentation;
use Cbox\Telemetry\Instrumentation\CommandInstrumentation;
use Cbox\Telemetry\Instrumentation\FilesystemInstrumentation;
use Cbox\Telemetry\Instrumentation\GenAiContent;
use Cbox\Telemetry\Instrumentation\GenAiPricing;
use Cbox\Telemetry\Instrumentation\HorizonInstrumentation;
use Cbox\Telemetry\Instrumentation\HttpClientRepeatDetector;
use Cbox\Telemetry\Instrumentation\HttpClientSpanMiddleware;
use Cbox\Telemetry\Instrumentation\InstrumentedConnectionFactory;
use Cbox\Telemetry\Instrumentation\InstrumentedControllerDispatcher;
use Cbox\Telemetry\Instrumentation\InstrumentedRedisManager;
use Cbox\Telemetry\Instrumentation\LaravelAiInstrumentation;
use Cbox\Telemetry\Instrumentation\LifecycleInstrumentation;
use Cbox\Telemetry\Instrumentation\LivewireInstrumentation;
use Cbox\Telemetry\Instrumentation\MailInstrumentation;
use Cbox\Telemetry\Instrumentation\ModelInstrumentation;
use Cbox\Telemetry\Instrumentation\NativeScreenInstrumentation;
use Cbox\Telemetry\Instrumentation\NotificationInstrumentation;
use Cbox\Telemetry\Instrumentation\PennantInstrumentation;
use Cbox\Telemetry\Instrumentation\Process\TracedProcessFactory;
use Cbox\Telemetry\Instrumentation\QueryInstrumentation;
use Cbox\Telemetry\Instrumentation\QueueInstrumentation;
use Cbox\Telemetry\Instrumentation\RedisInstrumentation;
use Cbox\Telemetry\Instrumentation\ReverbInstrumentation;
use Cbox\Telemetry\Instrumentation\ScheduleInstrumentation;
use Cbox\Telemetry\Instrumentation\TransactionInstrumentation;
use Cbox\Telemetry\Instrumentation\ViewInstrumentation;
use Cbox\Telemetry\Logging\TelemetryLogHandler;
use Cbox\Telemetry\Metrics\Registry;
use Cbox\Telemetry\Metrics\Stores\ApcuMetricStore;
use Cbox\Telemetry\Metrics\Stores\ArrayMetricStore;
use Cbox\Telemetry\Metrics\Stores\BufferedMetricStore;
use Cbox\Telemetry\Metrics\Stores\NullMetricStore;
use Cbox\Telemetry\Metrics\Stores\RedisMetricStore;
use Cbox\Telemetry\Metrics\Stores\SqliteMetricStore;
use Cbox\Telemetry\Native\ExtensionRuntime;
use Cbox\Telemetry\Native\NativeProfiler;
use Cbox\Telemetry\Native\NullRuntime;
use Cbox\Telemetry\Providers\SystemMetricsProvider;
use Cbox\Telemetry\Support\Baggage;
use Cbox\Telemetry\Support\Cast;
use Cbox\Telemetry\Support\ExceptionArguments;
use Cbox\Telemetry\Support\ExceptionAttributes;
use Cbox\Telemetry\Support\FailSafe;
use Cbox\Telemetry\Support\GeoResolver;
use Cbox\Telemetry\Support\GitVersion;
use Cbox\Telemetry\Support\Redactor;
use Cbox\Telemetry\Support\ResourceDetector;
use Cbox\Telemetry\Support\ServiceInstance;
use Cbox\Telemetry\Support\Symbolicator;
use Cbox\Telemetry\Tracing\SpanRules;
use Cbox\Telemetry\Tracing\Tracer;
use Closure;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\Events\Authenticated;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Contracts\Routing\Registrar as Router;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Foundation\Events\Terminating;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Log\LogManager;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\QueueManager;
use Illuminate\Routing\Contracts\ControllerDispatcher as ControllerDispatcherContract;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Horizon\Events\SupervisorLooped;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\TickReceived;
use Laravel\Pennant\Events\FeatureRetrieved;
use Laravel\Reverb\Events\MessageSent;
use Livewire\Livewire;
use Monolog\Level;
use Monolog\Logger;

class TelemetryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(OtlpTransport::class, function (Application $app) {
            $config = $app->make('config');

            return new OtlpTransport(
                endpoint: Cast::string($config->get('telemetry.otlp.endpoint')),
                headers: Cast::stringMap($config->get('telemetry.otlp.headers', [])),
                timeout: Cast::float($config->get('telemetry.otlp.timeout'), 3.0),
                connectTimeout: Cast::float($config->get('telemetry.otlp.connect_timeout'), 1.0),
                compress: Cast::flag($config->get('telemetry.otlp.compression'), true),
            );
        });

        $this->app->singleton(Spool::class, function (Application $app) {
            $config = $app->make('config');

            $maxItems = Cast::int($config->get('telemetry.otlp.spool.max_items'), 20000);

            if (Cast::string($config->get('telemetry.otlp.spool.driver'), 'redis') === 'sqlite') {
                return new SqliteSpool(
                    path: Cast::string($config->get('telemetry.otlp.spool.path'), storage_path('framework/telemetry-spool.sqlite')),
                    maxItems: $maxItems,
                );
            }

            return new RedisSpool(
                redis: $app->make('redis'),
                connection: Cast::string($config->get('telemetry.otlp.spool.connection'), 'default'),
                key: Cast::string($config->get('telemetry.otlp.spool.key'), 'telemetry:spool'),
                maxItems: $maxItems,
            );
        });

        $this->mergeConfigFrom(__DIR__.'/../config/telemetry.php', 'telemetry');

        $this->app->singleton(MetricStore::class, fn (Application $app) => $this->buildStore($app));

        // Resolved on boot only when NativePHP dispatches the screen
        // lifecycle events; otherwise nothing touches it until an app's own
        // screen base class asks (see docs/cookbook/nativephp.md). It holds
        // the open-screen timers, so one instance has to serve every screen.
        $this->app->singleton(
            NativeScreenInstrumentation::class,
            fn (Application $app) => new NativeScreenInstrumentation($app),
        );

        // A contract, so an organisation with its own redaction policy —
        // a compliance list, a shared internal package, a scanner that
        // already exists elsewhere in the estate — can bind it and have
        // the whole pipeline use it. The built-in one is configured
        // entirely from `telemetry.redaction`, so most needs are a
        // config change rather than a class.
        $this->app->singleton(
            RedactsTelemetry::class,
            fn (Application $app): RedactsTelemetry => Redactor::fromConfig(
                Cast::stringKeyedArray($app->make('config')->get('telemetry.redaction', [])),
            ),
        );

        $this->app->singleton(ExceptionArguments::class, fn (Application $app) => new ExceptionArguments(
            enabled: Cast::flag($app->make('config')->get('telemetry.instrument.exception_arguments', false)),
            allowlist: Cast::stringList($app->make('config')->get('telemetry.instrument.exception_argument_allowlist', [])),
            redactor: $app->make(RedactsTelemetry::class),
        ));

        $this->app->singleton(Registry::class, function (Application $app) {
            /** @var list<float> $buckets */
            $buckets = $app->make('config')->get('telemetry.default_buckets', []);

            return new Registry(
                $app->make(MetricStore::class),
                $buckets,
                // Lazy: Tracer isn't resolved until a histogram is actually
                // recorded, long after both singletons exist — no circular
                // dependency at construction time.
                function () use ($app): ?string {
                    $span = $app->make(Tracer::class)->currentSpan();

                    return $span !== null && $span->sampled ? $span->traceId : null;
                },
            );
        });

        $this->app->singleton(Tracer::class, function (Application $app) {
            $config = $app->make('config');
            $enabled = (bool) $config->get('telemetry.enabled');

            $tracer = new Tracer(
                sampleRate: $enabled ? Cast::float($config->get('telemetry.traces.sample_rate'), 1.0) : 0.0,
                maxBuffer: Cast::int($config->get('telemetry.traces.max_buffer'), 5000),
                maxBufferBytes: Cast::int($config->get('telemetry.traces.max_buffer_bytes'), 33_554_432),
                alwaysSampleErrors: $enabled && (bool) $config->get('telemetry.traces.always_sample_errors', true),
                basePath: $app->basePath(),
                exceptionSource: (bool) $config->get('telemetry.instrument.exception_source', false),
                exceptionArguments: $app->make(ExceptionArguments::class),
            );

            if ($enabled && $config->get('telemetry.instrument.resources', true)) {
                $tracer->measureSpanResources();
            }

            return $tracer;
        });

        // Wrapped, because everything else in this package assumes the
        // manager can be had.
        //
        // TraceRequest takes it by constructor injection, so the
        // container resolves it before `handle()` and its guards exist;
        // the deferred filesystem and broadcasting extenders resolve it
        // when the application asks for a disk or a broadcaster; the
        // queue payload callback resolves it on dispatch, which
        // PendingDispatch::__destruct() can reach. A binding that
        // throws therefore fails a request, a disk, or a dispatch —
        // guarding thirty-one call sites would be thirty-one chances to
        // miss one.
        //
        // If telemetry cannot be constructed, telemetry is off. That is
        // the same policy as every guard in the package, applied at the
        // one place that makes it true everywhere: a disabled manager is
        // a supported, tested state, and it needs nothing that can fail
        // — a null store, a tracer that samples nothing, no exporters.
        $this->app->singleton(TelemetryManager::class, fn (Application $app): TelemetryManager => FailSafe::guard(
            fn (): TelemetryManager => $this->buildManager($app),
        ) ?? self::disabledManager());

        $this->app->alias(TelemetryManager::class, 'telemetry');

        $this->registerNativeRuntime();
    }

    /**
     * A manager that records nothing and can always be built.
     *
     * Deliberately constructed by hand rather than resolved: the point
     * is to need nothing from the container, because the container is
     * what just failed.
     */
    private static function disabledManager(): TelemetryManager
    {
        return new TelemetryManager(
            enabled: false,
            registry: new Registry(new NullMetricStore, []),
            tracer: new Tracer(sampleRate: 0.0),
        );
    }

    private function buildManager(Application $app): TelemetryManager
    {
        $manager = new TelemetryManager(
            enabled: (bool) $app->make('config')->get('telemetry.enabled'),
            registry: $app->make(Registry::class),
            tracer: $app->make(Tracer::class),
            resource: $this->buildResource($app),
            maxBufferedEvents: Cast::int($app->make('config')->get('telemetry.events.max_buffer'), 5000),
            tailDetails: $app->make('config')->get('telemetry.traces.details.mode', 'always') === 'tail',
            slowRequestMs: Cast::float($app->make('config')->get('telemetry.traces.details.slow_request_ms'), 1000),
            slowSpanMs: Cast::float($app->make('config')->get('telemetry.traces.details.slow_span_ms'), 100),
            redactor: $app->make(RedactsTelemetry::class),
            selfMetrics: (bool) $app->make('config')->get('telemetry.self_metrics', true),
            keepTracesWhen: SpanRules::fromConfig($app->make('config')->get('telemetry.traces.details.keep_when', [])),
            keepDetailSpans: SpanRules::fromConfig($app->make('config')->get('telemetry.traces.details.keep_spans', [])),
        );

        foreach ($this->buildExporters($app) as $exporter) {
            $manager->addExporter($exporter);
        }

        return $manager;
    }

    private function registerNativeRuntime(): void
    {
        // The optional cbox_telemetry extension. Bound even when it is
        // absent — as the null implementation, so every call site is the
        // same code with and without it, and "without it" stays testable.
        $this->app->singleton(NativeRuntime::class, function (Application $app): NativeRuntime {
            if (! $app->make('config')->get('telemetry.native.enabled', true)) {
                return new NullRuntime;
            }

            $runtime = new ExtensionRuntime;

            return $runtime->available() ? $runtime : new NullRuntime;
        });

        $this->app->singleton(NativeProfiler::class);

        $this->app->singleton(PrometheusRenderer::class);

        // Resolvable by telemetry-ui to symbolicate browser stacks.
        $this->app->singleton(Symbolicator::class, function (Application $app) {
            $config = Cast::stringKeyedArray($app->make('config')->get('telemetry.sourcemaps', []));

            return new Symbolicator(
                $app->make('filesystem')->disk(Cast::string($config['disk'] ?? null, 'local')),
                Cast::string($config['prefix'] ?? null, 'telemetry/sourcemaps'),
            );
        });

        // Analytics geo — lazy MaxMind reader (no boot-time I/O), cached for
        // the process. A no-op without the optional geoip2/geoip2 package.
        $this->app->singleton(GeoResolver::class, function (Application $app) {
            $db = $app->make('config')->get('telemetry.analytics.geo.database');

            return new GeoResolver(is_string($db) && $db !== '' ? $db : null);
        });

        $this->registerConnectionTiming();

        // Register the `telemetry` log driver in register(), not boot(): the
        // `log` manager may be resolved (and a `stack` channel built) before
        // this provider boots — if the driver isn't registered by then, the
        // telemetry sub-channel silently falls back to an emergency handler
        // and no logs ever reach telemetry.
        $this->registerLogDriver();
    }

    /**
     * Time the handshake behind database and Redis connections.
     *
     * In register(), not boot(): both bindings are resolved by other
     * providers' boot methods — and by this one's — so a decoration that
     * waits until boot is a decoration that arrives after the singleton it
     * meant to replace is already built.
     */
    /**
     * The Redis connections no instrumentation may touch.
     *
     * The package's own connections are ALWAYS ignored — self-instrumentation
     * would loop (telemetry writes generating spans generating writes). An
     * explicit ignore list is UNIONED with these, never replaces them, so the
     * guarantee holds even when an operator adds their own.
     *
     * "Own" means in use: the metric store's connection only when the store
     * IS redis, the spool's only when a redis spool is on. Both settings
     * default to `default`, which is also the connection most apps do their
     * own caching and rate limiting on — ignoring it unconditionally hid that
     * traffic from an app whose telemetry never touched Redis at all.
     *
     * @return list<string>
     */
    private function ignoredRedisConnections(Repository $config): array
    {
        $own = [];

        if (Cast::string($config->get('telemetry.store'), 'redis') === 'redis') {
            $own[] = Cast::string($config->get('telemetry.stores.redis.connection'), 'default');
        }

        if ($config->get('telemetry.otlp.spool.enabled') && Cast::string($config->get('telemetry.otlp.spool.driver'), 'redis') === 'redis') {
            $own[] = Cast::string($config->get('telemetry.otlp.spool.connection'), 'default');
        }

        return array_values(array_unique([
            ...$own,
            ...Cast::stringList($config->get('telemetry.instrument.redis_ignore_connections', [])),
        ]));
    }

    private function registerConnectionTiming(): void
    {
        $config = $this->app->make('config');

        if ($config->get('telemetry.instrument.db_connect', true)) {
            // The enabled check lives INSIDE the closure, like the Tracer
            // binding above: config is read when the binding is resolved, not
            // when it is registered, so a later override is honoured and the
            // disabled case hands back the framework's own factory. Zero cost
            // when disabled (AGENTS.md invariant 6) — otherwise every query
            // would resolve TelemetryManager, its registry, resource
            // detection and the exporters, only to discard the observation.
            //
            // extend(), not singleton(), for the same reason as `redis`
            // below: a provider registered after this one that runs
            // DatabaseServiceProvider::register() again — a package provider
            // that extends it without overriding register() does exactly
            // that — rebinds `db.factory` and would silently drop a
            // replacement. An extender survives the rebinding.
            $this->app->extend('db.factory', fn (mixed $factory, Application $app): mixed => $factory instanceof InstrumentedConnectionFactory || ! $app->make('config')->get('telemetry.enabled')
                ? $factory
                : new InstrumentedConnectionFactory($app));
        }

        if ($config->get('telemetry.instrument.redis_connect', true)) {
            // Ignored exactly as the command instrumentation does: timing
            // the spool's own connect would be written back into the spool.
            $ignored = $this->ignoredRedisConnections($config);

            // extend(), not singleton(): Laravel's RedisServiceProvider is
            // deferred, so it registers when `redis` is first resolved —
            // after this provider, overwriting a plain rebinding. An
            // extender runs on the resolved instance and wins regardless of
            // who registered the binding.
            $this->app->extend('redis', function (mixed $manager, Application $app) use ($ignored): mixed {
                if ($manager instanceof InstrumentedRedisManager || ! $app->make('config')->get('telemetry.enabled')) {
                    return $manager;
                }

                /** @var array<string, mixed> $redis */
                $redis = $app->make('config')->get('database.redis', []);

                $driver = Cast::string(Arr::pull($redis, 'client'), 'phpredis');

                return (new InstrumentedRedisManager($app, $driver, $redis))->ignoreConnections($ignored);
            });
        }
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/telemetry.php' => config_path('telemetry.php'),
            ], 'telemetry-config');

            $this->publishes([
                __DIR__.'/../resources/js/browser.js' => public_path('vendor/telemetry/browser.js'),
            ], 'telemetry-assets');

            $this->commands([FlushCommand::class, CrashesCommand::class,
                DeployCommand::class, DoctorCommand::class, DashboardsCommand::class, MonitorCommand::class, WatchCommand::class]);
        }

        // The macro and Blade directives are part of the app's code surface —
        // they must exist (as no-ops) even when telemetry is disabled, or
        // flipping TELEMETRY_ENABLED=false would break every call site.
        $this->registerBladeDirectives();
        $this->registerHttpClientMacro();

        if (! $this->app->make('config')->get('telemetry.enabled')) {
            return;
        }

        // Derived state, rebuilt from the routes actually registered below
        // — a config:cache taken before an endpoint moved must not leave
        // the old path ignored for whatever mounts there next.
        $this->app->make('config')->set('telemetry.instrument.http_own_route_paths', []);

        $this->registerPrometheusRoutes();
        $this->registerSpanIngestRoute();
        $this->registerDirectives();
        $this->registerSourcemapRoute();
        $this->registerRequestInstrumentation();
        $this->registerQueueInstrumentation();
        $this->registerQueryInstrumentation();
        $this->registerCommandInstrumentation();
        $this->registerProcessPropagation();
        $this->registerLaravelContextCapture();
        $this->registerScheduleInstrumentation();
        $this->registerEventInstrumentations();
        $this->registerSystemMetricsProvider();
        $this->registerSelfMetrics();
        $this->registerOctaneReset();
        $this->registerNativePhpReset();
        $this->registerTerminationFlush();
        $this->registerFatalErrorFlush();
        $this->registerAboutCommand();
    }

    /**
     * The package's own health as pull gauges — who watches the watcher.
     * Export duration/outcome counters are recorded inline on the export
     * path; these two are point-in-time state read at scrape/flush.
     */
    private function registerSelfMetrics(): void
    {
        if (! $this->app->make('config')->get('telemetry.self_metrics', true)) {
            return;
        }

        $config = $this->app->make('config');

        // Deferred, like the host provider. Resolving the Registry
        // resolves the MetricStore, which on the Redis driver builds the
        // store and the manager behind it — for every request, whether or
        // not anything ever records a metric. No socket is opened, but
        // "passive listener" means not building the machinery either
        // until something asks.
        $this->onRegistry(function (Registry $registry) use ($config): void {
            // Only meaningful when OTLP is actually in use — the breaker
            // is an OtlpExporter concern, and an unused gauge is just
            // scrape noise.
            if (in_array('otlp', (array) $config->get('telemetry.exporters', []), true)) {
                // 1 while the per-process OTLP circuit breaker is open
                // (recent transport failure), 0 otherwise — alert on
                // sustained 1.
                $registry->gauge(
                    'telemetry.export.circuit_open',
                    fn (): float => OtlpExporter::circuitOpen() ? 1.0 : 0.0,
                    description: 'OTLP export circuit breaker state (1 = open)',
                    unit: '1',
                );
            }

            // Spool backlog — a climbing depth means the daemon isn't
            // keeping up (or is down). Only meaningful when the spool is
            // enabled.
            if ($config->get('telemetry.otlp.spool.enabled', false)) {
                $registry->gauge(
                    'telemetry.spool.depth',
                    fn (): float => (float) (FailSafe::guard(fn () => $this->app->make(Spool::class)->size()) ?? 0),
                    description: 'Pending payloads in the OTLP spool',
                    unit: '',
                );

                // 1 while requests skip the spool after a failed push, 0
                // otherwise — alert on sustained 1.
                $registry->gauge(
                    'telemetry.spool.circuit_open',
                    fn (): float => SpoolingOtlpExporter::circuitOpen() ? 1.0 : 0.0,
                    description: 'Spool push circuit breaker state (1 = open)',
                    unit: '1',
                );
            }
        });
    }

    /**
     * Run when the Registry is first built, or now if it already has
     * been.
     *
     * `afterResolving` alone would miss an application that resolved it
     * during its own boot, and `make()` alone would build it in every
     * application that never records anything.
     *
     * @param  Closure(Registry): void  $register
     */
    private function onRegistry(Closure $register): void
    {
        if ($this->app->resolved(Registry::class)) {
            $register($this->app->make(Registry::class));

            return;
        }

        $this->app->afterResolving(Registry::class, $register);
    }

    /**
     * The `telemetry` log channel: ships log records as trace-correlated
     * OTLP log records. Add it to a stack in config/logging.php:
     *
     *     'telemetry' => ['driver' => 'telemetry', 'level' => 'info'],
     */
    private function registerLogDriver(): void
    {
        if (! class_exists(Logger::class)) {
            return;
        }

        $this->callAfterResolving('log', function (LogManager $log) {
            $log->extend('telemetry', function ($app, array $config) {
                return new Logger('telemetry', [
                    new TelemetryLogHandler(
                        fn (): TelemetryManager => $app->make(TelemetryManager::class),
                        $config['level'] ?? Level::Debug,
                        basePath: $app->basePath(),
                        exceptionSource: (bool) $app->make('config')->get('telemetry.instrument.exception_source', false),
                        exceptionArguments: $app->make(ExceptionArguments::class),
                    ),
                ]);
            });
        });
    }

    /**
     * Http::withTraceparent() attaches the current W3C trace context — AND
     * baggage (Telemetry::context() dimensions), its standard sibling
     * header — to an outbound request, so the downstream service
     * continues the trace with the SAME custom dimensions, not just the
     * trace id:
     *
     *     Http::withTraceparent()->post($url, $payload);
     */
    private function registerHttpClientMacro(): void
    {
        if (! class_exists(PendingRequest::class)) {
            return;
        }

        $app = $this->app;

        PendingRequest::macro('withTraceparent', function () use ($app) {
            /** @var PendingRequest $this */
            $telemetry = $app->make(TelemetryManager::class);
            $traceparent = $telemetry->traceparent();
            $baggage = Baggage::encode($telemetry->contextAttributes());

            return $this->withHeaders(array_filter([
                'traceparent' => $traceparent,
                'baggage' => $baggage,
            ], static fn (?string $value): bool => $value !== null));
        });
    }

    private function registerAboutCommand(): void
    {
        if (! class_exists(AboutCommand::class)) {
            return;
        }

        AboutCommand::add('Telemetry', fn () => [
            'Enabled' => config('telemetry.enabled') ? '<fg=green;options=bold>ENABLED</>' : '<fg=yellow;options=bold>DISABLED</>',
            'Metric Store' => Cast::string(config('telemetry.store'), 'redis'),
            'Exporters' => implode(', ', Cast::stringList(config('telemetry.exporters', []))) ?: 'none',
            'Prometheus' => config('telemetry.prometheus.enabled')
                ? collect(Cast::array(config('telemetry.prometheus.endpoints')))
                    ->map(fn ($e) => '/'.ltrim(Cast::string(Cast::stringKeyedArray($e)['path'] ?? null), '/'))
                    ->implode(', ')
                    .(config('telemetry.prometheus.allowed_ips') === [] ? ' <fg=yellow;options=bold>(OPEN — no IP allowlist)</>' : '')
                : 'off',
            'Trace Sample Rate' => Cast::string(config('telemetry.traces.sample_rate'), '1.0'),
            'System Metrics' => class_exists(SystemMetrics::class) && config('telemetry.providers.system.enabled')
                ? 'active'
                : (config('telemetry.providers.system.enabled') ? 'install cboxdk/system-metrics to activate' : 'off'),
        ]);
    }

    private function buildStore(Application $app): MetricStore
    {
        $config = $app->make('config');

        if (! $config->get('telemetry.enabled')) {
            return new NullMetricStore;
        }

        $driver = Cast::string($config->get('telemetry.store'), 'redis');

        $store = match ($driver) {
            'redis' => new RedisMetricStore(
                redis: $app->make(RedisFactory::class),
                connection: Cast::string($config->get('telemetry.stores.redis.connection'), 'default'),
                prefix: Cast::string($config->get('telemetry.stores.redis.prefix'), 'telemetry'),
                maxFields: Cast::int($config->get('telemetry.stores.redis.max_fields'), 50_000),
            ),
            'apcu' => new ApcuMetricStore(
                prefix: Cast::string($config->get('telemetry.stores.apcu.prefix'), 'telemetry'),
            ),
            'sqlite' => new SqliteMetricStore(
                path: Cast::string($config->get('telemetry.stores.sqlite.path'), storage_path('framework/telemetry-metrics.sqlite')),
                busyTimeoutMs: Cast::int($config->get('telemetry.stores.sqlite.busy_timeout'), 5000),
            ),
            'array' => new ArrayMetricStore,
            default => new NullMetricStore,
        };

        // Wrap networked/shared stores in the write buffer; the array and
        // null stores are in-process already and gain nothing from it.
        // sqlite is included because a disk write per observation is the
        // one thing that would make this store too slow on a phone.
        if (in_array($driver, ['redis', 'apcu', 'sqlite'], true) && $config->get('telemetry.buffer_writes', true)) {
            return new BufferedMetricStore($store);
        }

        return $store;
    }

    /**
     * @return array<string, scalar>
     */
    private function buildResource(Application $app): array
    {
        $config = $app->make('config');

        $resource = [
            'service.name' => Cast::string($config->get('telemetry.service.name'), 'laravel'),
            'deployment.environment.name' => Cast::string($config->get('telemetry.service.environment'), 'production'),
            'telemetry.sdk.name' => 'cboxdk/laravel-telemetry',
            'telemetry.sdk.language' => 'php',
            'process.runtime.name' => 'php',
            'process.runtime.version' => PHP_VERSION,
            'laravel.version' => $app->version(),
        ];

        if (is_string($namespace = $config->get('telemetry.service.namespace'))) {
            $resource['service.namespace'] = $namespace;
        }

        if (is_string($version = $config->get('telemetry.service.version'))) {
            $resource['service.version'] = $version;
        }

        $instanceId = $config->get('telemetry.service.instance_id');

        if (is_string($instanceId) && $instanceId !== '') {
            $resource['service.instance.id'] = $instanceId;
        }

        // Deployment marker: explicit config wins; otherwise the current
        // git commit identifies the deploy (two file reads, no exec).
        $deployment = $config->get('telemetry.service.deployment');
        $deployment = is_string($deployment) && $deployment !== '' ? $deployment : GitVersion::detect($app->basePath());

        if ($deployment !== null) {
            $resource['deployment.id'] = $deployment;
        }

        // Container/k8s/cloud attributes fill in around the config-derived
        // keys above — detected keys never overwrite explicit config, so
        // service.name and friends stay authoritative.
        if ($config->get('telemetry.resource_detection', true)) {
            $resource += ResourceDetector::detect();
        }

        // Last, and only if nothing else said so. `host.name` used to be
        // seeded above with `gethostname()`, and `+=` keeps what is
        // already there — so `OTEL_RESOURCE_ATTRIBUTES=host.name=…`, the
        // operator's explicit word and the one thing that outranks
        // detection, could never take effect. It matters wherever the
        // container's hostname is a random id and the real machine has a
        // name worth reading.
        $resource['host.name'] ??= (string) gethostname();

        // Prometheus's and Mimir's OTLP receivers derive `instance` from
        // `service.instance.id` and nothing else — without one, two hosts'
        // counters share a series. What the default names, and why, is in
        // ServiceInstance.
        $resource['service.instance.id'] ??= ServiceInstance::id($config, Cast::string($resource['host.name']));

        return $resource;
    }

    /**
     * @return list<Exporter>
     */
    private function buildExporters(Application $app): array
    {
        $config = $app->make('config');

        /** @var list<string> $names */
        $names = $config->get('telemetry.exporters', []);

        $exporters = [];

        foreach ($names as $name) {
            $exporters[] = match (true) {
                $name === 'otlp' => $this->buildOtlpExporter($app, $config),
                $name === 'null' => new NullExporter,
                // Custom exporters: reference the class name in config,
                // resolved through the container.
                class_exists($name) => $app->make($name),
                default => new NullExporter,
            };
        }

        /** @var list<Exporter> $exporters */
        return $exporters;
    }

    /**
     * Direct OTLP, or — with the spool enabled — spans/events buffered
     * in Redis for `telemetry:flush --daemon` to ship in merged batches.
     */
    private function buildOtlpExporter(Application $app, Repository $config): Exporter
    {
        $direct = new OtlpExporter(
            $app->make(OtlpTransport::class),
            $serializer = new OtlpSerializer($this->buildResource($app)),
        );

        if (! $config->get('telemetry.otlp.spool.enabled', false)) {
            return $direct;
        }

        return new SpoolingOtlpExporter(
            $direct,
            $serializer,
            $app->make(Spool::class),
            bufferMetrics: (bool) $config->get('telemetry.otlp.spool.metrics', false),
        );
    }

    /**
     * The source map upload endpoint (bearer-token gated). Off by default.
     */
    private function registerSourcemapRoute(): void
    {
        $config = Cast::stringKeyedArray($this->app->make('config')->get('telemetry.sourcemaps', []));

        if (! ($config['enabled'] ?? false)) {
            return;
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);

        $path = Cast::string($config['path'] ?? null, 'telemetry/sourcemaps');

        $router->post($path, SourcemapController::class)
            ->middleware(Cast::stringList($config['middleware'] ?? []))
            ->name('telemetry.sourcemaps');

        $this->ignoreOwnRoute($path);
    }

    /**
     * @telemetryTraceparent — renders a <meta name="traceparent"> so the
     * browser can parent its RUM spans to the current server trace. A no-op
     * when no trace is active.
     *
     * @telemetryBrowser — the traceparent meta plus the <script> tag for
     * the vendored @cboxdk/telemetry-browser bundle;
     * empty when the span ingest (or telemetry itself) is disabled.
     */
    private function registerBladeDirectives(): void
    {
        if (! class_exists(Blade::class)) {
            return;
        }

        Blade::directive('telemetryTraceparent', static fn (): string => "<?php \$__tp = app('telemetry')->traceparent(); if (\$__tp !== null) { echo '<meta name=\"traceparent\" content=\"'.htmlspecialchars(\$__tp, ENT_QUOTES).'\">'; } ?>");
        Blade::directive('telemetryBrowser', static fn (): string => '<?php echo \Cbox\Telemetry\Http\BrowserSnippet::render(); ?>');
    }

    /**
     * Directives: time-limited "record everything for this slice" rules,
     * matched as facts become known — path (middleware), route
     * (RouteMatched), user (Authenticated), job (queue), context.
     */
    private function registerDirectives(): void
    {
        $config = Cast::stringKeyedArray($this->app->make('config')->get('telemetry.directives', []));
        $app = $this->app;

        $storeName = isset($config['store']) && is_string($config['store']) && $config['store'] !== '' ? $config['store'] : null;

        $enabled = (bool) ($config['enabled'] ?? true);

        // Wired when the manager is first built, never here: booting must
        // not construct it (BootHygieneTest).
        $wire = static function (TelemetryManager $telemetry) use ($app, $config, $storeName, $enabled): void {
            $telemetry->useDirectives(new DirectiveStore(
                static fn () => $app->make('cache')->store($storeName),
                Cast::int($config['recheck_seconds'] ?? null, 15),
                Cast::int($config['max'] ?? null, 50),
                Cast::int($config['max_minutes'] ?? null, 1440),
            ), apply: $enabled);

            $telemetry->onProfileRequested(static function () use ($app): void {
                FailSafe::guard(static function () use ($app): void {
                    if (! $app->runningInConsole() || $app->runningUnitTests()) {
                        $app->make(TraceRequest::class)->ensureProfiler($app->make('request'));
                    }
                });
            });
        };

        $app->resolved(TelemetryManager::class)
            ? $wire($app->make(TelemetryManager::class))
            : $app->afterResolving(TelemetryManager::class, $wire);

        if (! $enabled) {
            return;
        }

        $events = $app->make(Dispatcher::class);

        $events->listen(RouteMatched::class, static function (RouteMatched $event) use ($app): void {
            FailSafe::guard(static fn () => $app->make(TelemetryManager::class)->applyDirectives([
                'route' => $event->route->getName(),
                'route.uri' => $event->route->uri(),
            ]));
        });

        $events->listen(Authenticated::class, static function (Authenticated $event) use ($app): void {
            FailSafe::guard(static fn () => $app->make(TelemetryManager::class)->applyDirectives([
                'user' => Cast::string($event->user->getAuthIdentifier()),
            ]));
        });

        $secret = $config['secret'] ?? null;

        if (! is_string($secret) || $secret === '') {
            return;
        }

        /** @var Router $router */
        $router = $app->make(Router::class);
        $path = Cast::string($config['path'] ?? null, 'telemetry/directives');

        $router->get($path, [DirectivesController::class, 'index'])->name('telemetry.directives.index');
        $router->post($path, [DirectivesController::class, 'store'])->name('telemetry.directives.store');
        $router->delete($path.'/{id}', [DirectivesController::class, 'destroy'])->name('telemetry.directives.destroy');

        $this->ignoreOwnRoute($path);
        $this->ignoreOwnRoute($path.'/*');
    }

    /**
     * The optional browser/RUM span ingest route. Off by default; when on,
     * the frontend POSTs its spans here and they join the same trace as
     * the backend. Protected by throttling + payload bounding, not a token.
     */
    private function registerSpanIngestRoute(): void
    {
        $config = Cast::stringKeyedArray($this->app->make('config')->get('telemetry.ingest.spans', []));

        if (! ($config['enabled'] ?? false)) {
            return;
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);

        $path = Cast::string($config['path'] ?? null, 'telemetry/spans');

        $router->post($path, SpanIngestController::class)
            ->middleware([...Cast::stringList($config['middleware'] ?? []), FlushBrowserIngest::class])
            ->defaults('telemetryIngest', $config)
            ->name('telemetry.ingest.spans');

        // The vendored @cboxdk/telemetry-browser bundle @telemetryBrowser loads.
        $assetPath = Cast::string($config['asset_path'] ?? null, 'telemetry/browser.js');

        $router->get($assetPath, BrowserAssetController::class)
            ->name('telemetry.ingest.asset');

        $this->ignoreOwnRoute($path);
        $this->ignoreOwnRoute($assetPath);
    }

    private function registerPrometheusRoutes(): void
    {
        if (! $this->app->make('config')->get('telemetry.prometheus.enabled')) {
            return;
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);

        /** @var array<string, array{path?: string, middleware?: array<int, class-string>}> $endpoints */
        $endpoints = $this->app->make('config')->get('telemetry.prometheus.endpoints', []);

        foreach ($endpoints as $name => $endpoint) {
            $path = $endpoint['path'] ?? 'telemetry/metrics';

            $router->get($path, PrometheusController::class)
                ->middleware($endpoint['middleware'] ?? [])
                ->defaults('telemetryEndpoint', $name)
                ->name("telemetry.prometheus.{$name}");

            $this->ignoreOwnRoute($path);
        }
    }

    /**
     * Take one of the package's own routes out of request instrumentation
     * — the advice it gives every other package, applied to itself.
     *
     * A 15-second Prometheus scrape is ~5,700 requests a day that say
     * nothing about the app, and it lands in the host's own top routes;
     * the browser ingest fires once per real page view, so telemetry shows
     * up as the traffic it is measuring. Prometheus already times its own
     * scrapes (scrape_duration_seconds) from the side that can act on it.
     *
     * Recorded as the path the route was actually configured with, not a
     * hardcoded string, so moving an endpoint moves its exclusion too.
     *
     * The paths go to config rather than straight to the manager on
     * purpose: reaching for the manager here would build it during boot,
     * before a later provider (or a test) can rebind the registry or store
     * it is constructed with. The manager reads them when a request
     * arrives, honouring instrument.http_ignore_own_routes at that point.
     */
    private function ignoreOwnRoute(string $path): void
    {
        $config = $this->app->make('config');

        $paths = Cast::stringList($config->get('telemetry.instrument.http_own_route_paths', []));

        if (! in_array($path, $paths, true)) {
            $paths[] = $path;

            $config->set('telemetry.instrument.http_own_route_paths', $paths);
        }
    }

    private function registerRequestInstrumentation(): void
    {
        if (! $this->app->make('config')->get('telemetry.instrument.requests')) {
            return;
        }

        $this->app->booted(function (Application $app) {
            $kernel = $app->make(HttpKernel::class);

            if (method_exists($kernel, 'pushMiddleware')) {
                $kernel->pushMiddleware(TraceRequest::class);
            }
        });

        // Phase boundaries the middleware can't see from where it sits.
        // Resolved here, not per event: Octane runs each request in a
        // cloned container, and a recorder first resolved inside one would
        // not be the instance these listeners hold.
        $this->app->singleton(RequestPhases::class);
        $phases = $this->app->make(RequestPhases::class);
        $events = $this->app->make(Dispatcher::class);

        $events->listen(RouteMatched::class, static fn () => FailSafe::guard(static fn () => $phases->routeMatched()));
        $events->listen(RequestHandled::class, static fn () => FailSafe::guard(static fn () => $phases->handled()));
        $events->listen(Terminating::class, static fn () => FailSafe::guard(static fn () => $phases->terminating()));

        // The middleware/controller seam has no event, so it comes from
        // decorating the dispatcher Route::run() resolves. extend() is
        // safe before the routing provider has bound it: the container
        // applies extenders when the abstract is finally resolved.
        $this->app->extend(
            ControllerDispatcherContract::class,
            static fn (ControllerDispatcherContract $inner): ControllerDispatcherContract => new InstrumentedControllerDispatcher($inner, $phases),
        );

        // The login POST authenticates AFTER the span starts, and logout
        // empties the guard BEFORE terminate — remember the identity so
        // both request types still get user attribution.
        if ($this->app->make('config')->get('telemetry.instrument.user', true)) {
            $events = $this->app->make(Dispatcher::class);

            $remember = function (object $event): void {
                FailSafe::guard(function () use ($event) {
                    /** @var Login|Logout $event */
                    if ($event->user === null) {
                        return;
                    }

                    $this->app->make(TelemetryManager::class)->rememberAuthenticatedUser([
                        'id' => Cast::string($event->user->getAuthIdentifier()),
                        'type' => Str::snake(class_basename($event->user)),
                        'guard' => $event->guard,
                    ]);
                });
            };

            $events->listen(Login::class, $remember);
            $events->listen(Logout::class, $remember);
        }
    }

    private function registerQueueInstrumentation(): void
    {
        $config = $this->app->make('config');

        $propagate = (bool) $config->get('telemetry.queue.propagate');
        $instrument = (bool) $config->get('telemetry.instrument.jobs');

        if (! $propagate && ! $instrument) {
            return;
        }

        $this->app->singleton(QueueInstrumentation::class);

        // Only when jobs are instrumented: with propagation alone there is no
        // per-job state to flush.
        if ($instrument) {
            $this->registerPreJobReset();
        }

        $this->callAfterResolving('queue', function (QueueManager $queue, Application $app) use ($propagate, $instrument) {
            $app->make(QueueInstrumentation::class)->register(
                $queue,
                $app->make(Dispatcher::class),
                $propagate,
                $instrument,
            );
        });
    }

    /**
     * BEFORE the instrumentation's own listeners, and deliberately so.
     *
     * `callAfterResolving` fires immediately when something has already
     * resolved `queue` — another provider, a dispatch during boot — and this
     * reset would then land AFTER the listener that opens a native unit,
     * discarding every job's unit before the job body ran. On applications
     * whose boot order happens to resolve the queue early, and only those.
     *
     * What it is for: long-running workers, where half-open state from a
     * prior job (died mid-HTTP-call, mid-transaction) must not leak into the
     * next one — the queue-worker twin of the Octane fresh-request reset.
     * Sync jobs run inside the dispatcher's request, whose in-flight state
     * must survive, so they never reset. Context reset is
     * QueueInstrumentation's own job; only instrumentation state is flushed
     * here.
     */
    private function registerPreJobReset(): void
    {
        $this->app->make(Dispatcher::class)->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            FailSafe::guard(function () {
                foreach ($this->statefulInstrumentations() as $abstract) {
                    // The worker's own `artisan queue:work` span lives on
                    // this stack for the daemon's whole life — it must
                    // survive job boundaries.
                    if ($abstract === CommandInstrumentation::class) {
                        continue;
                    }

                    if ($this->app->resolved($abstract)) {
                        $instance = $this->app->make($abstract);

                        if ($instance instanceof ManagesRequestState) {
                            $instance->flushRequestState();
                        }
                    }
                }
            });
        });
    }

    private function registerQueryInstrumentation(): void
    {
        if (! $this->app->make('config')->get('telemetry.instrument.queries')) {
            return;
        }

        $config = $this->app->make('config');

        $this->app->make(QueryInstrumentation::class)->register(
            $this->app->make(Dispatcher::class),
            Cast::float($config->get('telemetry.instrument.queries_min_duration'), 0.0),
            (bool) $config->get('telemetry.instrument.query_duplicates', true),
            Cast::int($config->get('telemetry.instrument.query_duplicates_threshold'), 3),
            Cast::string($config->get('telemetry.instrument.query_origin'), QueryInstrumentation::ORIGIN_FLAGGED),
            Cast::float($config->get('telemetry.traces.details.slow_span_ms'), 100),
            $this->app->basePath(),
        );
    }

    private function registerCommandInstrumentation(): void
    {
        if (! $this->app->runningInConsole() || ! $this->app->make('config')->get('telemetry.instrument.commands')) {
            return;
        }

        $this->app->singleton(CommandInstrumentation::class);

        $this->app->make(CommandInstrumentation::class)->register(
            $this->app->make(Dispatcher::class),
        );
    }

    /**
     * `TRACEPARENT` into the environment of every child started through
     * the `Process` facade, so an artisan command it runs continues this
     * trace (see CommandInstrumentation). Skipped when illuminate/process
     * is absent or something else already owns the factory binding.
     */
    private function registerProcessPropagation(): void
    {
        if (! $this->app->make('config')->get('telemetry.traces.propagate_to_processes', true)
            || ! class_exists(ProcessFactory::class)
            || $this->app->bound(ProcessFactory::class)) {
            return;
        }

        $this->app->bind(ProcessFactory::class, fn (Application $app) => new TracedProcessFactory(
            static fn (): array => FailSafe::guard(static function () use ($app): array {
                $traceparent = $app->make(TelemetryManager::class)->traceparent();

                return $traceparent === null ? [] : ['TRACEPARENT' => $traceparent];
            }) ?? [],
        ));
    }

    private function registerLaravelContextCapture(): void
    {
        $config = $this->app->make('config');

        if (! $config->get('telemetry.instrument.laravel_context', false)) {
            return;
        }

        $keys = Cast::stringList($config->get('telemetry.instrument.laravel_context_keys', []));
        $capture = static fn (TelemetryManager $telemetry) => $telemetry->captureLaravelContext($keys);

        // Never build the manager while booting (BootHygieneTest).
        $this->app->resolved(TelemetryManager::class)
            ? $capture($this->app->make(TelemetryManager::class))
            : $this->app->afterResolving(TelemetryManager::class, $capture);
    }

    private function registerScheduleInstrumentation(): void
    {
        if (! $this->app->runningInConsole() || ! $this->app->make('config')->get('telemetry.instrument.scheduled_tasks', true)) {
            return;
        }

        $this->app->singleton(ScheduleInstrumentation::class);

        $this->app->make(ScheduleInstrumentation::class)->register(
            $this->app->make(Dispatcher::class),
            (bool) $this->app->make('config')->get('telemetry.instrument.schedule_monitoring', true),
        );
    }

    private function registerEventInstrumentations(): void
    {
        $config = $this->app->make('config');
        $events = $this->app->make(Dispatcher::class);

        $cacheCounters = (bool) $config->get('telemetry.instrument.cache', false);
        $cacheSpans = (bool) $config->get('telemetry.instrument.cache_spans', false);

        if ($cacheCounters || $cacheSpans) {
            $this->app->singleton(CacheInstrumentation::class);
            $this->app->make(CacheInstrumentation::class)->register(
                $events,
                $cacheCounters,
                $cacheSpans,
                array_values(array_filter((array) $config->get('telemetry.instrument.cache_ignore_stores', []), is_string(...))),
            );
        }

        if ($config->get('telemetry.instrument.mail', true)) {
            $this->app->singleton(MailInstrumentation::class, fn (Application $app) => new MailInstrumentation(
                $app,
                recipients: Cast::flag($config->get('telemetry.instrument.mail_recipients', false)),
            ));
            $this->app->make(MailInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.auth', true)) {
            (new AuthInstrumentation($this->app))->register($events);
        }

        if ($config->get('telemetry.instrument.transactions', true)) {
            $this->app->singleton(TransactionInstrumentation::class);
            $this->app->make(TransactionInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.models', true)) {
            (new ModelInstrumentation($this->app))->register($events);
        }

        if ($config->get('telemetry.instrument.batches', true)) {
            (new BusInstrumentation($this->app))->register($events);
        }

        $redisCommands = (bool) $config->get('telemetry.instrument.redis', false);
        $redisFailures = (bool) $config->get('telemetry.instrument.redis_failures', true);

        if ($redisCommands || $redisFailures) {
            $ignored = $this->ignoredRedisConnections($config);

            $this->app->singleton(RedisInstrumentation::class);
            $this->app->make(RedisInstrumentation::class)->register($events, $ignored, $redisCommands, $redisFailures);
        }

        $migrations = (bool) $config->get('telemetry.instrument.migrations', true);
        $maintenance = (bool) $config->get('telemetry.instrument.maintenance_mode', true);
        $pool = (bool) $config->get('telemetry.instrument.connection_pool', true);

        if ($migrations || $maintenance || $pool) {
            (new LifecycleInstrumentation($this->app))->register($events, $migrations, $maintenance, $pool);
        }

        if ($config->get('telemetry.instrument.gates', true)) {
            // afterResolving, NOT booted(): the Gate is in Octane's flush
            // list, so a hook bound once to the boot-time instance is lost
            // after request #1. A resolving callback lives on the
            // container and re-arms every fresh Gate the worker resolves.
            // The WeakMap guards against arming the same instance twice
            // (afterResolving AND the boot-time arm can both see it).
            $armed = new \WeakMap;

            $arm = function (object $gate) use (&$armed): void {
                if (! method_exists($gate, 'after') || isset($armed[$gate])) {
                    return;
                }

                $armed[$gate] = true;
                $app = $this->app;

                $gate->after(function ($user, string $ability, $result) use ($app): void {
                    FailSafe::guard(function () use ($app, $ability, $result) {
                        $allowed = $result instanceof Response ? $result->allowed() : (bool) $result;
                        $telemetry = $app->make(TelemetryManager::class);

                        // Ability names are code identifiers — bounded.
                        $telemetry->counter('authorization.checks', 'Gate/policy checks by outcome')
                            ->inc(1, ['ability' => $ability, 'result' => $allowed ? 'allowed' : 'denied']);

                        $telemetry->tracer()->bumpStat('gate.check.count', 1);

                        if (! $allowed) {
                            $telemetry->tracer()->bumpStat('gate.denied.count', 1);
                        }
                    });
                });
            };

            $this->app->afterResolving(Gate::class, fn (object $gate) => FailSafe::guard(fn () => $arm($gate)));

            // Arm the instance that already exists at boot (FPM path, and
            // any Gate resolved before this callback registered).
            $this->app->booted(fn (Application $app) => FailSafe::guard(fn () => $app->resolved(Gate::class) ? $arm($app->make(Gate::class)) : null));
        }

        if ($config->get('telemetry.instrument.views', true)) {
            // After boot, so every view service provider has registered
            // its engines before we wrap them.
            $this->app->booted(function (Application $app) {
                (new ViewInstrumentation)->register($app);
            });
        }

        if ($config->get('telemetry.instrument.notifications', true)) {
            $this->app->singleton(NotificationInstrumentation::class);
            $this->app->make(NotificationInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.http_client', true) && class_exists(HttpFactory::class)) {
            // A Guzzle middleware rather than event listeners, because the
            // events cannot say which call a redirect hop belongs to. See
            // HttpClientSpanMiddleware.
            $this->app->make(HttpFactory::class)->globalMiddleware(new HttpClientSpanMiddleware(
                $this->app,
                $config->get('telemetry.instrument.http_client_n_plus_one', true)
                    ? new HttpClientRepeatDetector(Cast::int($config->get('telemetry.instrument.http_client_n_plus_one_threshold'), 3))
                    : null,
                Cast::string($config->get('telemetry.instrument.http_client_origin'), QueryInstrumentation::ORIGIN_FLAGGED),
                $this->app->basePath(),
            ));
        }

        if ($config->get('telemetry.instrument.exceptions', true)) {
            $this->registerExceptionReporting();
        }

        if ($config->get('telemetry.instrument.pennant', true) && class_exists(FeatureRetrieved::class)) {
            $this->app->singleton(PennantInstrumentation::class);
            $this->app->make(PennantInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.horizon', true) && class_exists(SupervisorLooped::class)) {
            $this->app->singleton(HorizonInstrumentation::class);
            $this->app->make(HorizonInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.reverb', true) && class_exists(MessageSent::class)) {
            $this->app->singleton(ReverbInstrumentation::class);
            $this->app->make(ReverbInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.ai', true) && class_exists(PromptingAgent::class)) {
            $content = Cast::flag($config->get('telemetry.instrument.ai_content', false))
                ? new GenAiContent(max(256, Cast::int($config->get('telemetry.instrument.ai_content_max_bytes', 2048), 2048)))
                : null;

            $pricing = GenAiPricing::fromConfig(Cast::array($config->get('telemetry.instrument.ai_pricing', [])));

            $this->app->singleton(LaravelAiInstrumentation::class, fn (Application $app) => new LaravelAiInstrumentation(
                $app,
                $content,
                $pricing,
                metricLabels: Cast::stringList($config->get('telemetry.instrument.ai_metric_labels', [])),
                usageEvents: Cast::flag($config->get('telemetry.instrument.ai_usage_events', false)),
                userId: Cast::flag($config->get('telemetry.instrument.user', true), true),
            ));
            $this->app->make(LaravelAiInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.livewire', true) && class_exists(Livewire::class)) {
            Livewire::componentHook(LivewireInstrumentation::class);
        }

        // Screen views on NativePHP mobile, once upstream dispatches the
        // lifecycle events. The guard lives inside register(); interaction
        // spans stay opt-in either way (see the class docblock).
        if ($config->get('telemetry.instrument.native_screens', true)
            && class_exists(NativeScreenInstrumentation::MOUNTED)) {
            $this->app->make(NativeScreenInstrumentation::class)->register($events);
        }

        if ($config->get('telemetry.instrument.broadcasting', true)) {
            (new BroadcastingInstrumentation)->register($this->app);
        }

        if ($config->get('telemetry.instrument.filesystem', true)) {
            (new FilesystemInstrumentation)->register($this->app);
        }
    }

    /**
     * Count every reported exception — including HANDLED ones that
     * report() swallows, which span instrumentation alone never sees —
     * and annotate the active span without failing it.
     */
    private function registerExceptionReporting(): void
    {
        $this->callAfterResolving(
            ExceptionHandler::class,
            function (object $handler) {
                if (! method_exists($handler, 'reportable')) {
                    return;
                }

                $app = $this->app;

                $handler->reportable(static function (\Throwable $e) use ($app): void {
                    FailSafe::guard(function () use ($app, $e) {
                        $telemetry = $app->make(TelemetryManager::class);
                        $config = $app->make('config');

                        // Bounded metric: rate/alerting by class.
                        $telemetry->counter('exceptions.reported', 'Exceptions passed to report()')
                            ->inc(1, ['exception' => $e::class]);

                        $attributes = ExceptionAttributes::from(
                            $e,
                            $app->basePath(),
                            (bool) $config->get('telemetry.instrument.exception_source', false),
                            $app->make(ExceptionArguments::class),
                        );

                        // Who hit it: the authenticated user, so issue
                        // tooling can say "affects N users" (Sentry-style).
                        // Guarded — auth may be unbootable mid-failure.
                        $userId = FailSafe::guard(static function () use ($app): ?string {
                            $user = $app->make('auth')->user();

                            return $user !== null ? Cast::string($user->getAuthIdentifier()) : null;
                        });

                        if (is_string($userId) && $userId !== '') {
                            $attributes['user.id'] = $userId;
                        }

                        // Trace waterfall: annotate the active span WITHOUT
                        // failing it (report() may be a handled + recovered
                        // path). Deduped so a failed job isn't recorded twice.
                        $telemetry->currentSpan()?->noteException($e, fail: false);

                        // Issues feed: a structured, searchable error record
                        // (OTLP log → Loki) with a fingerprint — captured even
                        // out of a trace or when the trace is sampled away.
                        $span = $telemetry->currentSpan();

                        // A queue worker has already torn the job down by the
                        // time it reports: Laravel dispatches JobFailed from
                        // inside handleJobException() and rethrows afterwards,
                        // so the live context is empty here and the error
                        // record could not say whose failure it was. The
                        // snapshot taken at that teardown fills the gap, keyed
                        // by this throwable so it cannot reach another one.
                        // Live context still wins — this only supplies what is
                        // missing.
                        $telemetry->recordEvent(new TelemetryEvent(
                            name: 'exception',
                            timeUnixNano: (int) (microtime(true) * 1e9),
                            attributes: $telemetry->contextAttributes() + $telemetry->failureContextFor($e) + $telemetry->laravelContextAttributes() + $attributes,
                            traceId: $span->traceId ?? $telemetry->traceId(),
                            spanId: $span?->spanId,
                            severityNumber: 17, // ERROR
                            severityText: 'ERROR',
                        ));
                    });
                });
            },
        );
    }

    private function registerSystemMetricsProvider(): void
    {
        $config = $this->app->make('config');

        if (! $config->get('telemetry.providers.system.enabled')) {
            return;
        }

        if (! class_exists(SystemMetrics::class)) {
            return;
        }

        // Through a resolution hook, not `make()`. Building the manager
        // builds the resource, which reads `.git` and probes container and
        // environment files — I/O, during boot, in every application that
        // has cboxdk/system-metrics installed, whether or not anything
        // ever asks for a metric. The registration is the boot-time work;
        // the manager can be built when something actually needs one.
        $register = function (TelemetryManager $telemetry) use ($config): void {
            $telemetry->provider(new SystemMetricsProvider(
                cpuInterval: Cast::float($config->get('telemetry.providers.system.cpu_interval'), 0.1),
            ));
        };

        if ($this->app->resolved(TelemetryManager::class)) {
            $register($this->app->make(TelemetryManager::class));

            return;
        }

        $this->app->afterResolving(TelemetryManager::class, $register);
    }

    /**
     * Deliver what was recorded when the process dies without terminating.
     *
     * A fatal error — max_execution_time, an allocation over memory_limit, an
     * uncaught Error — never reaches Kernel::terminate(), so neither the
     * terminating callback nor the request middleware's flush ever runs.
     * Laravel's own shutdown handler DOES convert the fatal into a FatalError
     * and push it through report(), which this package's reportable() hook
     * turns into an exception record — and that record then sat in the event
     * buffer and died with the process. So the one class of failure you most
     * want an error tracker for produced nothing at all: no error, no trace,
     * and an open request span that was never exported.
     *
     * Registered after Laravel's handler (the HandleExceptions bootstrapper
     * runs long before providers boot), and shutdown functions run in
     * registration order — so by the time this executes, the fatal has already
     * been reported and is in the buffer waiting.
     */
    private function registerFatalErrorFlush(): void
    {
        // PHP retains shutdown callbacks until the process exits. A bound
        // provider method would retain every application booted in this process,
        // including applications already discarded by a test or worker host.
        $provider = \WeakReference::create($this);
        register_shutdown_function(static function () use ($provider): void {
            $provider->get()?->flushOnShutdown();
        });
    }

    /**
     * The shutdown handler's body, separated so it can be exercised directly —
     * a `register_shutdown_function` callback only runs as the process ends,
     * which is exactly when a test can no longer assert anything.
     *
     * @internal
     */
    public function flushOnShutdown(): void
    {
        FailSafe::guard(function (): void {
            $telemetry = $this->app->make(TelemetryManager::class);

            // Nothing unwound, so every span is still open. Close them as
            // errors rather than leaving the trace for the request that
            // actually died as the one trace missing.
            $telemetry->tracer()->endOpenSpans('process terminated without completing');

            $telemetry->flush();

            // And once more, after the callbacks already queued. An
            // application that awaits its own outstanding HTTP work in a
            // shutdown callback registers it later than this one, so it runs
            // later — and a call that completed there had nothing left to
            // flush it.
            //
            // What PHP actually promises, and it is narrower than "last":
            // a function registered DURING shutdown is APPENDED to the current
            // queue, so it runs after everything already in it. It does not
            // reserve the final position. A callback that itself registers
            // another one to do the awaiting still lands behind this, and an
            // `exit()` anywhere earlier in the queue stops this from running
            // at all. Both leave the call buffered, as they did before.
            register_shutdown_function(static function () use ($telemetry): void {
                FailSafe::guard(static fn () => $telemetry->flush());
            });
        });
    }

    /**
     * Flush whatever the process wrote before it exits.
     *
     * Requests flush in TraceRequest, jobs in QueueInstrumentation, scheduled
     * tasks in ScheduleInstrumentation. Nothing covered a plain artisan
     * command unless `instrument.commands` was on — and it defaults to off.
     * With `buffer_writes` on (also the default) every counter, gauge and
     * histogram such a command wrote sat in the in-memory buffer and died
     * with the process.
     *
     * That silently broke a documented metric: `queue.jobs.dispatched` is
     * counted in the DISPATCHING process, so a command queueing 10 000 jobs
     * reported none of them while the worker reported all 10 000 processed,
     * and the backlog panel read as permanently healthy. `queue.size`, pushed
     * by `queue:monitor` — a command that exits immediately — could never
     * appear at all.
     *
     * A second flush on the request path is a no-op against a drained buffer,
     * and it catches anything written by other terminating callbacks.
     */
    private function registerTerminationFlush(): void
    {
        $this->app->terminating(function (): void {
            FailSafe::guard(fn () => $this->app->make(TelemetryManager::class)->flush());
        });
    }

    private function registerOctaneReset(): void
    {
        if (! class_exists(RequestReceived::class)) {
            return;
        }

        // On a fresh Octane request, drop any trace context AND any
        // half-open instrumentation state a prior request left behind
        // (a request that died mid-HTTP-call or mid-transaction). Without
        // this the singleton instrumentations leak worker memory and can
        // mis-parent the next request's spans.
        $reset = $this->freshRequestReset();

        $dispatcher = $this->app->make(Dispatcher::class);
        $dispatcher->listen(RequestReceived::class, $reset);

        // RoadRunner/FrankenPHP/Swoole all surface as Octane; the tick
        // worker (queue-less scheduling) resets on the same signal.
        if (class_exists(TickReceived::class)) {
            $dispatcher->listen(TickReceived::class, $reset);
        }
    }

    /**
     * NativePHP for Mobile boots the app once and dispatches every request
     * through the same container — Octane's problem in a smaller box, with
     * its own hook rather than Laravel events.
     *
     * This covers the web/Livewire path only. SuperNative screens never
     * reach Runtime::dispatch(): NativeRouter holds a single request open
     * for the lifetime of a screen, so state there is reset per
     * interaction by InstrumentsNativeScreen instead.
     */
    private function registerNativePhpReset(): void
    {
        /** @var class-string|string $runtime */
        $runtime = 'Native\Mobile\Runtime';

        if (! class_exists($runtime) || ! method_exists($runtime, 'onReset')) {
            return;
        }

        $runtime::onReset($this->freshRequestReset());
    }

    /**
     * Drop any trace context AND any half-open instrumentation state a
     * prior request left behind (one that died mid-HTTP-call or
     * mid-transaction). Without this the singleton instrumentations leak
     * worker memory and can mis-parent the next request's spans.
     */
    private function freshRequestReset(): Closure
    {
        return function (): void {
            FailSafe::guard(function () {
                $this->app->make(TelemetryManager::class)->resetContext();

                foreach ($this->statefulInstrumentations() as $abstract) {
                    if ($this->app->resolved($abstract)) {
                        $instance = $this->app->make($abstract);

                        if ($instance instanceof ManagesRequestState) {
                            $instance->flushRequestState();
                        }
                    }
                }
            });
        };
    }

    /**
     * @return list<class-string>
     */
    private function statefulInstrumentations(): array
    {
        // Deliberately NOT QueueInstrumentation: a job's lifecycle is
        // bounded by JobProcessed/JobFailed, not the HTTP request/tick
        // boundary. Resetting it here would wipe an in-flight job span
        // when a job runs inside an Octane worker (dispatchSync, task
        // workers). It self-cleans on job-completion events.
        // HttpClientSpanMiddleware holds no per-request state: each hop's span
        // is closed by that hop's own promise, so there is nothing to flush.
        return [
            CacheInstrumentation::class,
            MailInstrumentation::class,
            NotificationInstrumentation::class,
            TransactionInstrumentation::class,
            CommandInstrumentation::class,
            // Not instrumentation, but the same hazard: an Octane request
            // that died with a native unit open would hold the one-unit-at-
            // a-time latch shut for the rest of the worker's life.
            NativeProfiler::class,
            RequestPhases::class,
        ];
    }
}
