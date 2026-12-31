<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use BackedEnum;
use Stringable;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpHeaderMalformed;
use TinyBlocks\Http\Exceptions\HeaderIsConnectionSpecific;
use TinyBlocks\Http\Exceptions\HeaderNameIsInvalid;
use TinyBlocks\Http\Exceptions\HeaderValueIsInvalid;
use TinyBlocks\Http\Server\Response;

final readonly class HeaderField
{
    private const string MALFORMED = 'HTTP header <%s> is malformed.';
    private const string BELONGS_TO_CONNECTION = 'HTTP header <%s> belongs to the connection.';

    private function __construct(public mixed $value)
    {
    }

    public static function from(string $name, mixed $value): HeaderField
    {
        $textOf = static fn(mixed $given): mixed => match (true) {
            $given instanceof BackedEnum => $given->value,
            $given instanceof Stringable => (string)$given,
            default                      => $given
        };
        $text = is_array($value) ? array_map($textOf, $value) : $textOf($value);

        try {
            Response::noContent()->withHeader($name, $text);
        } catch (HeaderNameIsInvalid | HeaderValueIsInvalid) {
            throw new HttpHeaderMalformed(message: sprintf(self::MALFORMED, $name));
        } catch (HeaderIsConnectionSpecific) {
            throw new HttpHeaderMalformed(message: sprintf(self::BELONGS_TO_CONNECTION, $name));
        }

        return new HeaderField(value: $text);
    }
}
