<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Sentry\Event;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final readonly class SentryEvent
{
    public static function from(ReportedError $error): Event
    {
        $tags = [
            'error_mapped' => $error->wasMapped() ? 'true' : 'false',
            'status_code'  => (string)$error->status->value
        ];

        if (!is_null($error->mapped)) {
            $tags['error_code'] = $error->mapped->code;
        }

        if (!is_null($error->correlationId)) {
            $tags['correlation_id'] = $error->correlationId->toString();
        }

        return Event::createEvent()->setTags(tags: $tags);
    }
}
