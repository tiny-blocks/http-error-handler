<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use RuntimeException;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;

final class CountingExceptions implements ExceptionMapping
{
    public int $readings = 0;

    public function mappings(): ExceptionMappingTable
    {
        $this->readings++;

        return ExceptionMappingTable::create()
            ->when(exceptionClass: RuntimeException::class)
            ->mapsTo(code: 'UPSTREAM_UNAVAILABLE', status: 503, message: 'The upstream is unavailable.');
    }
}
