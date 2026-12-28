<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler;

/**
 * Shape of the JSON body the middleware answers an error with.
 *
 * <p><code>CODE_AND_MESSAGE</code> is the default, a body with the code and the message of the error.
 * <code>PROBLEM_DETAILS</code> is the format of RFC 9457, answered as <code>application/problem+json</code>, with
 * the message in <code>detail</code> and the code next to it.</p>
 *
 * @see https://www.rfc-editor.org/rfc/rfc9457
 */
enum ErrorFormat: string
{
    case PROBLEM_DETAILS = 'PROBLEM_DETAILS';
    case CODE_AND_MESSAGE = 'CODE_AND_MESSAGE';
}
