<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Psr\Http\Message\ServerRequestInterface;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;

final readonly class MessageRule
{
    /** @param Closure(ErrorPayload, ServerRequestInterface): string $resolver */
    public function __construct(private Closure $resolver)
    {
    }

    public function messageOf(
        ErrorPayload $payload,
        ServerRequestInterface $request,
        FailureContainment $containment
    ): string {
        return $containment->recovering(
            attempt: fn(): string => ($this->resolver)($payload, $request),
            recovery: static fn(): string => $payload->message
        );
    }
}
