<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Throwable;
use TinyBlocks\Collection\Collection;

final class FailureContainment
{
    private ?Collection $failures = null;

    public function __construct(private readonly Throwable $exception)
    {
    }

    public function each(Closure $action): void
    {
        $this->failures?->each($action);
    }

    public function recovering(Closure $attempt, Closure $recovery): mixed
    {
        try {
            return $attempt();
        } catch (Throwable $failure) {
            if ($failure !== $this->exception) {
                $this->failures = ($this->failures ?? Collection::createFromEmpty())->add($failure);
            }

            return $recovery($failure);
        }
    }
}
