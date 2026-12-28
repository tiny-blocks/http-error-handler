<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use Psr\Http\Message\ResponseInterface;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorFormat;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\Server\Response;

final readonly class ErrorBody
{
    private const string PROBLEM_TYPE = 'about:blank';
    private const string PROBLEM_CONTENT_TYPE = 'application/problem+json';

    private function __construct(
        private Code $status,
        private array $entries,
        private array $defaults,
        private ?string $contentType
    ) {
    }

    public static function from(ErrorFormat $format, string $message, ErrorPayload $payload): ErrorBody
    {
        $status = $payload->status;

        return match ($format) {
            ErrorFormat::PROBLEM_DETAILS  => new ErrorBody(
                status: $status,
                entries: ['code' => $payload->code, 'status' => $status->value, 'detail' => $message],
                defaults: ['type' => self::PROBLEM_TYPE, 'title' => $status->message()],
                contentType: self::PROBLEM_CONTENT_TYPE
            ),
            ErrorFormat::CODE_AND_MESSAGE => new ErrorBody(
                status: $status,
                entries: ['code' => $payload->code, 'message' => $message],
                defaults: [],
                contentType: null
            )
        };
    }

    public function toResponse(array $details): ResponseInterface
    {
        $response = Response::from(body: ($this->entries + $details + $this->defaults), code: $this->status);

        return is_null($this->contentType) ? $response : $response->withHeader('Content-Type', $this->contentType);
    }
}
