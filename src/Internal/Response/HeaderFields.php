<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

final readonly class HeaderFields
{
    private function __construct(public array $values)
    {
    }

    public static function from(array $headers): HeaderFields
    {
        $names = array_keys($headers);

        return new HeaderFields(values: array_combine($names, array_map(
            static fn(int|string $name, mixed $value): mixed => HeaderField::from(
                name: (string)$name,
                value: $value
            )->value,
            $names,
            $headers
        )));
    }
}
