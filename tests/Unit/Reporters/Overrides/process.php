<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Reporting;

use Test\TinyBlocks\Http\ErrorHandler\Unit\ProcessMock;

use function fastcgi_finish_request as finishRequest;
use function function_exists as functionExists;
use function register_shutdown_function as registerShutdownFunction;

function function_exists(string $function): bool
{
    return ProcessMock::isRunning() && $function === 'fastcgi_finish_request'
        ? ProcessMock::closesAnswers()
        : functionExists($function);
}

function fastcgi_finish_request(): bool
{
    return ProcessMock::isRunning() ? ProcessMock::closeAnswer() : finishRequest();
}

function register_shutdown_function(callable $callback): void
{
    if (ProcessMock::isRunning()) {
        ProcessMock::register(callback: $callback);

        return;
    }

    registerShutdownFunction($callback);
}
