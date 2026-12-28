<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use BackedEnum;
use Stringable;
use Throwable;
use UnitEnum;

final readonly class TagValue
{
    private function __construct(private mixed $value)
    {
    }

    public static function from(mixed $value): TagValue
    {
        return new TagValue(value: $value);
    }

    public function toText(): ?string
    {
        $content = match (true) {
            is_bool($this->value)              => $this->value ? 'true' : 'false',
            $this->value instanceof BackedEnum => $this->value->value,
            $this->value instanceof UnitEnum   => $this->value->name,
            default                            => $this->value
        };

        try {
            return is_scalar($content) || $content instanceof Stringable ? (string)$content : null;
        } catch (Throwable) {
            return null;
        }
    }
}
