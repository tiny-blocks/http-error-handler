<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Generator;
use Throwable;
use TinyBlocks\Collection\Collection;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;

/** @extends Collection<Throwable> */
final class PreviousExceptions extends Collection
{
    public static function of(Throwable $exception): PreviousExceptions
    {
        return PreviousExceptions::createLazyFromClosure(factory: static function () use ($exception): Generator {
            $previous = $exception->getPrevious();

            while (!is_null($previous)) {
                yield $previous;

                $previous = $previous->getPrevious();
            }
        });
    }

    public function describedWith(ErrorHandlingSettings $settings): array
    {
        return $this
            ->map(static fn(Throwable $previous): array => $settings->logErrorDetails
                ? [
                    'message'   => $previous->getMessage(),
                    'exception' => $previous::class,
                    'file'      => $previous->getFile(),
                    'line'      => $previous->getLine()
                ]
                : ['message' => $previous->getMessage(), 'exception' => $previous::class])
            ->elements();
    }
}
