<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final readonly class CompositeErrorReporter implements ErrorReporter
{
    private function __construct(private array $reporters)
    {
    }

    public static function create(): CompositeErrorReporter
    {
        return new CompositeErrorReporter(reporters: []);
    }

    public function with(ErrorReporter $reporter): CompositeErrorReporter
    {
        return new CompositeErrorReporter(reporters: [
            ...$this->reporters,
            ContainedErrorReporter::from(reporter: $reporter)
        ]);
    }

    public function report(ReportedError $error): void
    {
        foreach ($this->reporters as $reporter) {
            $reporter->report(error: $error);
        }
    }
}
