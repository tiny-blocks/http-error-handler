<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use RuntimeException;
use TinyBlocks\Http\ErrorHandler\PrioritizedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final class UndecidedException extends RuntimeException implements PrioritizedError
{
    public function reportingPriority(): ReportingPriority
    {
        throw new RuntimeException('The priority is unknown.');
    }
}
