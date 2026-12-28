<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use Throwable;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\Internal\ExceptionDetails;
use TinyBlocks\Http\ErrorHandler\Internal\PreviousExceptions;

final readonly class FallbackResponse implements ErrorResponse
{
    private function __construct(private array $details, private ErrorPayload $payload)
    {
    }

    public static function from(ErrorHandlingSettings $settings, Throwable $exception): FallbackResponse
    {
        $clientError = ClientErrorStatus::from(exception: $exception);

        return is_null($clientError)
            ? FallbackResponse::internalError(settings: $settings, exception: $exception)
            : new FallbackResponse(details: [], payload: FallbackPayload::of(status: $clientError));
    }

    public static function internalError(ErrorHandlingSettings $settings, Throwable $exception): FallbackResponse
    {
        return new FallbackResponse(
            details: $settings->displayErrorDetails ? [
                'reason' => $exception->getMessage(),
                ...ExceptionDetails::withTraceLines(exception: $exception)->toArray(),
                ...array_filter(['previous' => PreviousExceptions::of(exception: $exception)->located()])
            ] : [],
            payload: FallbackPayload::of(status: Code::INTERNAL_SERVER_ERROR)
        );
    }

    public function mapped(): null
    {
        return null;
    }

    public function details(): array
    {
        return $this->details;
    }

    public function headers(): array
    {
        return [];
    }

    public function payload(): ErrorPayload
    {
        return $this->payload;
    }
}
