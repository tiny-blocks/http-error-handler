<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

final class ProcessMock
{
    /** @var array<int, callable>|null */
    private static ?array $callbacks = null;

    private static ?CallSequence $sequence = null;

    private function __construct()
    {
    }

    public static function end(): void
    {
        $callbacks = (ProcessMock::$callbacks ?? []);
        ProcessMock::$callbacks = [];

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public static function reset(): void
    {
        ProcessMock::$sequence = null;
        ProcessMock::$callbacks = null;
    }

    public static function start(): void
    {
        ProcessMock::$sequence = null;
        ProcessMock::$callbacks = [];
    }

    public static function register(callable $callback): void
    {
        ProcessMock::$callbacks[] = $callback;
    }

    public static function isRunning(): bool
    {
        return !is_null(ProcessMock::$callbacks);
    }

    public static function closeAnswer(): bool
    {
        ProcessMock::$sequence?->record(name: 'answer');

        return true;
    }

    public static function closesAnswers(): bool
    {
        return !is_null(ProcessMock::$sequence);
    }

    public static function startWithFastCgi(CallSequence $sequence): void
    {
        ProcessMock::$sequence = $sequence;
        ProcessMock::$callbacks = [];
    }

    public static function registeredCallbacks(): int
    {
        return count((ProcessMock::$callbacks ?? []));
    }
}
