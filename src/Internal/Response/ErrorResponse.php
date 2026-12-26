<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\MappedError;

/**
 * Error the middleware answers with, which knows what it will say before it says it.
 *
 * <p>The payload is resolved first and rendered second by {@see RenderedResponse}, so the middleware reads
 * the status and the message from the values it already holds, never back out of a rendered response, and
 * whoever rewrites the message never has to parse one.</p>
 */
interface ErrorResponse
{
    /**
     * Returns the rule this error comes from.
     *
     * @return MappedError|null The rule that matched, or <code>null</code> when the answer is the fallback.
     */
    public function mapped(): ?MappedError;

    /**
     * Returns the entries the body holds next to the code and the message.
     *
     * @return array<array-key, mixed> The entries keyed by name, empty when there is nothing to add.
     */
    public function details(): array;

    /**
     * Returns the headers the response carries.
     *
     * @return array<array-key, mixed> The values keyed by header name.
     */
    public function headers(): array;

    /**
     * Returns the body about to be answered with, before the message is final.
     *
     * @return ErrorPayload The resolved code, status and message.
     */
    public function payload(): ErrorPayload;
}
