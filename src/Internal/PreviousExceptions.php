<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Generator;
use Throwable;
use TinyBlocks\Collection\Collection;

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

    public function named(): array
    {
        return $this
            ->map(static fn(Throwable $previous): array => [
                'message'   => $previous->getMessage(),
                'exception' => get_debug_type($previous)
            ])
            ->elements();
    }

    public function located(): array
    {
        return $this
            ->map(static fn(Throwable $previous): array => [
                'message'   => $previous->getMessage(),
                'exception' => get_debug_type($previous),
                'file'      => $previous->getFile(),
                'line'      => $previous->getLine()
            ])
            ->elements();
    }
}
