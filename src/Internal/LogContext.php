<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\Internal\Response\FallbackPayload;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final readonly class LogContext
{
    private function __construct(private ReportedError $error, private ErrorHandlingSettings $settings)
    {
    }

    public static function from(ReportedError $error, ErrorHandlingSettings $settings): LogContext
    {
        return new LogContext(error: $error, settings: $settings);
    }

    public function toArray(): array
    {
        $exception = $this->error->exception;
        $previous = is_null($exception->getPrevious()) ? [] : [
            'previous' => $this->settings->logErrorDetails
                ? PreviousExceptions::of(exception: $exception)->located()
                : PreviousExceptions::of(exception: $exception)->named()
        ];
        $details = $this->settings->logErrorDetails
            ? ExceptionDetails::withInlineTrace(exception: $exception)->toArray()
            : [];

        return [
            'message'   => $exception->getMessage(),
            'exception' => get_debug_type($exception),
            'status'    => $this->error->status->value,
            'code'      => ($this->error->mapped->code ?? FallbackPayload::of(status: $this->error->status)->code),
            'method'    => $this->error->method,
            'path'      => $this->error->path,
            ...$details,
            ...$previous
        ];
    }
}
