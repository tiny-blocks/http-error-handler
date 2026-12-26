<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final class AccumulatingReporter implements ErrorReporter
{
    /** @var ReportedError[] */
    public array $errors = [];

    public function report(ReportedError $error): void
    {
        $this->errors[] = $error;
    }
}
