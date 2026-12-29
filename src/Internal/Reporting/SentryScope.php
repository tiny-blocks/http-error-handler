<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Sentry\Event;
use Sentry\State\IsolationScope;
use TinyBlocks\Http\ErrorHandler\ReportedError;

final class SentryScope
{
    private function __construct()
    {
    }

    public static function apply(ReportedError $error, IsolationScope $scope): void
    {
        $scope->setLevel(level: SentrySeverity::from(priority: $error->priority));
        $scope->setContext(name: 'http', value: ['method' => $error->method, 'path' => $error->path]);

        $scope->addEventProcessor(eventProcessor: SentryStackTraces::withoutArguments(...));

        if (!is_null($error->route)) {
            $scope->addEventProcessor(
                eventProcessor: static fn(Event $event): Event => $event->setTransaction(transaction: $error->route)
            );
        }
    }
}
