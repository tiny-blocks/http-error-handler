<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler;

use BackedEnum;
use Closure;
use Stringable;
use Throwable;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpHeaderMalformed;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpStatusOutOfRange;
use TinyBlocks\Http\ErrorHandler\Internal\Mapping\DefaultMappingEntry;
use TinyBlocks\Http\ErrorHandler\Internal\Mapping\DynamicMappedErrorResolver;
use TinyBlocks\Http\ErrorHandler\Internal\Mapping\FixedMappedErrorResolver;

/**
 * Intermediate builder closing a rule registered on an {@see ExceptionMappingTable}. A rule
 * resolves either to a fixed {@see MappedError} (<code>mapsTo</code>) or to one produced by a
 * closure that receives the matched throwable (<code>resolvesWith</code>).
 */
final readonly class ExceptionMappingRule
{
    public function __construct(private ExceptionMappingTable $table, private ExceptionMatcher $matcher)
    {
    }

    /**
     * Closes the rule with a fixed MappedError produced from the given fields.
     *
     * <p>The value of a header may be a {@see Stringable}, which is sent as its text, or a {@see BackedEnum}, which is
     * sent as its value. <code>Content-Length</code> and <code>Content-Encoding</code> are not sent, because the
     * middleware writes the body.</p>
     *
     * @param string $code Machine-readable error code.
     * @param Code|int $status HTTP response status code, one of the known HTTP error statuses.
     * @param string $message Human-readable error description.
     * @param array<string, string|Stringable|BackedEnum|array<string|Stringable|BackedEnum>> $headers Optional HTTP
     *                                                                                          response headers.
     * @return ExceptionMappingTable The table with the new rule appended.
     * @throws HttpHeaderMalformed If a header is not well-formed, or belongs to the connection.
     * @throws HttpStatusOutOfRange If the status is not a known HTTP error status.
     */
    public function mapsTo(string $code, Code|int $status, string $message, array $headers = []): ExceptionMappingTable
    {
        return $this->table->withEntry(
            entry: new DefaultMappingEntry(
                matcher: $this->matcher,
                resolver: new FixedMappedErrorResolver(
                    error: new MappedError(
                        code: $code,
                        status: $status,
                        message: $message,
                        headers: $headers
                    )
                )
            )
        );
    }

    /**
     * Closes the rule with a closure that produces a MappedError from the matched exception.
     *
     * <p>The closure parameter may be typed more specifically than {@see Throwable} when the
     * matcher guarantees the runtime type before the closure is invoked.</p>
     *
     * <p>When the closure throws, the middleware answers with the generic 500, and the matched exception and
     * the failure of the closure are both logged and reported. A closure that throws the matched exception itself
     * declines it, and the middleware treats it as an unmapped one.</p>
     *
     * @param Closure(Throwable): MappedError $resolver The closure to invoke with the matched exception.
     * @return ExceptionMappingTable The table with the new rule appended.
     */
    public function resolvesWith(Closure $resolver): ExceptionMappingTable
    {
        return $this->table->withEntry(
            entry: new DefaultMappingEntry(
                matcher: $this->matcher,
                resolver: new DynamicMappedErrorResolver(factory: $resolver)
            )
        );
    }
}
