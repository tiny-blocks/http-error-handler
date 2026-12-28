<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use RuntimeException;
use Stringable;

final readonly class TaggedName implements Stringable
{
    public function __construct(private ?string $name)
    {
    }

    public function __toString(): string
    {
        return ($this->name ?? throw new RuntimeException('The name was not loaded.'));
    }
}
