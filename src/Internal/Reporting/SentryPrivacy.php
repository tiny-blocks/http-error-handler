<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Sentry\Event;

final class SentryPrivacy
{
    public const array DATA_COLLECTION = [
        'gen_ai'                => ['inputs' => false, 'outputs' => false],
        'queues'                => false,
        'cookies'               => ['mode' => 'off'],
        'user_info'             => false,
        'http_bodies'           => [],
        'http_headers'          => ['request' => ['mode' => 'off'], 'response' => ['mode' => 'off']],
        'url_query_params'      => ['mode' => 'off'],
        'database_query_data'   => false,
        'stack_frame_variables' => false
    ];

    private function __construct()
    {
    }

    public static function strip(Event $event): Event
    {
        $event->setUser(user: null);
        $event->setRequest(request: []);

        return SentryStackTraces::withoutArguments(event: $event);
    }
}
