<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use RuntimeException;
use Throwable;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\MappedError;

final readonly class ResolvedExceptions implements ExceptionMapping
{
    public function __construct(private MappedError $mapped)
    {
    }

    public function mappings(): ExceptionMappingTable
    {
        return ExceptionMappingTable::create()
            ->whenSubclassOf(baseException: RuntimeException::class)
            ->resolvesWith(resolver: fn(Throwable $exception): MappedError => $this->mapped);
    }
}
