<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use LogicException;
use RuntimeException;
use TinyBlocks\Http\ErrorHandler\ReportingContext;

final class UnavailableContext extends RuntimeException implements ReportingContext
{
    public function reportingTags(): array
    {
        throw new LogicException('The tags were not loaded.');
    }
}
