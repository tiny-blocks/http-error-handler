<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit\Reporters;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Test\TinyBlocks\Http\ErrorHandler\Unit\AccumulatingReporter;
use Test\TinyBlocks\Http\ErrorHandler\Unit\CallSequence;
use Test\TinyBlocks\Http\ErrorHandler\Unit\ProcessMock;
use Test\TinyBlocks\Http\ErrorHandler\Unit\SequencedReporter;
use Test\TinyBlocks\Http\ErrorHandler\Unit\ThrowingHandler;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnavailableExceptions;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnreachableReporter;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\Reporters\DeferredErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final class DeferredErrorReporterTest extends TestCase
{
    private string $errorLog = '';

    protected function setUp(): void
    {
        ProcessMock::start();

        $this->errorLog = (string)tempnam(sys_get_temp_dir(), 'errors');
        ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ProcessMock::reset();
        ini_restore('error_log');
        unlink($this->errorLog);
    }

    public function testFlushWhenNoErrorIsKeptThenTheAnswerStaysOpen(): void
    {
        /** @Given the order in which a server closes the answer and receives the reports */
        $sequence = new CallSequence();

        /** @And a server that can close the answer before the script ends */
        ProcessMock::startWithFastCgi(sequence: $sequence);

        /** @When a reporter that keeps no error is flushed */
        DeferredErrorReporter::from(reporter: new SequencedReporter(sequence: $sequence))->flush();

        /** @Then the answer was not closed */
        self::assertSame([], $sequence->recorded);
    }

    public function testReportWhenTheScriptEndsThenEachErrorIsForwardedInOrder(): void
    {
        /** @Given a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a deferred reporter over it */
        $deferred = DeferredErrorReporter::from(reporter: $reporter);

        /** @And a first error */
        $first = new ReportedError(
            path: '/v1/orders/1',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        );

        /** @And a second one */
        $second = new ReportedError(
            path: '/v1/orders/2',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Still down.')
        );

        /** @And the first one is reported */
        $deferred->report(error: $first);

        /** @And the second one is reported */
        $deferred->report(error: $second);

        /** @When the script ends */
        ProcessMock::end();

        /** @Then both were forwarded once, in the order they came */
        self::assertSame([$first, $second], $reporter->errors);
    }

    public function testReportWhenAnErrorComesAfterTheEndThenItIsStillForwarded(): void
    {
        /** @Given a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a deferred reporter over it */
        $deferred = DeferredErrorReporter::from(reporter: $reporter);

        /** @And an error */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        );

        /** @And it is reported */
        $deferred->report(error: $error);

        /** @And the errors kept so far leave when the script starts to end */
        ProcessMock::end();

        /** @And another function that runs at the end reports it again */
        $deferred->report(error: $error);

        /** @When the remaining functions of the end run */
        ProcessMock::end();

        /** @Then no error was lost */
        self::assertSame([$error, $error], $reporter->errors);
    }

    public function testFlushWhenTheReporterThrowsThenTheRemainingErrorsAreForwarded(): void
    {
        /** @Given a deferred reporter over one that always throws */
        $deferred = DeferredErrorReporter::from(reporter: new UnreachableReporter());

        /** @And an error */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        );

        /** @And it is reported */
        $deferred->report(error: $error);

        /** @And it is reported again */
        $deferred->report(error: $error);

        /** @When the errors are flushed */
        $deferred->flush();

        /** @Then each failure has its line in the PHP error log */
        self::assertSame(2, substr_count(
            (string)file_get_contents($this->errorLog),
            'The logger or a reporter threw RuntimeException: The provider refused the report for </v1/orders>.'
        ));
    }

    public function testFlushWhenCalledAfterEachAnswerThenOnlyOneFunctionIsRegistered(): void
    {
        /** @Given a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a deferred reporter over it */
        $deferred = DeferredErrorReporter::from(reporter: $reporter);

        /** @And an error */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        );

        /** @And the error of the first request of a worker */
        $deferred->report(error: $error);

        /** @And the first request was flushed */
        $deferred->flush();

        /** @And the error of the second request */
        $deferred->report(error: $error);

        /** @When the second request is flushed */
        $deferred->flush();

        /** @Then each error was forwarded once */
        self::assertSame([$error, $error], $reporter->errors);

        /** @And the worker does not gather one function for each request */
        self::assertSame(1, ProcessMock::registeredCallbacks());
    }

    public function testReportWhenTheServerClosesTheAnswerThenItIsClosedBeforeTheReport(): void
    {
        /** @Given the order in which a server closes the answer and receives the reports */
        $sequence = new CallSequence();

        /** @And a server that can close the answer before the script ends */
        ProcessMock::startWithFastCgi(sequence: $sequence);

        /** @And a middleware whose reporter is deferred */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: DeferredErrorReporter::from(
                reporter: new SequencedReporter(sequence: $sequence)
            ))
            ->build();

        /** @And a request that failed */
        $middleware->process(
            new ServerRequest('GET', '/v1/orders'),
            new ThrowingHandler(exception: new RuntimeException('Down.'))
        );

        /** @When the script ends */
        ProcessMock::end();

        /** @Then the client had its answer before the provider was contacted */
        self::assertSame(['answer', 'report'], $sequence->recorded);
    }

    public function testReportWhenTheMiddlewareAnswersThenNothingIsForwardedBeforeTheEnd(): void
    {
        /** @Given a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware that defers it */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: DeferredErrorReporter::from(reporter: $reporter))
            ->build();

        /** @When a request fails */
        $actual = $middleware->process(
            new ServerRequest('GET', '/v1/orders'),
            new ThrowingHandler(exception: new RuntimeException('Down.'))
        );

        /** @Then the answer is ready and the provider was not contacted */
        self::assertSame(Code::SERVICE_UNAVAILABLE->value, $actual->getStatusCode());
        self::assertSame([], $reporter->errors);
    }
}
