<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\Internal\Response\ErrorBody;
use TinyBlocks\Http\ErrorHandler\Internal\Response\ErrorResponse;
use TinyBlocks\Http\ErrorHandler\Internal\Response\FallbackResponse;
use TinyBlocks\Http\ErrorHandler\Internal\Response\MappedResponse;
use TinyBlocks\Http\ErrorHandler\Internal\Response\RenderedResponse;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingTags;

final readonly class ErrorOutcome
{
    public function __construct(
        private MessageRule $message,
        private ExceptionMappingTable $mappings,
        private PriorityRule $priority,
        private ErrorHandlingSettings $settings,
        private ErrorReporter $errorReporter,
        private bool $fallbackOnUnmapped
    ) {
    }

    public function resolve(
        ReportingTags $tags,
        ResolvedRoute $route,
        ServerRequestInterface $request,
        Throwable $exception
    ): ResponseInterface {
        $containment = new FailureContainment(exception: $exception);
        $errorResponse = $containment->recovering(
            attempt: fn(): ?ErrorResponse => MappedResponse::tryFrom(
                mapped: $this->mappings->mapTo(exception: $exception)
            ),
            recovery: fn(Throwable $failure): ?ErrorResponse => $failure === $exception
                ? null
                : FallbackResponse::internalError(settings: $this->settings, exception: $exception)
        );

        if (is_null($errorResponse) && !$this->fallbackOnUnmapped) {
            throw $exception;
        }

        $errorResponse ??= FallbackResponse::from(settings: $this->settings, exception: $exception);
        $payload = $errorResponse->payload();
        $message = $this->message->messageOf(payload: $payload, request: $request, containment: $containment);
        $response = RenderedResponse::of(
            body: ErrorBody::from(format: $this->settings->format, message: $message, payload: $payload),
            exception: $exception,
            errorResponse: $errorResponse
        )->toResponse(containment: $containment);

        $error = new ReportedError(
            path: $request->getUri()->getPath(),
            method: $request->getMethod(),
            status: $payload->status,
            priority: $this->priority->priorityOf(
                mapped: $errorResponse->mapped(),
                status: $payload->status,
                exception: $exception,
                containment: $containment
            ),
            exception: $exception,
            tags: $tags->toArray(),
            route: $route->pattern(),
            mapped: $errorResponse->mapped(),
            correlationId: RequestCorrelationId::from(request: $request)
        );

        $this->errorReporter->report($error);

        $containment->each(action: function (Throwable $failure) use ($error): void {
            $this->errorReporter->report(FailureReport::of(error: $error, failure: $failure));
        });

        return $response;
    }
}
