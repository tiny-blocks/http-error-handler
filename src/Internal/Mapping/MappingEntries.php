<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Mapping;

use Throwable;
use TinyBlocks\Collection\Collection;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class MappingEntries extends Collection
{
    public function firstMappedErrorOf(Throwable $exception): ?MappedError
    {
        foreach ($this as $entry) {
            $mappedError = $entry->resolve($exception);

            if (!is_null($mappedError)) {
                return $mappedError;
            }
        }

        return null;
    }
}
