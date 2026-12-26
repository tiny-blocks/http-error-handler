<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\MappedError;

final readonly class MappedResponse implements ErrorResponse
{
    private function __construct(private MappedError $mapped)
    {
    }

    public static function tryFrom(?MappedError $mapped): ?MappedResponse
    {
        return is_null($mapped) ? null : new MappedResponse(mapped: $mapped);
    }

    public function mapped(): MappedError
    {
        return $this->mapped;
    }

    public function details(): array
    {
        return $this->mapped->details;
    }

    public function headers(): array
    {
        return $this->mapped->headers;
    }

    public function payload(): ErrorPayload
    {
        return new ErrorPayload(
            code: $this->mapped->code,
            status: Code::from($this->mapped->status),
            message: $this->mapped->message,
            wasMapped: true
        );
    }
}
