<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use TinyBlocks\Collection\Collection;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final readonly class CompositeErrorReporter implements ErrorReporter
{
    private function __construct(private Collection $reporters)
    {
    }

    public static function create(): CompositeErrorReporter
    {
        return new CompositeErrorReporter(reporters: Collection::createFromEmpty());
    }

    public function with(ErrorReporter $reporter): CompositeErrorReporter
    {
        return new CompositeErrorReporter(
            reporters: $this->reporters->add(ContainedErrorReporter::from(reporter: $reporter))
        );
    }

    public function report(ReportedError $error): void
    {
        $this->reporters->each(
            static fn(ContainedErrorReporter $reporter) => $reporter->report(error: $error)
        );
    }
}
