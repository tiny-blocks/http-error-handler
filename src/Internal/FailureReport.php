<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Throwable;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final class FailureReport
{
    private function __construct()
    {
    }

    public static function of(ReportedError $error, Throwable $failure): ReportedError
    {
        return new ReportedError(
            path: $error->path,
            method: $error->method,
            status: Code::INTERNAL_SERVER_ERROR,
            priority: ReportingPriority::CRITICAL,
            exception: $failure,
            tags: $error->tags,
            route: $error->route,
            correlationId: $error->correlationId
        );
    }
}
