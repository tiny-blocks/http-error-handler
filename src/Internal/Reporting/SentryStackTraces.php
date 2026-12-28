<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Sentry\Event;

final class SentryStackTraces
{
    private const string PRINTED_TRACE = '/\nStack trace:(?:\n#\d++ .*+)++/';

    private function __construct()
    {
    }

    public static function withoutArguments(Event $event): Event
    {
        $stackTraces = [$event->getStacktrace()];

        foreach ($event->getExceptions() as $exception) {
            $exception->setValue(value: (preg_replace(self::PRINTED_TRACE, '', $exception->getValue()) ?? ''));
            $stackTraces[] = $exception->getStacktrace();
        }

        foreach (array_filter($stackTraces) as $stackTrace) {
            foreach ($stackTrace->getFrames() as $frame) {
                $frame->setVars(vars: []);
            }
        }

        return $event;
    }
}
