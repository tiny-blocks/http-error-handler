<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use Psr\Http\Message\ResponseInterface;
use Throwable;
use TinyBlocks\Http\ErrorHandler\Internal\FailureContainment;
use TinyBlocks\Http\Server\Response;

final readonly class RenderedResponse
{
    private function __construct(
        private string $message,
        private Throwable $exception,
        private ErrorResponse $errorResponse
    ) {
    }

    public static function of(string $message, Throwable $exception, ErrorResponse $errorResponse): RenderedResponse
    {
        return new RenderedResponse(message: $message, exception: $exception, errorResponse: $errorResponse);
    }

    public function toResponse(FailureContainment $containment): ResponseInterface
    {
        $payload = $this->errorResponse->payload();
        $body = ['code' => $payload->code, 'message' => $this->message];

        $response = $containment->recovering(
            attempt: fn(): ResponseInterface => Response::from(
                body: ($body + $this->errorResponse->details()),
                code: $payload->status
            ),
            recovery: static fn(): ResponseInterface => Response::from(body: $body, code: $payload->status)
        );

        foreach ($this->errorResponse->headers() as $name => $value) {
            $response = $response->withHeader((string)$name, (array)$value);
        }

        return $containment->recovering(
            attempt: fn(): ResponseInterface => AllowedMethods::offeredBy(exception: $this->exception)
                ->applyTo(response: $response),
            recovery: static fn(): ResponseInterface => $response
        );
    }
}
