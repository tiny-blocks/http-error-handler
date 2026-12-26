<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Psr\Log\AbstractLogger;
use Stringable;

final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array<mixed>> */
    public array $entries = [];

    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->entries[] = ['level' => $level, ...$context];
    }
}
