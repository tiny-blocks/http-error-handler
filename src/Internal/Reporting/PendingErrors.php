<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use TinyBlocks\Collection\Collection;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final class PendingErrors
{
    private ?Collection $errors = null;

    private function __construct(private readonly ContainedErrorReporter $reporter)
    {
    }

    public static function forwardedTo(ContainedErrorReporter $reporter): PendingErrors
    {
        return new PendingErrors(reporter: $reporter);
    }

    public function keep(ReportedError $error): void
    {
        if (is_null($this->errors)) {
            register_shutdown_function(function (): void {
                $this->forward();
                $this->errors = null;
            });
        }

        $this->errors = ($this->errors ?? Collection::createFromEmpty())->add($error);
    }

    public function forward(): void
    {
        $errors = $this->errors;

        if (is_null($errors) || $errors->isEmpty()) {
            return;
        }

        $this->errors = Collection::createFromEmpty();

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $errors->each(fn(ReportedError $error) => $this->reporter->report(error: $error));
    }
}
