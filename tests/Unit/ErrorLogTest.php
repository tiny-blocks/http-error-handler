<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;

final class ErrorLogTest extends TestCase
{
    public function testProcessWhenARuleMatchesThenTheEntryCarriesItsCode(): void
    {
        /** @Given a request carrying a query string */
        $request = new ServerRequest('GET', 'https://api.example.com/v1/orders?token=secret');

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a middleware mapping the failure to 503 */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnavailableExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Upstream is down.')));

        /** @Then the entry says what failed, what was answered, and where, without the query string */
        self::assertSame(
            [
                [
                    'level'     => 'error',
                    'message'   => 'Upstream is down.',
                    'exception' => RuntimeException::class,
                    'status'    => 503,
                    'code'      => 'UPSTREAM_UNAVAILABLE',
                    'method'    => 'GET',
                    'path'      => '/v1/orders'
                ]
            ],
            $logger->entries
        );
    }

    public function testProcessWhenTheExceptionWrapsOthersThenTheEntryNamesEveryOne(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/orders');

        /** @And an exception wrapping two others */
        $exception = new RuntimeException(
            'The order was not saved.',
            404,
            new LogicException('The query failed.', 0, new InvalidArgumentException('Deadlock found.'))
        );

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a middleware that maps nothing and logs no details */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $middleware->process($request, new ThrowingHandler(exception: $exception));

        /** @Then the entry names every one of them, from the nearest to the root cause */
        self::assertSame(
            [
                [
                    'level'     => 'warning',
                    'message'   => 'The order was not saved.',
                    'exception' => RuntimeException::class,
                    'status'    => 404,
                    'code'      => 'NOT_FOUND',
                    'method'    => 'POST',
                    'path'      => '/v1/orders',
                    'previous'  => [
                        ['message' => 'The query failed.', 'exception' => LogicException::class],
                        ['message' => 'Deadlock found.', 'exception' => InvalidArgumentException::class]
                    ]
                ]
            ],
            $logger->entries
        );
    }

    public function testProcessWhenDetailsAreLoggedThenTheEntryLocatesThePreviousExceptions(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/orders');

        /** @And the exception that caused another one, whose text is not UTF-8 */
        $cause = new LogicException("The driver said \xE9.");

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a middleware that logs the details */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: true,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Failed.', 0, $cause)));

        /** @Then the entry says where the cause was raised */
        self::assertSame(
            [
                [
                    'message'   => "The driver said \xE9.",
                    'exception' => LogicException::class,
                    'file'      => __FILE__,
                    'line'      => $cause->getLine()
                ]
            ],
            $logger->entries[0]['previous']
        );
    }
}
