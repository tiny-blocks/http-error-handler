<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;

final class FallbackPayload
{
    private const string CODE = 'INTERNAL_ERROR';

    private const string MESSAGE = 'An unexpected error occurred.';

    private function __construct()
    {
    }

    public static function of(Code $status): ErrorPayload
    {
        $template = '%s.';

        return $status->isClientError()
            ? new ErrorPayload(
                code: $status->name,
                status: $status,
                message: sprintf($template, $status->message()),
                wasMapped: false
            )
            : new ErrorPayload(code: self::CODE, status: $status, message: self::MESSAGE, wasMapped: false);
    }
}
