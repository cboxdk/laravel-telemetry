<?php

declare(strict_types=1);

use Cbox\Telemetry\Facades\Telemetry;
use Cbox\Telemetry\Testing\CollectingExporter;
use Cbox\Telemetry\Tracing\SpanStatus;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->collector = new CollectingExporter;
    Telemetry::addExporter($this->collector);
});

function exceptionEvents(CollectingExporter $c): Collection
{
    return collect($c->batches())->flatMap(fn ($b) => $b->events)->filter(fn ($e) => $e->name === 'exception')->values();
}

it('emits a structured, fingerprinted exception record on report()', function () {
    report(new RuntimeException('kaboom'));
    Telemetry::flush();

    $event = exceptionEvents($this->collector)->first();

    expect($event)->not->toBeNull()
        ->and($event->severityText)->toBe('ERROR')
        ->and($event->severityNumber)->toBe(17)
        ->and($event->attributes['exception.type'])->toBe(RuntimeException::class)
        ->and($event->attributes['exception.message'])->toBe('kaboom')
        ->and($event->attributes)->toHaveKey('exception.group')
        ->and($event->attributes)->toHaveKey('exception.file')
        ->and($event->attributes)->toHaveKey('exception.line');

    expect(collect(Telemetry::collect())->keyBy(fn ($f) => $f->name()))->toHaveKey('exceptions.reported');
});

it('stamps the authenticated user on the exception record', function () {
    $user = new class extends User
    {
        protected $table = 'users';

        public function getAuthIdentifier()
        {
            return 42;
        }
    };

    auth()->setUser($user);

    report(new RuntimeException('who hit it'));
    Telemetry::flush();

    expect(exceptionEvents($this->collector)->first()->attributes['user.id'])->toBe('42');
});

it('omits user.id for guests', function () {
    report(new RuntimeException('anonymous'));
    Telemetry::flush();

    expect(exceptionEvents($this->collector)->first()->attributes)->not->toHaveKey('user.id');
});

it('carries ambient context onto the exception record', function () {
    Telemetry::context(['team.id' => 'acme']);

    report(new RuntimeException('with context'));
    Telemetry::flush();

    expect(exceptionEvents($this->collector)->first()->attributes['team.id'])->toBe('acme');
});

it('records a rich exception event once on a span and deduplicates', function () {
    $e = new RuntimeException('span boom');

    $span = Telemetry::span('work');
    $span->recordException($e);
    $span->recordException($e); // same exception -> deduped
    $span->end();
    Telemetry::flush();

    $spans = collect($this->collector->batches())->flatMap(fn ($b) => $b->spans);
    $work = $spans->firstWhere('name', 'work');
    $exEvents = collect($work->events())->filter(fn ($ev) => $ev->name === 'exception');

    expect($exEvents)->toHaveCount(1)
        ->and($exEvents->first()->attributes)->toHaveKey('exception.group')
        ->and($work->status())->toBe(SpanStatus::Error);
});

it('annotates but does not fail the active span for a handled report()', function () {
    Telemetry::span('handled', function () {
        report(new RuntimeException('handled + recovered'));

        return 'ok';
    });
    Telemetry::flush();

    $span = collect($this->collector->batches())->flatMap(fn ($b) => $b->spans)->firstWhere('name', 'handled');

    // The span carries the exception event but stays OK (the request succeeded).
    expect(collect($span->events())->contains(fn ($e) => $e->name === 'exception'))->toBeTrue()
        ->and($span->status())->not->toBe(SpanStatus::Error);
});

it('does not lose a later exception when PHP reuses an object id', function () {
    $span = Telemetry::span('independent failures');
    for ($i = 0; $i < 3; $i++) {
        $span->recordException(new RuntimeException('failure '.$i));
    }
    $span->end();
    Telemetry::flush();
    $work = collect($this->collector->batches())->flatMap(fn ($batch) => $batch->spans)->firstWhere('name', 'independent failures');
    expect(collect($work->events())->map(fn ($event) => $event->attributes['exception.message'])->all())
        ->toBe(['failure 0', 'failure 1', 'failure 2']);
});

it('preserves the same redacted frames and causes through report span and log capture', function () {
    config()->set('logging.channels.telemetry', ['driver' => 'telemetry', 'level' => 'debug']);
    $error = new RuntimeException('wrapper', 17, new LogicException('https://user:cause-secret@upstream.example/path?token=query-secret', 29));
    $span = Telemetry::span('capture paths');
    report($error);
    Log::channel('telemetry')->error('explicit log', ['exception' => $error]);
    $span->end();
    Telemetry::flush();

    $report = exceptionEvents($this->collector)->first();
    $log = collect($this->collector->batches())->flatMap(fn ($batch) => $batch->events)->firstWhere('name', 'explicit log');
    $work = collect($this->collector->batches())->flatMap(fn ($batch) => $batch->spans)->firstWhere('name', 'capture paths');
    $event = collect($work->events())->firstWhere('name', 'exception');
    $json = $report->attributes['exception.chain'];
    $chain = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

    expect($log->attributes['exception.chain'])->toBe($json)
        ->and($event->attributes['exception.chain'])->toBe($json)
        ->and($log->attributes['exception.group'])->toBe($report->attributes['exception.group'])
        ->and($chain['exceptions'][1]['code'])->toBe(29)
        ->and($chain['exceptions'][1]['frames'][0]['line'])->toBe($error->getPrevious()->getLine())
        ->and($json)->not->toContain('cause-secret', 'query-secret')
        ->and($event->attributes)->not->toHaveKey('exception.source');
});

it('exports destination-separated groups consistently on reports logs and span events', function () {
    config()->set('logging.channels.telemetry', ['driver' => 'telemetry', 'level' => 'debug']);
    // An incoming request is not the failed outgoing destination.
    Telemetry::context(['url.full' => 'https://incoming.example/checkout']);
    foreach (['payments.example', 'inventory.example', 'payments.example'] as $host) {
        $error = new ConnectionException('connection failed', 0,
            new ConnectException('DNS failed', new Request('POST', 'https://user:secret@'.$host.'/orders?token=secret'), handlerContext: ['errno' => 6]));
        $span = Telemetry::span('outbound failure');
        report($error);
        Log::channel('telemetry')->error('explicit failure', ['exception' => $error]);
        $span->end();
    }
    Telemetry::flush();

    $reports = exceptionEvents($this->collector)->pluck('attributes')->all();
    $logs = collect($this->collector->batches())->flatMap(fn ($b) => $b->events)->where('name', 'explicit failure')->pluck('attributes')->all();
    $spanEvents = collect($this->collector->batches())->flatMap(fn ($b) => $b->spans)->where('name', 'outbound failure')->flatMap(fn ($span) => $span->events())->pluck('attributes')->all();
    $groups = array_column($reports, 'exception.group');
    expect($reports)->toHaveCount(3)
        ->and($groups[0])->toBe($groups[2])->not->toBe($groups[1])
        ->and(array_column($logs, 'exception.group'))->toBe($groups)
        ->and(array_column($spanEvents, 'exception.group'))->toBe($groups)
        ->and(array_column($reports, 'exception.destination'))->toBe(['https://payments.example:443', 'https://inventory.example:443', 'https://payments.example:443'])
        ->and(array_column($logs, 'exception.failure'))->toBe(['curl:6', 'curl:6', 'curl:6'])
        ->and(json_encode([$reports, $logs, $spanEvents]))->not->toContain('user:secret', 'token=secret');
});
