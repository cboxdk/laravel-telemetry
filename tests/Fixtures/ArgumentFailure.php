<?php

declare(strict_types=1);

namespace Cbox\Telemetry\Tests\Fixtures;

use RuntimeException;
use SensitiveParameter;

final class ArgumentFailure
{
    public static function make(string $url, mixed $payload, #[SensitiveParameter] string $credential, string $password, string $unlisted, mixed ...$options): RuntimeException
    {
        return new RuntimeException('argument failure');
    }
}
