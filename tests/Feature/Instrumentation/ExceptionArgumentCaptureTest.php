<?php

declare(strict_types=1);

namespace Cbox\Telemetry\Tests\Feature\Instrumentation;

use Cbox\Telemetry\Facades\Telemetry;
use Cbox\Telemetry\Testing\CollectingExporter;
use Cbox\Telemetry\Tests\Fixtures\ArgumentFailure;
use Cbox\Telemetry\Tests\TestCase;
use Cbox\Telemetry\Tracing\Tracer;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/** Capture policy must be configured before the tracer singleton is resolved. */
final class ExceptionArgumentCaptureTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('telemetry.instrument.exception_arguments', true);
        $app['config']->set('telemetry.instrument.exception_argument_allowlist', ['url', 'payload', 'credential', 'password']);
        $app['config']->set('logging.channels.telemetry', ['driver' => 'telemetry', 'level' => 'debug']);
    }

    #[Test]
    public function reports_logs_and_all_span_paths_export_the_same_redacted_cause_arguments(): void
    {
        $before = ini_set('zend.exception_ignore_args', '0');
        try {
            $collector = new CollectingExporter;
            Telemetry::addExporter($collector);
            Telemetry::redactUsing(fn ($key, $value) => $key === 'exception.argument.payload.order' ? '[order hidden]' : null);
            $cause = ArgumentFailure::make('https://user:uri-secret@api.example/orders?token=query-secret', ['order' => 'internal-order'], 'attribute-secret', 'named-secret', 'unlisted-secret');
            $error = new RuntimeException('wrapper', previous: $cause);
            $span = Telemetry::span('normal');
            report($error);
            Log::channel('telemetry')->error('explicit log', ['exception' => $error]);
            $span->end();
            $tracer = app(Tracer::class);
            $detached = $tracer->startDetachedSpan('detached');
            $detached->recordException($error);
            $detached->end();
            $backdated = $tracer->recordSpan('backdated', 1);
            $backdated->recordException($error);
            Telemetry::flush();

            $events = collect($collector->batches())->flatMap(fn ($batch) => $batch->events)->filter(fn ($event) => in_array($event->name, ['exception', 'explicit log'], true));
            $spanEvents = collect($collector->batches())->flatMap(fn ($batch) => $batch->spans)->flatMap(fn ($span) => $span->events());
            $chains = $events->concat($spanEvents)->map(fn ($event) => $event->attributes['exception.chain']);
            self::assertCount(5, $chains);
            self::assertCount(1, $chains->unique());
            $json = $chains->first();
            $chain = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $args = array_column($chain['exceptions'][1]['frames'][1]['arguments'], 'value', 'name');
            self::assertStringContainsString('api.example/orders', $args['url']);
            self::assertSame('[order hidden]', $args['payload']['order']);
            self::assertSame('[REDACTED]', $args['credential']);
            self::assertSame('[REDACTED]', $args['password']);
            foreach (['uri-secret', 'query-secret', 'attribute-secret', 'named-secret', 'unlisted-secret', 'internal-order'] as $secret) {
                self::assertStringNotContainsString($secret, $json);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $before);
        }
    }
}
