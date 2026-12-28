<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use BackedEnum;
use Stringable;

final readonly class HeaderField
{
    private const string TE = 'te';
    private const string NAME = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';
    private const string VALUE = '/^[\x20\x09\x21-\x7E\x80-\xFF]*$/D';
    private const string TRAILERS = 'trailers';
    private const string MALFORMED = 'HTTP header <%s> is malformed.';
    private const array CONNECTION_SPECIFIC = [
        'upgrade',
        'connection',
        'keep-alive',
        'proxy-connection',
        'transfer-encoding'
    ];
    private const string BELONGS_TO_CONNECTION = 'HTTP header <%s> belongs to the connection.';

    private function __construct(private string $name, public mixed $value)
    {
    }

    public static function from(string $name, mixed $value): HeaderField
    {
        $textOf = static fn(mixed $given): mixed => match (true) {
            $given instanceof BackedEnum => $given->value,
            $given instanceof Stringable => (string)$given,
            default                      => $given
        };

        return new HeaderField(name: $name, value: is_array($value) ? array_map($textOf, $value) : $textOf($value));
    }

    public function refusal(): ?string
    {
        $values = (array)$this->value;
        $loweredName = strtolower($this->name);

        $isWellFormed = preg_match(self::NAME, $this->name) === 1 && array_all(
            $values,
            static fn(mixed $text): bool => is_scalar($text) && preg_match(self::VALUE, (string)$text) === 1
        );
        $belongsToConnection = in_array($loweredName, self::CONNECTION_SPECIFIC, true)
            || ($loweredName === self::TE && !array_all(
                $values,
                static fn(mixed $text): bool => is_scalar($text) && strtolower(trim((string)$text)) === self::TRAILERS
            ));

        return match (true) {
            !$isWellFormed       => sprintf(self::MALFORMED, $this->name),
            $belongsToConnection => sprintf(self::BELONGS_TO_CONNECTION, $this->name),
            default              => null
        };
    }
}
