<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use Psr\Http\Message\ResponseInterface;
use Throwable;
use TinyBlocks\Http\ErrorHandler\Internal\FailureContainment;

final readonly class RenderedResponse
{
    private const string CONTENT_LENGTH = 'Content-Length';
    private const string CONTENT_ENCODING = 'Content-Encoding';

    private function __construct(
        private ErrorBody $body,
        private Throwable $exception,
        private ErrorResponse $errorResponse
    ) {
    }

    public static function of(ErrorBody $body, Throwable $exception, ErrorResponse $errorResponse): RenderedResponse
    {
        return new RenderedResponse(body: $body, exception: $exception, errorResponse: $errorResponse);
    }

    public function toResponse(FailureContainment $containment): ResponseInterface
    {
        $response = $containment->recovering(
            attempt: fn(): ResponseInterface => $this->body->toResponse(details: $this->errorResponse->details()),
            recovery: fn(): ResponseInterface => $this->body->toResponse(details: [])
        );

        foreach ($this->errorResponse->headers() as $name => $value) {
            $response = $response->withHeader((string)$name, (array)$value);
        }

        $response = $response->withoutHeader(self::CONTENT_LENGTH)->withoutHeader(self::CONTENT_ENCODING);

        return $containment->recovering(
            attempt: fn(): ResponseInterface => AllowedMethods::offeredBy(exception: $this->exception)
                ->applyTo(response: $response),
            recovery: static fn(): ResponseInterface => $response
        );
    }
}
