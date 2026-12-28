<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Throwable;

final readonly class ExceptionDetails
{
    private function __construct(private string|array $trace, private Throwable $exception)
    {
    }

    public static function withTraceLines(Throwable $exception): ExceptionDetails
    {
        return new ExceptionDetails(trace: StackTrace::of(exception: $exception)->toLines(), exception: $exception);
    }

    public static function withInlineTrace(Throwable $exception): ExceptionDetails
    {
        return new ExceptionDetails(trace: StackTrace::of(exception: $exception)->toString(), exception: $exception);
    }

    public function toArray(): array
    {
        return [
            'exception' => get_debug_type($this->exception),
            'file'      => $this->exception->getFile(),
            'line'      => $this->exception->getLine(),
            'trace'     => $this->trace
        ];
    }
}
