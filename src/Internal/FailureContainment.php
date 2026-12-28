<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Throwable;
use TinyBlocks\Collection\Collection;

final class FailureContainment
{
    /** @var Collection<Throwable>|null */
    private ?Collection $failures = null;

    public function __construct(private readonly Throwable $exception)
    {
    }

    /** @param Closure(Throwable): void $action */
    public function each(Closure $action): void
    {
        $this->failures?->each($action);
    }

    /**
     * @template TOutcome
     * @param Closure(): TOutcome $attempt
     * @param Closure(Throwable): TOutcome $recovery
     * @return TOutcome
     */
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
