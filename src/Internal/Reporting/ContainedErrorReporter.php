<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Throwable;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final readonly class ContainedErrorReporter implements ErrorReporter
{
    private const string CONTROL_CHARACTERS = "\0..\37\177";

    private function __construct(private ErrorReporter $reporter)
    {
    }

    public static function from(ErrorReporter $reporter): ContainedErrorReporter
    {
        return new ContainedErrorReporter(reporter: $reporter);
    }

    public function report(ReportedError $error): void
    {
        try {
            $this->reporter->report($error);
        } catch (Throwable $failure) {
            if (function_exists('error_log')) {
                $template = 'The logger or a reporter threw %s: %s';
                $entry = sprintf($template, get_debug_type($failure), $failure->getMessage());

                error_log(addcslashes($entry, self::CONTROL_CHARACTERS));
            }
        }
    }
}
