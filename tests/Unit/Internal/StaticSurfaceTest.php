<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit\Internal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use TinyBlocks\Http\ErrorHandler\Internal\FailureReport;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryPrivacy;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryScope;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentrySeverity;
use TinyBlocks\Http\ErrorHandler\Internal\Reporting\SentryStackTraces;
use TinyBlocks\Http\ErrorHandler\Internal\RequestCorrelationId;
use TinyBlocks\Http\ErrorHandler\Internal\Response\ClientErrorStatus;
use TinyBlocks\Http\ErrorHandler\Internal\Response\FallbackPayload;

final class StaticSurfaceTest extends TestCase
{
    #[DataProvider('staticSurfacesDataProvider')]
    public function testConstructWhenSurfaceIsStaticThenForbidsInstantiation(string $surface): void
    {
        /** @Given the constructor of a type that offers only static members */
        $constructor = new ReflectionMethod($surface, '__construct');

        /** @When it is invoked on an instance created without it */
        $constructor->invoke($constructor->getDeclaringClass()->newInstanceWithoutConstructor());

        /** @Then it is private, so nobody creates one */
        self::assertTrue($constructor->isPrivate());
    }

    public static function staticSurfacesDataProvider(): array
    {
        return [
            'Sentry scope'           => ['surface' => SentryScope::class],
            'Failure report'         => ['surface' => FailureReport::class],
            'Sentry privacy'         => ['surface' => SentryPrivacy::class],
            'Sentry severity'        => ['surface' => SentrySeverity::class],
            'Fallback payload'       => ['surface' => FallbackPayload::class],
            'Client error status'    => ['surface' => ClientErrorStatus::class],
            'Sentry stack traces'    => ['surface' => SentryStackTraces::class],
            'Request correlation id' => ['surface' => RequestCorrelationId::class]
        ];
    }
}
