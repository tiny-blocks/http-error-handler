<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Throwable;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\MappedError;
use TinyBlocks\Http\ErrorHandler\PrioritizedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final readonly class PriorityRule
{
    /** @param Closure(?MappedError, Code): ReportingPriority $resolver */
    public function __construct(private Closure $resolver)
    {
    }

    public function priorityOf(
        ?MappedError $mapped,
        Code $status,
        Throwable $exception,
        FailureContainment $containment
    ): ReportingPriority {
        return $containment->recovering(
            attempt: fn(): ReportingPriority => $exception instanceof PrioritizedError
                ? $exception->reportingPriority()
                : ($this->resolver)($mapped, $status),
            recovery: static fn(): ReportingPriority => ReportingPriority::from(mapped: $mapped, status: $status)
        );
    }
}
