<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Psr\Log\LoggerInterface;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorMiddlewareBuilder;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\Exceptions\MappingNotConfigured;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\CompositeErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final readonly class DefaultErrorMiddlewareBuilder implements ErrorMiddlewareBuilder
{
    private function __construct(
        private Closure $message,
        private Closure $priority,
        private CompositeErrorReporter $reporter,
        private ErrorHandlingSettings $settings,
        private bool $fallbackOnUnmapped,
        private ?LoggerInterface $logger = null,
        private ?ExceptionMappingTable $mappings = null
    ) {
    }

    public static function create(): DefaultErrorMiddlewareBuilder
    {
        return new DefaultErrorMiddlewareBuilder(
            message: static fn(ErrorPayload $payload): string => $payload->message,
            priority: ReportingPriority::from(...),
            reporter: CompositeErrorReporter::create(),
            settings: ErrorHandlingSettings::default(),
            fallbackOnUnmapped: true
        );
    }

    public function build(): ErrorMiddleware
    {
        if (is_null($this->mappings)) {
            throw new MappingNotConfigured(
                message: 'No exception mapping was registered. Call withMapping or withMappings before building.'
            );
        }

        return ErrorMiddleware::build(
            logger: $this->logger,
            message: $this->message,
            mappings: $this->mappings,
            priority: $this->priority,
            settings: $this->settings,
            fallbackOnUnmapped: $this->fallbackOnUnmapped,
            reporter: $this->reporter
        );
    }

    public function withLogger(?LoggerInterface $logger): ErrorMiddlewareBuilder
    {
        return clone($this, ['logger' => $logger]);
    }

    public function withMapping(ExceptionMapping $mapping): ErrorMiddlewareBuilder
    {
        $rules = $mapping->mappings();

        return clone($this, ['mappings' => ($this->mappings?->mergedWith(other: $rules) ?? $rules)]);
    }

    public function withMessage(Closure $resolver): ErrorMiddlewareBuilder
    {
        return clone($this, ['message' => $resolver]);
    }

    public function withMappings(ExceptionMapping ...$mappings): ErrorMiddlewareBuilder
    {
        return array_reduce(
            $mappings,
            static fn(ErrorMiddlewareBuilder $builder, ExceptionMapping $mapping): ErrorMiddlewareBuilder
                => $builder->withMapping(mapping: $mapping),
            $this
        );
    }

    public function withPriority(Closure $resolver): ErrorMiddlewareBuilder
    {
        return clone($this, ['priority' => $resolver]);
    }

    public function withReporter(ErrorReporter $reporter): ErrorMiddlewareBuilder
    {
        return clone($this, ['reporter' => $this->reporter->with(reporter: $reporter)]);
    }

    public function withSettings(ErrorHandlingSettings $settings): ErrorMiddlewareBuilder
    {
        return clone($this, ['settings' => $settings]);
    }

    public function withFallbackOnUnmapped(bool $fallbackOnUnmapped): ErrorMiddlewareBuilder
    {
        return clone($this, ['fallbackOnUnmapped' => $fallbackOnUnmapped]);
    }
}
