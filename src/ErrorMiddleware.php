<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\Internal\DefaultErrorMiddlewareBuilder;
use TinyBlocks\Http\ErrorHandler\Internal\ErrorLogger;
use TinyBlocks\Http\ErrorHandler\Internal\ErrorOutcome;
use TinyBlocks\Http\ErrorHandler\Internal\MessageRule;
use TinyBlocks\Http\ErrorHandler\Internal\PriorityRule;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\CompositeErrorReporter;
use TinyBlocks\Http\ErrorHandler\Internal\ResolvedRoute;
use TinyBlocks\Http\ErrorHandler\Reporters\SilentErrorReporter;

/**
 * PSR-15 middleware that captures exceptions thrown downstream, delegates to a consumer-provided
 * {@see ExceptionMapping}, and produces a structured JSON error response.
 *
 * <p>An unmapped exception falls back to a generic response, with the status of its code when that is a known 4xx and
 * with 500 otherwise, or is rethrown, depending on the builder configuration.</p>
 *
 * <p>Handling never throws. A rule that throws, a logger that throws, and a body that cannot be encoded all
 * end in an error response, and the exception the handler threw is still logged and reported.</p>
 */
final readonly class ErrorMiddleware implements MiddlewareInterface
{
    private function __construct(private ErrorOutcome $errorOutcome)
    {
    }

    /**
     * Builds an ErrorMiddleware from its configuration components.
     *
     * @param LoggerInterface|null $logger The logger to use for error logging, or <code>null</code> to disable logging.
     * @param Closure(ErrorPayload, ServerRequestInterface): string $message The rule settling the message the
     *                                                            response answers with.
     * @param ExceptionMappingTable $mappings The composed table that maps exceptions to error responses.
     * @param Closure(?MappedError, Code): ReportingPriority $priority The rule deriving a priority from the rule
     *                                                            that matched and the resolved status.
     * @param ErrorHandlingSettings $settings The settings controlling error display and logging behavior.
     * @param bool $fallbackOnUnmapped Whether to return a fallback response when no mapping matches.
     * @param ErrorReporter $reporter The reporter notified after the response is produced and logged. Defaults to
     *                                {@see SilentErrorReporter}, which forwards every report to no provider.
     * @return ErrorMiddleware The configured middleware instance.
     */
    public static function build(
        ?LoggerInterface $logger,
        Closure $message,
        ExceptionMappingTable $mappings,
        Closure $priority,
        ErrorHandlingSettings $settings,
        bool $fallbackOnUnmapped,
        ErrorReporter $reporter = new SilentErrorReporter()
    ): ErrorMiddleware {
        $errorOutcome = new ErrorOutcome(
            message: new MessageRule(resolver: $message),
            mappings: $mappings,
            priority: new PriorityRule(resolver: $priority),
            settings: $settings,
            errorReporter: CompositeErrorReporter::create()
                ->with(reporter: ErrorLogger::from(logger: $logger, settings: $settings))
                ->with(reporter: $reporter),
            fallbackOnUnmapped: $fallbackOnUnmapped
        );

        return new ErrorMiddleware(errorOutcome: $errorOutcome);
    }

    /**
     * Creates an ErrorMiddlewareBuilder for fluent configuration.
     *
     * @return ErrorMiddlewareBuilder The builder instance.
     */
    public static function create(): ErrorMiddlewareBuilder
    {
        return DefaultErrorMiddlewareBuilder::create();
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $tags = (ReportingTags::from(request: $request) ?? ReportingTags::pending());
        $route = (ResolvedRoute::from(request: $request) ?? ResolvedRoute::pending());
        $routed = $request
            ->withAttribute(ResolvedRoute::ATTRIBUTE_NAME, $route)
            ->withAttribute(ReportingTags::ATTRIBUTE_NAME, $tags);

        try {
            return $handler->handle($routed);
        } catch (Throwable $exception) {
            return $this->errorOutcome->resolve(
                tags: $tags,
                route: $route,
                request: $routed,
                exception: $exception
            );
        }
    }
}
