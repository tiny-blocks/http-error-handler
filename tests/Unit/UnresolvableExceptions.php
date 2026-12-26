<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use DomainException;
use RuntimeException;
use Throwable;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\MappedError;

final readonly class UnresolvableExceptions implements ExceptionMapping
{
    public function mappings(): ExceptionMappingTable
    {
        return ExceptionMappingTable::create()
            ->whenSubclassOf(baseException: RuntimeException::class)
            ->resolvesWith(
                resolver: static fn(Throwable $exception): MappedError => throw new DomainException(
                    'The rule cannot be resolved.'
                )
            );
    }
}
