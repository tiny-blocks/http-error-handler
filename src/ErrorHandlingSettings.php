<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler;

/**
 * Settings controlling the logging, the verbosity, and the format of the error responses produced by
 * {@see ErrorMiddleware}.
 *
 * <p>The format is {@see ErrorFormat::CODE_AND_MESSAGE} until {@see ErrorHandlingSettings::withFormat()} names another
 * one.</p>
 */
final readonly class ErrorHandlingSettings
{
    private function __construct(
        public ErrorFormat $format,
        public bool $logErrors,
        public bool $logErrorDetails,
        public bool $displayErrorDetails
    ) {
    }

    /**
     * Creates an ErrorHandlingSettings from the given flags.
     *
     * @param bool $logErrors Whether to enable error logging when a logger is provided.
     * @param bool $logErrorDetails Whether to include file, line, and trace in the log context. The trace names the
     *                              functions and never their arguments.
     * @param bool $displayErrorDetails Whether to include the exception in the generic 500 response, with its message,
     *                                  class, file, line, trace, and previous exceptions. The trace names the
     *                                  functions and never their arguments.
     * @return ErrorHandlingSettings The configured settings instance.
     */
    public static function from(
        bool $logErrors,
        bool $logErrorDetails,
        bool $displayErrorDetails
    ): ErrorHandlingSettings {
        return new ErrorHandlingSettings(
            format: ErrorFormat::CODE_AND_MESSAGE,
            logErrors: $logErrors,
            logErrorDetails: $logErrorDetails,
            displayErrorDetails: $displayErrorDetails
        );
    }

    /**
     * Creates an ErrorHandlingSettings with all flags disabled.
     *
     * @return ErrorHandlingSettings The default settings instance.
     */
    public static function default(): ErrorHandlingSettings
    {
        return ErrorHandlingSettings::from(
            logErrors: false,
            logErrorDetails: false,
            displayErrorDetails: false
        );
    }

    /**
     * Returns a copy of the ErrorHandlingSettings with the format replaced.
     *
     * @param ErrorFormat $format The format of the body of every error response.
     * @return ErrorHandlingSettings The settings carrying the format.
     */
    public function withFormat(ErrorFormat $format): ErrorHandlingSettings
    {
        return clone($this, ['format' => $format]);
    }
}
