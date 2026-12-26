<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Closure;
use Throwable;
use TinyBlocks\Collection\Collection;

final class FailureContainment
{
    /** @var Collection<Throwable> */
    private Collection $failures;

    public function __construct(private readonly Throwable $exception)
    {
        $this->failures = Collection::createFromEmpty();
    }

    /** @return Collection<Throwable> */
    public function failures(): Collection
    {
        return $this->failures;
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
                $this->failures = $this->failures->add($failure);
            }

            return $recovery($failure);
        }
    }
}
