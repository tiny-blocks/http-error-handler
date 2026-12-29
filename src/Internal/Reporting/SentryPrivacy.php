<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Sentry\Event;

/**
 * Runs as the SDK <code>before_send</code> hook of a reporter booted by this library.
 *
 * <p>The SDK gathers the request on its own, from the globals of the process: the URL with its query
 * string, the headers, and the body a login or a sign up carries. It also carries whatever user the
 * application set. None of that is an error, and all of it can be personal data, so both leave the
 * event before it is sent. The method and the path an event needs travel in the <code>http</code>
 * context, which {@see SentryScope} writes. The arguments of the stack frames leave with them, because
 * the hook also runs for what the SDK captures outside the reporter.</p>
 */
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
