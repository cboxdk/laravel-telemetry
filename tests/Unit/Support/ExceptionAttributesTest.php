<?php

declare(strict_types=1);

use Cbox\Telemetry\Support\ExceptionArguments;
use Cbox\Telemetry\Support\ExceptionAttributes;
use Cbox\Telemetry\Support\Redactor;
use Cbox\Telemetry\Tests\Fixtures\ArgumentFailure;
use Cbox\Telemetry\Tracing\Tracer;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

it('captures the OTel exception attributes plus a fingerprint', function () {
    $e = new RuntimeException('boom');

    $attrs = ExceptionAttributes::from($e);

    expect($attrs['exception.type'])->toBe(RuntimeException::class)
        ->and($attrs['exception.message'])->toBe('boom')
        ->and($attrs['exception.file'])->toContain('ExceptionAttributesTest.php')
        ->and($attrs['exception.line'])->toBeInt()
        ->and($attrs['exception.stacktrace'])->toBeString()
        ->and($attrs['exception.group'])->toMatch('/^[0-9a-f]{12}$/');
});

it('fingerprints by type + site: same site groups, different type/site differ', function () {
    $make = fn () => new RuntimeException('varying message '.random_int(1, 9));

    // Same throw site (this closure), different messages -> same group.
    $a = ExceptionAttributes::fingerprint($make());
    $b = ExceptionAttributes::fingerprint($make());

    // Different type at the same-ish site -> different group.
    $c = ExceptionAttributes::fingerprint(new LogicException('x'));

    expect($a)->toBe($b)
        ->and($a)->not->toBe($c);
});

it('makes paths project-relative when a base path is given', function () {
    $e = new RuntimeException('x');

    $attrs = ExceptionAttributes::from($e, dirname(__DIR__, 3));

    expect($attrs['exception.file'])->toStartWith('tests/')
        ->and($attrs['exception.file'])->not->toContain('/Users/');
});

it('separates HTTP destinations and failure signals without fragmenting equivalent origins', function () {
    $capture = static fn (string $url, int $errno = 6) => ExceptionAttributes::from(new ConnectionException(
        // Guzzle 8 has no handler context; both majors keep this message prefix.
        'same wrapper message', 0, new ConnectException(($errno > 0 ? "cURL error {$errno}: " : '').'transport failed', new Request('GET', $url)),
    ));
    $a = $capture('https://user:secret@PAYMENTS.example:443/orders/1?token=one#fragment');
    $equivalent = $capture('https://payments.example./orders/2?token=two');
    $b = $capture('https://inventory.example/orders/1');

    expect($a['exception.group'])->toBe($equivalent['exception.group'])
        ->and($a['exception.group'])->not->toBe($b['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture('http://payments.example/orders/1')['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture('https://payments.example:8443/orders/1')['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture('https://payments.example/orders/1', 28)['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture('https://payments.example/orders/1', 0)['exception.group'])
        ->and($a['exception.destination'])->toBe('https://payments.example:443')
        ->and($a['exception.failure'])->toBe('curl:6')
        ->and($capture('https://[2001:db8::1]/')['exception.destination'])->toBe('https://[2001:db8::1]:443')
        ->and($capture('/relative')['exception.destination'])->toBe('unknown')
        ->and($capture('/relative')['exception.group'])->not->toBe($a['exception.group']);
});

it('uses the effective response destination and status for HTTP response exceptions', function () {
    $capture = static function (?string $url, int $status): array {
        $response = new Response(new PsrResponse($status));
        if ($url !== null) {
            $response->transferStats = new TransferStats(new Request('POST', $url), $response->toPsrResponse(), 0.1);
        }

        return ExceptionAttributes::from(new RuntimeException('wrapper', 0, new RequestException($response)));
    };
    $a = $capture('https://payments.example/final', 503);
    expect($a['exception.destination'])->toBe('https://payments.example:443')
        ->and($a['exception.failure'])->toBe('http:503')
        ->and($a['exception.group'])->not->toBe($capture('https://inventory.example/final', 503)['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture('https://payments.example/final', 429)['exception.group'])
        ->and($a['exception.group'])->not->toBe($capture(null, 503)['exception.group'])
        ->and($capture(null, 503)['exception.destination'])->toBe('unknown');

    $guzzle = ExceptionAttributes::from(new BadResponseException('failed', new Request('GET', 'https://api.example'), new PsrResponse(502)));
    expect($guzzle['exception.destination'])->toBe('https://api.example:443')
        ->and($guzzle['exception.failure'])->toBe('http:502');
});

it('leaves non-HTTP fingerprints unchanged and never guesses a destination from text', function () {
    $make = static fn (string $message) => new RuntimeException($message);
    $error = $make('cURL error 6: https://payments.example/');
    $expected = substr(hash('sha256', RuntimeException::class.'@'.basename($error->getFile()).':'.$error->getLine()), 0, 12);
    expect(ExceptionAttributes::from($error)['exception.group'])->toBe($expected)
        ->and(ExceptionAttributes::from($make('https://inventory.example'))['exception.group'])->toBe($expected)
        ->and(ExceptionAttributes::from($error))->not->toHaveKeys(['exception.destination', 'exception.failure']);
});

it('recognizes the Guzzle cURL prefix without handler context but not embedded diagnostic text', function () {
    $capture = static fn (string $message) => ExceptionAttributes::from(new ConnectException($message, new Request('GET', 'https://actual.example')));
    $dns = $capture('cURL error 6: Could not resolve host: misleading.example');
    expect($dns['exception.destination'])->toBe('https://actual.example:443')
        ->and($dns['exception.failure'])->toBe('curl:6')
        ->and($dns['exception.group'])->not->toBe($capture('cURL error 28: timed out')['exception.group'])
        ->and($capture('wrapper mentions cURL error 6: somewhere')['exception.failure'])->toBe('type:'.ConnectException::class);
});

it('attaches source context only when opted in', function () {
    $e = new RuntimeException('x');

    expect(ExceptionAttributes::from($e))->not->toHaveKey('exception.source')
        ->and(ExceptionAttributes::from($e, withSource: true)['exception.source'])->toContain('> ');

    $tracer = new Tracer(basePath: dirname(__DIR__, 3), exceptionSource: true);
    foreach ([$tracer->startSpan('normal'), $tracer->startDetachedSpan('http')] as $span) {
        $span->recordException($e);
        expect($span->events()[0]->attributes['exception.source'])->toContain('> ')
            ->and($span->events()[0]->attributes['exception.file'])->toStartWith('tests/');
    }
});

it('captures ordered causes and structured frames without arguments even when PHP collects them', function () {
    $before = ini_set('zend.exception_ignore_args', '0');

    try {
        $make = static fn (string $secret) => new LogicException('root failure', 37);
        $cause = $make('unlabelled-secret-never-export');
        $outer = new RuntimeException('wrapper failure', 19, $cause);
        $attributes = ExceptionAttributes::from($outer, dirname(__DIR__, 3));
        $chain = json_decode($attributes['exception.chain'], true, flags: JSON_THROW_ON_ERROR);

        expect($chain['version'])->toBe(1)
            ->and($chain['truncated'])->toBeFalse()
            ->and(array_column($chain['exceptions'], 'type'))->toBe([RuntimeException::class, LogicException::class])
            ->and(array_column($chain['exceptions'], 'code'))->toBe([19, 37])
            ->and($chain['exceptions'][1]['frames'][0]['file'])->toBe('tests/Unit/Support/ExceptionAttributesTest.php')
            ->and($chain['exceptions'][1]['frames'][0]['line'])->toBe($cause->getLine())
            ->and($chain['exceptions'][1]['frames'][0]['in_app'])->toBeTrue()
            ->and(json_encode($attributes))->not->toContain('unlabelled-secret-never-export', '"args"', '"object"');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
});

it('bounds deep stacks and cause chains and explicitly marks missing evidence', function () {
    $recurse = function (int $depth) use (&$recurse): Throwable {
        return $depth === 0 ? new RuntimeException('deep') : $recurse($depth - 1);
    };
    $error = $recurse(100);
    $chain = json_decode(ExceptionAttributes::from($error)['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
    $frames = $chain['exceptions'][0]['frames'];
    expect($frames)->toHaveCount(64)
        ->and($frames[0]['index'])->toBe(0)
        ->and(end($frames)['index'])->toBe(count($error->getTrace()))
        ->and($chain['exceptions'][0]['frames_omitted'])->toBe(count($error->getTrace()) + 1 - 64);

    for ($i = 0; $i < 10; $i++) {
        $error = new RuntimeException('wrapper '.$i, 0, $error);
    }
    $chain = json_decode(ExceptionAttributes::from($error)['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
    expect($chain['exceptions'])->toHaveCount(8)
        ->and($chain['truncated'])->toBeTrue();
});

it('does not mistake a sibling directory for the application root', function () {
    $error = new RuntimeException('path boundary');
    $attributes = ExceptionAttributes::from($error, dirname(__DIR__).'/Supp');
    expect($attributes['exception.file'])->toBe($error->getFile());
});

it('keeps the application callsite buried between both retained ends of a vendor stack', function () {
    $error = new RuntimeException('transport failure');
    // PHP-shaped frames: the app callsite is deliberately outside the head
    // and tail windows, with an unrelated directory that must not win first.
    $trace = array_fill(0, 110, ['file' => '/srv/app/vendor/client/Transport.php', 'line' => 12, 'function' => 'send', 'class' => 'Client', 'type' => '->']);
    $trace[40]['file'] = '/srv/app-other/NotOurApplication.php';
    $trace[49] = ['file' => '/srv/app/app/Jobs/Sync.php', 'line' => 73, 'function' => 'handle', 'class' => 'Sync', 'type' => '->'];
    (new ReflectionProperty(Exception::class, 'trace'))->setValue($error, $trace);
    (new ReflectionProperty(Exception::class, 'file'))->setValue($error, '/srv/app/vendor/client/Transport.php');

    $chain = json_decode(ExceptionAttributes::from($error, '/srv/app')['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
    $frames = $chain['exceptions'][0]['frames'];
    $app = array_values(array_filter($frames, fn ($frame) => $frame['in_app']));
    expect($frames)->toHaveCount(64)
        ->and($app)->toHaveCount(1)
        ->and($app[0])->toMatchArray(['index' => 50, 'file' => 'app/Jobs/Sync.php', 'line' => 73, 'class' => 'Sync', 'function' => 'handle', 'call_type' => '->'])
        ->and($chain['exceptions'][0]['frames_omitted'])->toBe(47);
});

it('refuses oversized fields whole without losing the cause and marks the omission', function () {
    $error = new RuntimeException(str_repeat('x', 2_097_152).'https://alice:secret@host.example', 0, new LogicException('cause'));
    $chain = json_decode(ExceptionAttributes::from($error)['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
    $span = (new Tracer)->startSpan('oversized message');
    $span->recordException($error);
    expect($chain['fields_omitted'])->toBeGreaterThan(0)
        ->and($chain['exceptions'][0]['message'])->toBe('[omitted: capture byte limit]')
        ->and($chain['exceptions'][1]['message'])->toBe('cause')
        ->and($span->events())->toHaveCount(1)
        ->and($span->events()[0]->attributes['exception.message'])->toBe('[omitted: capture byte limit]');
});

it('captures only opted-in named arguments and redacts them before they enter attributes', function () {
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        $error = ArgumentFailure::make(
            url: 'https://user:url-secret@api.example/orders?token=query-secret',
            payload: ['attempt' => 3, 'password' => ['nested-secret'], 'enabled' => false, 'optional' => null],
            credential: 'attribute-secret', password: 'named-secret', unlisted: 'unlisted-secret', region: 'eu-west',
        );
        $redactor = Redactor::fromConfig([]);
        $redactor->redactUsing(fn ($key, $value) => $key === 'exception.argument.options' ? '[custom]' : null);
        $policy = new ExceptionArguments(true, ['url', 'payload', 'credential', 'password', 'options'], $redactor);
        $attrs = ExceptionAttributes::from($error, arguments: $policy);
        $chain = json_decode($attrs['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
        $frame = $chain['exceptions'][0]['frames'][1];
        $args = array_column($frame['arguments'], 'value', 'name');

        expect($frame['arguments_status'])->toBe('captured')
            ->and($args['url'])->toContain('api.example/orders')
            ->and($args['payload'])->toBe(['attempt' => 3, 'password' => '[REDACTED]', 'enabled' => false, 'optional' => null])
            ->and($args['credential'])->toBe('[REDACTED]')
            ->and($args['password'])->toBe('[REDACTED]')
            ->and($args['unlisted'])->toBe('[omitted: not allowlisted]')
            ->and($args['options'])->toBe('[custom]')
            ->and(json_encode($attrs))->not->toContain('url-secret', 'query-secret', 'nested-secret', 'attribute-secret', 'named-secret', 'unlisted-secret')
            ->and($attrs['exception.stacktrace'])->not->toContain('api.example/orders')
            ->and($attrs['exception.group'])->toBe(ExceptionAttributes::from($error)['exception.group']);

        $exported = json_decode($redactor->value('exception.chain', $attrs['exception.chain']), true, flags: JSON_THROW_ON_ERROR);
        expect($exported['exceptions'][0]['frames'][1]['arguments'])->toBe($frame['arguments']);
        expect(ExceptionAttributes::from($error, arguments: new ExceptionArguments(false, ['url']))['exception.chain'])
            ->not->toContain('api.example/orders', 'arguments_status');
        expect(ExceptionAttributes::from($error, arguments: new ExceptionArguments(true))['exception.chain'])
            ->not->toContain('api.example/orders');
        // Disabling/replacing normal redaction cannot disable the mandatory
        // argument credential rules, even for an allowlisted parameter.
        $disabled = Redactor::fromConfig(['enabled' => false, 'replace_defaults' => true]);
        $json = ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['url', 'payload', 'password'], $disabled))['exception.chain'];
        expect($json)->toContain('api.example/orders')->not->toContain('url-secret', 'query-secret', 'nested-secret', 'named-secret');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
});

it('reports absent PHP arguments without changing the ini setting or inventing values', function () {
    $before = ini_set('zend.exception_ignore_args', '1');
    try {
        $error = ArgumentFailure::make('https://api.example', [], 'secret', 'secret', 'secret');
        $chain = json_decode(ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['url']))['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
        expect($chain['exceptions'][0]['frames'][1]['arguments_status'])->toBe('unavailable')
            ->and($chain['exceptions'][0]['frames'][1]['arguments'])->toBe([])
            ->and(ini_get('zend.exception_ignore_args'))->toBe('1');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
});

it('bounds recursive values and refuses objects resources and oversized arguments without invoking them', function () {
    $before = ini_set('zend.exception_ignore_args', '0');
    $resource = fopen('php://memory', 'r+');
    try {
        $object = new class implements JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new LogicException('must not serialize');
            }

            public function __toString(): string
            {
                throw new LogicException('must not stringify');
            }
        };
        $cycle = [];
        $cycle['self'] = &$cycle;
        $error = ArgumentFailure::make('https://api.example', ['cycle' => $cycle, 'object' => $object, 'resource' => $resource, 'infinity' => INF], 'secret', 'secret', 'secret', str_repeat('x', 16384).'long-secret');
        $json = ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['payload', 'options']))['exception.chain'];
        $chain = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $args = array_column($chain['exceptions'][0]['frames'][1]['arguments'], 'value', 'name');
        expect($args['payload']['cycle']['self'])->toBe('[omitted: argument depth limit]')
            ->and($args['payload']['object'])->toBe('[omitted: object]')
            ->and($args['payload']['resource'])->toBe('[omitted: resource]')
            ->and($args['payload']['infinity'])->toBe('[omitted: non-finite number]')
            ->and($args['options'])->toBe('[omitted: argument byte limit]')
            ->and($json)->not->toContain('long-secret');

        foreach ([16 => array_fill(0, 16, 7), 17 => '[omitted: argument item limit]'] as $size => $expected) {
            $error = ArgumentFailure::make('https://api.example', array_fill(0, $size, 7), 'secret', 'secret', 'secret');
            $chain = json_decode(ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['payload']))['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
            expect($chain['exceptions'][0]['frames'][1]['arguments'][1]['value'])->toBe($expected);
        }
        $error = ArgumentFailure::make('https://api.example', [str_repeat('x', 16385) => 'hidden-value'], 'secret', 'secret', 'secret', ...range(1, 20));
        $chain = json_decode(ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['payload', 'options']))['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
        $frame = $chain['exceptions'][0]['frames'][1];
        expect($frame['arguments'][1]['value'])->toBe('[omitted: argument byte limit]')
            ->and($frame['arguments_status'])->toBe('limited')
            ->and($frame['arguments'])->toHaveCount(16)
            ->and($frame['arguments'][15])->toBe(['name' => 'options', 'value' => 11]);
    } finally {
        fclose($resource);
        ini_set('zend.exception_ignore_args', $before);
    }
});

function recursiveArgumentFailure(string $url, int $depth, bool $retry = false): Throwable
{
    return $depth > 0 ? recursiveArgumentFailure($url, $depth - 1, $retry) : new RuntimeException('root message retained');
}

it('bounds arguments across causes without consuming the stack and message budget', function () {
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        $error = new RuntimeException('outer message retained', previous: recursiveArgumentFailure(str_repeat('x', 4096), 80));
        $attrs = ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['url', 'depth']));
        $chain = json_decode($attrs['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
        $without = json_decode(ExceptionAttributes::from($error)['exception.chain'], true, flags: JSON_THROW_ON_ERROR);
        $frames = $chain['exceptions'][1]['frames'];
        expect(array_column($chain['exceptions'], 'message'))->toBe(['outer message retained', 'root message retained'])
            ->and(array_column($frames, 'file'))->toBe(array_column($without['exceptions'][1]['frames'], 'file'))
            ->and($attrs['exception.chain'])->toContain('[omitted: argument byte limit]', 'limited')
            ->and(strlen($attrs['exception.chain']))->toBeLessThan(ExceptionAttributes::MAX_CHAIN_BYTES);
        $count = 0;
        foreach ($chain['exceptions'] as $cause) {
            foreach ($cause['frames'] as $frame) {
                $count += count($frame['arguments']);
            }
        }
        expect($count)->toBeLessThanOrEqual(128);
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
});

it('withholds argument values when a custom redaction hook fails and leaves unresolved closures unnamed', function () {
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        $redactor = Redactor::fromConfig([]);
        $redactor->redactUsing(fn () => throw new RuntimeException('policy unavailable'));
        $error = ArgumentFailure::make('custom-secret', [], 'secret', 'secret', 'secret');
        $json = ExceptionAttributes::from($error, arguments: new ExceptionArguments(true, ['url'], $redactor))['exception.chain'];
        $chain = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expect($chain['exceptions'][0]['frames'][1]['arguments'][0]['value'])->toBe('[REDACTED]')
            ->and($json)->not->toContain('custom-secret');

        $closure = static fn ($url) => new RuntimeException('closure');
        $json = ExceptionAttributes::from($closure('closure-secret'), arguments: new ExceptionArguments(true, ['url']))['exception.chain'];
        $chain = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expect($chain['exceptions'][0]['frames'][1]['arguments_status'])->toBe('unresolved')
            ->and($json)->not->toContain('closure-secret');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
});
