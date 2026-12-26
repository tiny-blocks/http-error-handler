<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

final class UnavailableLogger extends AbstractLogger
{
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        throw new RuntimeException('The log stream is closed.');
    }
}
