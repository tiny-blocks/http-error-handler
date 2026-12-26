<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use RuntimeException;

final class MethodRefused extends RuntimeException
{
    public function __construct(private readonly mixed $allowedMethods)
    {
        parent::__construct(message: 'Method not allowed.', code: 405);
    }

    public function getAllowedMethods(): mixed
    {
        return $this->allowedMethods;
    }
}
