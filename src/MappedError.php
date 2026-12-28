<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler;

use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpHeaderMalformed;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpStatusOutOfRange;
use TinyBlocks\Http\ErrorHandler\Internal\Response\HeaderField;

/**
 * Describes an exception that has been mapped to a structured HTTP error response, with a
 * machine-readable code, an HTTP status, and a human-readable message.
 */
final readonly class MappedError
{
    public array $details;
    public string $code;
    public int $status;
    public string $message;
    public array $headers;

    public function __construct(string $code, Code|int $status, string $message, array $headers = [])
    {
        $statusCode = $status instanceof Code ? $status->value : $status;

        if (Code::tryFromNullable(code: $statusCode)?->isError() !== true) {
            $template = 'HTTP status <%d> is not a known HTTP error status.';

            throw new HttpStatusOutOfRange(message: sprintf($template, $statusCode));
        }

        $fields = [];

        foreach ($headers as $name => $value) {
            $field = HeaderField::from(name: (string)$name, value: $value);
            $refusal = $field->refusal();

            if (!is_null($refusal)) {
                throw new HttpHeaderMalformed(message: $refusal);
            }

            $fields[$name] = $field->value;
        }

        $this->code = $code;
        $this->status = $statusCode;
        $this->details = [];
        $this->headers = $fields;
        $this->message = $message;
    }

    /**
     * Returns a copy of the MappedError with the details replaced.
     *
     * <p>The details are written in the response body next to the code and the message, for what a client
     * needs beyond them, such as the fields that failed validation. An entry named <code>code</code> or
     * <code>message</code> is not written, and neither is one named <code>code</code>, <code>status</code> or
     * <code>detail</code> in the format {@see ErrorFormat::PROBLEM_DETAILS}. When a value cannot be encoded as
     * JSON, the response is answered without the details, and the failure is logged and reported.</p>
     *
     * @param array<string, mixed> $details The entries to add to the body, keyed by name.
     * @return MappedError The MappedError carrying the details.
     */
    public function withDetails(array $details): MappedError
    {
        return clone($this, ['details' => $details]);
    }
}
