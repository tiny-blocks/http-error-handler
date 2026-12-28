<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal;

use Throwable;

final readonly class StackTrace
{
    private const string SUFFIX_SEPARATOR = "\0";
    private const string UNKNOWN_LOCATION = '[internal function]';

    private function __construct(private array $lines)
    {
    }

    public static function of(Throwable $exception): StackTrace
    {
        $frames = $exception->getTrace();
        $printed = static fn(string $name): string => explode(self::SUFFIX_SEPARATOR, $name)[0];
        $lines = array_map(
            static function (array $frame, int $position) use ($printed): string {
                $template = '%s(%d)';
                $location = isset($frame['file'], $frame['line'])
                    ? sprintf($template, $frame['file'], $frame['line'])
                    : self::UNKNOWN_LOCATION;

                $template = '#%d %s: %s%s%s()';

                return sprintf(
                    $template,
                    $position,
                    $location,
                    $printed($frame['class'] ?? ''),
                    ($frame['type'] ?? ''),
                    $printed($frame['function'])
                );
            },
            $frames,
            array_keys($frames)
        );

        $template = '#%d {main}';

        return new StackTrace(lines: [...$lines, sprintf($template, count($lines))]);
    }

    public function toLines(): array
    {
        return $this->lines;
    }

    public function toString(): string
    {
        return implode("\n", $this->lines);
    }
}
