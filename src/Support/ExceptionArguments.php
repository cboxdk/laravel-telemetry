<?php

declare(strict_types=1);

namespace Cbox\Telemetry\Support;

use Cbox\Telemetry\Contracts\RedactsTelemetry;
use Closure;
use ReflectionFunction;
use ReflectionMethod;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

/** Opt-in, bounded projection. Raw arguments never enter telemetry buffers. */
final class ExceptionArguments
{
    private readonly Redactor $baseline;

    /** @param list<string> $allowlist Exact PHP parameter names, without $. */
    public function __construct(
        public readonly bool $enabled = false,
        private readonly array $allowlist = [],
        private readonly ?RedactsTelemetry $redactor = null,
    ) {
        // Argument capture cannot opt out of the built-in credential rules.
        // Do not truncate before the application's custom policy has run.
        $this->baseline = Redactor::fromConfig(['max_value_length' => 0]);
    }

    /**
     * @param  array{function?: string, class?: string, args?: array<array-key, mixed>}  $frame
     * @param  Closure(string): string  $field  Shared document string budget.
     * @return array{arguments: list<array{name: string, value: mixed}>, arguments_status: string}
     */
    public function capture(array $frame, Closure $field, int &$remaining): array
    {
        if (! $this->enabled) {
            return ['arguments' => [], 'arguments_status' => 'disabled'];
        }
        $result = ['arguments' => [], 'arguments_status' => 'unavailable'];
        if (! isset($frame['function'])) {
            return ['arguments' => [], 'arguments_status' => 'throw_site'];
        }
        if (! isset($frame['args'])) {
            return $result;
        }
        try {
            // Never autoload, instantiate a receiver or execute a callable.
            if (isset($frame['class']) && class_exists($frame['class'], false) && method_exists($frame['class'], $frame['function'])) {
                $reflection = new ReflectionMethod($frame['class'], $frame['function']);
            } elseif (! isset($frame['class']) && function_exists($frame['function'])) {
                $reflection = new ReflectionFunction($frame['function']);
            } else {
                return ['arguments' => [], 'arguments_status' => 'unresolved'];
            }
            $parameters = $reflection->getParameters();
            $last = $parameters[count($parameters) - 1] ?? null;
            $variadic = $last?->isVariadic() === true ? $last : null;
            $result['arguments_status'] = 'captured';
            foreach ($frame['args'] as $position => $value) {
                if (count($result['arguments']) >= 16 || $remaining <= 0) {
                    $result['arguments_status'] = 'limited';
                    break;
                }
                $remaining--;
                $parameter = is_int($position) ? ($parameters[$position] ?? $variadic) : $variadic;
                if ($parameter === null) {
                    $result['arguments_status'] = 'unresolved';

                    continue; // No positional guesses without a real name.
                }
                $name = $parameter->getName();
                $safe = match (true) {
                    $value instanceof SensitiveParameterValue,
                    $parameter->getAttributes(SensitiveParameter::class) !== [] => '[REDACTED]',
                    ! in_array($name, $this->allowlist, true) => '[omitted: not allowlisted]',
                    default => $this->value($name, $value, $field, $remaining),
                };
                $result['arguments'][] = ['name' => $field($name), 'value' => $safe];
            }

            return $result;
        } catch (Throwable) {
            // A reflection or replacement-redactor failure never exports raw
            // arguments, nor loses the exception's ordinary frames/causes.
            return ['arguments' => [], 'arguments_status' => 'withheld'];
        }
    }

    /** @param Closure(string): string $field */
    private function value(string $name, mixed $value, Closure $field, int &$remaining, int $depth = 0): mixed
    {
        $key = 'exception.argument.'.$name;
        if ($value instanceof SensitiveParameterValue || $this->baseline->keyIsSensitive($key) || $this->redactor?->keyIsSensitive($key)) {
            return '[REDACTED]';
        }
        if (is_object($value)) {
            return '[omitted: object]';
        }
        if (is_resource($value) || gettype($value) === 'resource (closed)') {
            return '[omitted: resource]';
        }
        if (is_array($value)) {
            if ($depth >= 2) {
                return '[omitted: argument depth limit]';
            }
            // Refuse wide arrays whole rather than implying the prefix is all.
            if (count($value) > 16 || count($value) > $remaining) {
                return '[omitted: argument item limit]';
            }
            $safe = [];
            foreach ($value as $child => $item) {
                if ($remaining <= 0) {
                    return '[omitted: argument item limit]';
                }
                if (is_string($child) && strlen($child) > 16_384) {
                    return '[omitted: argument byte limit]';
                }
                $remaining--;
                $safeKey = is_string($child) ? $field($this->scrub('exception.argument.key', $child)) : $child;
                $safe[$safeKey] = $this->value($name.'.'.$child, $item, $field, $remaining, $depth + 1);
            }

            return $safe;
        }
        if (is_float($value) && ! is_finite($value)) {
            return '[omitted: non-finite number]';
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        $text = Cast::string($value);
        $safe = $this->scrub($key, $text);

        return is_string($value) || $safe !== $text ? $field($safe) : $value;
    }

    private function scrub(string $key, string $value): string
    {
        // Refuse whole, never cut a credential before either redaction pass.
        if (strlen($value) > 16_384) {
            return '[omitted: argument byte limit]';
        }
        if ($this->baseline->valueLooksLikeCredential($value) || $this->redactor?->valueLooksLikeCredential($value)) {
            return '[REDACTED]';
        }
        $safe = $this->baseline->value($key, $value);

        return $this->redactor?->value($key, $safe) ?? $safe;
    }
}
