<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Throwable;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingContext;

final readonly class SentryTags
{
    private function __construct(private ReportedError $error)
    {
    }

    public static function of(ReportedError $error): SentryTags
    {
        return new SentryTags(error: $error);
    }

    public function toArray(): array
    {
        $exception = $this->error->exception;

        try {
            $declared = $exception instanceof ReportingContext ? $exception->reportingTags() : [];
        } catch (Throwable) {
            $declared = [];
        }

        $textsOf = static fn(array $tags): array => array_filter(
            array_map(static fn(mixed $value): ?string => TagValue::from(value: $value)->toText(), $tags),
            is_string(...)
        );

        return array_replace($textsOf($this->error->tags), $textsOf($declared), $textsOf([
            'error_code'     => $this->error->mapped?->code,
            'status_code'    => $this->error->status->value,
            'error_mapped'   => $this->error->wasMapped(),
            'correlation_id' => $this->error->correlationId?->toString()
        ]));
    }
}
