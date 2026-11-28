<?php

declare(strict_types=1);

namespace Cbox\Telemetry\Support;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\RequestException;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Throwable;

/**
 * Builds the OTel-semconv exception attributes plus a Sentry-style
 * fingerprint, so downstream tools (Grafana, telemetry-ui) can group
 * identical failures into issues instead of merging everything by class.
 *
 * Framework-agnostic (no Laravel facades) — the base path is passed in so
 * file paths can be made project-relative.
 */
final class ExceptionAttributes
{
    /** Separate from the generic string cap: this is a bounded JSON document. */
    public const MAX_CHAIN_BYTES = 1_048_576;

    /**
     * @return array<string, scalar>
     */
    public static function from(Throwable $e, string $basePath = '', bool $withSource = false, ?ExceptionArguments $arguments = null): array
    {
        $chain = self::chain($e, $basePath, $arguments);
        $attributes = [
            'exception.type' => $e::class,
            'exception.message' => $chain['exceptions'][0]['message'],
            'exception.file' => self::relative($e->getFile(), $basePath),
            'exception.line' => $e->getLine(),
            // Compatibility text has no arguments either. The structured
            // document survives the generic text cap and carries omissions.
            'exception.stacktrace' => self::stacktrace($chain['exceptions'][0]['frames']),
            'exception.chain' => json_encode($chain, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            'exception.group' => self::fingerprint($e),
        ] + self::httpFailure($e);

        if ($withSource && ($source = self::source($e->getFile(), $e->getLine())) !== null) {
            $attributes['exception.source'] = $source;
        }

        return array_filter($attributes, static fn ($value): bool => $value !== '');
    }

    /**
     * Wire format, outermost exception first; frame zero is the throw site.
     * Arguments require an explicit policy; objects and locals never enter it.
     *
     * @return array{version: int, exceptions: non-empty-list<array{type: string, message: string, code: int|string, frames: list<array{index: int, file: string|null, line: int|null, class: string|null, function: string|null, call_type: string|null, in_app: bool, arguments?: list<array{name: string, value: mixed}>, arguments_status?: string}>, frames_omitted: int}>, truncated: bool, fields_omitted: int}
     */
    private static function chain(Throwable $error, string $basePath, ?ExceptionArguments $arguments): array
    {
        $exceptions = [];
        $remaining = 65_536;
        $omitted = 0;
        $argumentItems = 128; // Shared across every cause and retained frame.
        $argumentBytes = 8192; // Arguments cannot consume the frames' budget.
        $argumentField = static function (string $value) use (&$argumentBytes, &$omitted): string {
            if (strlen($value) > $argumentBytes) {
                $omitted++;

                return '[omitted: argument byte limit]';
            }
            $argumentBytes -= strlen($value);

            return $value;
        };

        // Refuse oversized fields whole, never cut a credential before the
        // redactor sees it. The shared string budget also bounds JSON escaping.
        $field = static function (string $value) use (&$remaining, &$omitted): string {
            $size = strlen($value);
            if ($size > 16_384 || $size > $remaining) {
                $omitted++;

                return '[omitted: capture byte limit]';
            }
            $remaining -= $size;

            return $value;
        };

        do {
            $trace = $error->getTrace();
            array_unshift($trace, ['file' => $error->getFile(), 'line' => $error->getLine()]);
            $indices = array_keys($trace);
            if (count($indices) > 64) {
                // Keep both ends AND the first app callsite, even when it is
                // buried between dozens of framework/middleware frames.
                $firstApp = 32;
                foreach ($trace as $index => $frame) {
                    if (isset($frame['file']) && self::inApp($frame['file'], $basePath)) {
                        $firstApp = $index;
                        break;
                    }
                }
                $indices = array_values(array_unique([...array_slice($indices, 0, 32), $firstApp, ...array_slice($indices, -31)]));
                if (count($indices) < 64) {
                    $indices[] = 32;
                }
                sort($indices);
            }

            $type = $field($error::class);
            $message = $field($error->getMessage());
            $code = $error->getCode();
            $frames = [];
            foreach ($indices as $index) {
                $frame = $trace[$index];
                $file = $frame['file'] ?? null;
                $frames[] = [
                    'index' => $index,
                    'file' => $file !== null ? $field(self::relative($file, $basePath)) : null,
                    'line' => $frame['line'] ?? null,
                    'class' => isset($frame['class']) ? $field($frame['class']) : null,
                    'function' => isset($frame['function']) ? $field($frame['function']) : null,
                    'call_type' => $frame['type'] ?? null,
                    'in_app' => $file !== null && self::inApp($file, $basePath),
                ] + ($arguments?->enabled === true ? $arguments->capture($frame, $argumentField, $argumentItems) : []);
            }
            $exceptions[] = [
                'type' => $type,
                'message' => $message,
                'code' => is_string($code) ? $field($code) : $code,
                'frames' => $frames,
                'frames_omitted' => count($trace) - count($frames),
            ];
            $error = $error->getPrevious();
        } while ($error !== null && count($exceptions) < 8);

        return ['version' => 1, 'exceptions' => $exceptions, 'truncated' => $error !== null, 'fields_omitted' => $omitted];
    }

    /** @param list<array{index: int, file: string|null, line: int|null, class: string|null, function: string|null, call_type: string|null, in_app: bool}> $frames */
    private static function stacktrace(array $frames): string
    {
        $lines = [];
        foreach ($frames as $frame) {
            if ($frame['index'] === 0) {
                continue; // exception.file/line already carries the throw site.
            }
            $site = $frame['file'] !== null ? $frame['file'].'('.($frame['line'] ?? 0).')' : '[internal function]';
            $lines[] = '#'.($frame['index'] - 1).' '.$site.': '.($frame['class'] ?? '').($frame['call_type'] ?? '').($frame['function'] ?? '').'()';
        }
        $last = $frames[count($frames) - 1] ?? null;
        $lines[] = '#'.($last['index'] ?? 0).' {main}';

        return implode("\n", $lines);
    }

    private static function inApp(string $file, string $basePath): bool
    {
        return self::isAppFile($file) && ($basePath === '' || self::relative($file, $basePath) !== $file);
    }

    /**
     * Fingerprint: exception class + the top in-app frame
     * (basename:line, ignoring vendor/) — machine-independent, so the same
     * error from the same site groups together across hosts and deploys.
     * HTTP failures also include their destination and observed failure signal.
     */
    public static function fingerprint(Throwable $e): string
    {
        // The stable identifier of an error is WHERE it is raised. Prefer
        // the throw site itself when it's app code (identical across every
        // occurrence of the same throw); fall back to the top in-app frame
        // when the throw is inside a framework/vendor.
        $site = self::isAppFile($e->getFile())
            ? basename($e->getFile()).':'.$e->getLine()
            : (self::topAppFrame($e) ?? basename($e->getFile()).':'.$e->getLine());

        $identity = $e::class.'@'.$site;
        $http = self::httpFailure($e);
        if ($http !== []) {
            $identity .= "\0http-v1\0".$http['exception.destination']."\0".$http['exception.failure'];
        }

        return substr(hash('sha256', $identity), 0, 12);
    }

    /**
     * Only typed HTTP evidence, never the ambient (incoming) request or a
     * guessed URL from free text. Wrappers keep their own type/callsite,
     * while a retained cause supplies the destination. Same bound as capture.
     * These optional client classes do not add runtime dependencies.
     *
     * @return array{'exception.destination': string, 'exception.failure': string}|array{}
     */
    private static function httpFailure(Throwable $error): array
    {
        for ($depth = 0; $error !== null && $depth < 8; $depth++, $error = $error->getPrevious()) {
            if ($error instanceof NetworkExceptionInterface || $error instanceof RequestExceptionInterface) {
                $uri = $error->getRequest()->getUri();
                $context = $error instanceof TransferException && method_exists($error, 'getHandlerContext') ? $error->getHandlerContext() : [];
                $errno = is_array($context) ? ($context['errno'] ?? null) : null;
                // Guzzle 8 removed handler context but retains this exact
                // cURL diagnostic prefix. Never parse arbitrary wrappers or URLs.
                if ((! is_int($errno) || $errno <= 0) && $error instanceof TransferException
                    && preg_match('/\AcURL error ([1-9][0-9]{0,2}): /', $error->getMessage(), $match) === 1) {
                    $errno = (int) $match[1];
                }
                $response = $error instanceof TransferException && method_exists($error, 'getResponse') ? $error->getResponse() : null;
                $status = $response instanceof ResponseInterface ? $response->getStatusCode() : null;
                $failure = match (true) {
                    is_int($errno) && $errno > 0 => 'curl:'.$errno,
                    $status !== null => 'http:'.$status,
                    default => 'type:'.$error::class,
                };
            } elseif ($error instanceof RequestException) {
                $uri = $error->response->effectiveUri();
                $failure = 'http:'.$error->response->status();
            } else {
                continue;
            }

            return ['exception.destination' => self::httpOrigin($uri), 'exception.failure' => $failure];
        }

        return [];
    }

    private static function httpOrigin(?UriInterface $uri): string
    {
        $scheme = strtolower($uri?->getScheme() ?? '');
        $host = strtolower(rtrim($uri?->getHost() ?? '', '.'));
        if ($host === '' || ! in_array($scheme, ['http', 'https'], true)) {
            return 'unknown';
        }

        // No credentials, path, query or fragment enter the group identity.
        return $scheme.'://'.$host.':'.($uri?->getPort() ?? ($scheme === 'https' ? 443 : 80));
    }

    private static function topAppFrame(Throwable $e): ?string
    {
        foreach ($e->getTrace() as $frame) {
            $file = $frame['file'] ?? null;

            if (is_string($file) && self::isAppFile($file)) {
                return basename($file).':'.(is_int($frame['line'] ?? null) ? $frame['line'] : 0);
            }
        }

        return null;
    }

    private static function isAppFile(string $file): bool
    {
        return $file !== '' && ! str_contains($file, '/vendor/');
    }

    private static function relative(string $file, string $basePath): string
    {
        $prefix = rtrim($basePath, '/').'/';
        if ($basePath !== '' && str_starts_with($file, $prefix)) {
            return substr($file, strlen($prefix));
        }

        return $file;
    }

    /**
     * The few source lines around the throw site — the "feels like Sentry"
     * bit. Opt-in (it reads the file). Never throws.
     */
    private static function source(string $file, int $line, int $pad = 6): ?string
    {
        if ($line < 1 || ! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $lines = FailSafe::guard(static fn () => file($file, FILE_IGNORE_NEW_LINES));

        if (! is_array($lines) || $lines === []) {
            return null;
        }

        $start = max(0, $line - 1 - $pad);
        $end = min(count($lines) - 1, $line - 1 + $pad);
        $out = [];

        for ($i = $start; $i <= $end; $i++) {
            $out[] = sprintf('%s%d| %s', $i + 1 === $line ? '> ' : '  ', $i + 1, (string) $lines[$i]);
        }

        // Bounded by the line window above, not by a byte cut — see
        // the note on the stack trace.
        return implode("\n", $out);
    }
}
