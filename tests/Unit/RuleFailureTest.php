<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use DomainException;
use GuzzleHttp\Psr7\ServerRequest;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\MappedError;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;
use TinyBlocks\Http\ErrorHandler\RouteMiddleware;
use TinyBlocks\Http\Exceptions\ResponseBodyIsNotEncodable;

final class RuleFailureTest extends TestCase
{
    private string $errorLog = '';

    protected function setUp(): void
    {
        $this->errorLog = (string)tempnam(sys_get_temp_dir(), 'errors');
        ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_restore('error_log');
        unlink($this->errorLog);
    }

    public function testProcessWhenSeveralRulesThrowThenEveryFailureIsReported(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware whose message rule and priority rule throw */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withMessage(resolver: static fn(): string => throw new DomainException('No translation.'))
            ->withPriority(resolver: static fn(): ReportingPriority => throw new DomainException('No priority.'))
            ->withReporter(reporter: $reporter)
            ->build();

        /** @When the middleware handles the failure of that request */
        $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the exception is reported first, and each failure after it */
        self::assertSame(
            ['Down.', 'No translation.', 'No priority.'],
            array_map(
                static fn(ReportedError $error): string => $error->exception->getMessage(),
                $reporter->errors
            )
        );
    }

    public function testProcessWhenTheLoggerThrowsThenTheErrorLogHasItsFailure(): void
    {
        /** @Given a middleware whose logger cannot write */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: new UnavailableLogger())
            ->withMapping(mapping: new UnavailableExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of a request */
        $middleware->process(
            new ServerRequest('GET', '/v1/orders'),
            new ThrowingHandler(exception: new RuntimeException('Down.'))
        );

        /** @Then the PHP error log says what the logger threw */
        self::assertStringEndsWith(
            "] The logger or a reporter threw RuntimeException: The log stream is closed.\n",
            (string)file_get_contents($this->errorLog)
        );
    }

    public function testProcessWhenTheMappingDeclinesThenTheExceptionIsUnmapped(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware whose only rule throws the exception it receives */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new DecliningExceptions())
            ->withReporter(reporter: $reporter)
            ->build();

        /** @When the middleware handles an exception that carries a client error status */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Gone.', 410)));

        /** @Then the exception is answered as an unmapped one */
        self::assertSame(Code::GONE->value, $actual->getStatusCode());

        /** @And it is reported once, because no rule failed */
        self::assertCount(1, $reporter->errors);
        self::assertFalse($reporter->errors[0]->wasMapped());
        self::assertSame('Gone.', $reporter->errors[0]->exception->getMessage());
    }

    public function testProcessWhenTheMappingThrowsThenAnInternalErrorIsAnswered(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a middleware whose only rule throws */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnresolvableExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles an exception that carries the status of an upstream answer */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.', 401)));

        /** @Then the caller is told that the server failed, never the status the rule was about to replace */
        self::assertSame(Code::INTERNAL_SERVER_ERROR->value, $actual->getStatusCode());
        self::assertSame(
            '{"code":"INTERNAL_ERROR","message":"An unexpected error occurred."}',
            (string)$actual->getBody()
        );

        /** @And the exception is logged first, and the failure of the rule after it */
        self::assertSame(
            [
                [
                    'level'     => 'error',
                    'message'   => 'Down.',
                    'exception' => RuntimeException::class,
                    'status'    => 500,
                    'code'      => 'INTERNAL_ERROR',
                    'method'    => 'GET',
                    'path'      => '/v1/orders'
                ],
                [
                    'level'     => 'error',
                    'message'   => 'The rule cannot be resolved.',
                    'exception' => DomainException::class,
                    'status'    => 500,
                    'code'      => 'INTERNAL_ERROR',
                    'method'    => 'GET',
                    'path'      => '/v1/orders'
                ]
            ],
            $logger->entries
        );
    }

    public function testProcessWhenTheLoggerThrowsThenTheErrorIsAnsweredAndReported(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware whose logger cannot write */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: new UnavailableLogger())
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: $reporter)
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the response and the report are the ones of the exception */
        self::assertSame(Code::SERVICE_UNAVAILABLE->value, $actual->getStatusCode());
        self::assertCount(1, $reporter->errors);
        self::assertSame('Down.', $reporter->errors[0]->exception->getMessage());
    }

    public function testProcessWhenTheDetailsCannotBeEncodedThenTheBodyLeavesThemOut(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a rule whose details hold a number JSON cannot express */
        $mapped = new MappedError(
            code: 'LIMITED',
            status: 429,
            message: 'Too many requests.',
            headers: ['Retry-After' => '60']
        )->withDetails(details: ['limit' => INF]);

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->withReporter(reporter: $reporter)
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Limited.')));

        /** @Then the response keeps the status, the headers, the code and the message */
        self::assertSame(Code::TOO_MANY_REQUESTS->value, $actual->getStatusCode());
        self::assertSame('60', $actual->getHeaderLine('Retry-After'));
        self::assertSame('{"code":"LIMITED","message":"Too many requests."}', (string)$actual->getBody());

        /** @And the failure is reported after the exception */
        self::assertCount(2, $reporter->errors);
        self::assertSame($mapped, $reporter->errors[0]->mapped);
        self::assertInstanceOf(ResponseBodyIsNotEncodable::class, $reporter->errors[1]->exception);
    }

    public function testProcessWhenTheMappingThrowsThenTheExceptionIsTheOneDisplayed(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a middleware whose only rule throws, displaying the details */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnresolvableExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: false,
                logErrorDetails: false,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the body describes the exception, not the failure of the rule */
        self::assertStringContainsString('"exception":"RuntimeException"', (string)$actual->getBody());
    }

    public function testProcessWhenTheMessageRuleThrowsThenTheMappedMessageIsAnswered(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a middleware whose message rule throws */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnprocessableExceptions())
            ->withMessage(
                resolver: static fn(ErrorPayload $payload): string => throw new DomainException('No translation.')
            )
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: false,
                displayErrorDetails: false
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new LogicException('Invalid.')));

        /** @Then the response is the one the mapping declared */
        self::assertSame(Code::UNPROCESSABLE_ENTITY->value, $actual->getStatusCode());
        self::assertSame(
            '{"code":"INVALID_REQUEST","message":"The request payload is not valid."}',
            (string)$actual->getBody()
        );

        /** @And both failures are logged, each at the level of its own status */
        self::assertSame(
            [['warning', 'Invalid.', 422], ['error', 'No translation.', 500]],
            [
                [$logger->entries[0]['level'], $logger->entries[0]['message'], $logger->entries[0]['status']],
                [$logger->entries[1]['level'], $logger->entries[1]['message'], $logger->entries[1]['status']]
            ]
        );
    }

    public function testProcessWhenThePriorityRuleThrowsThenItsFailureCarriesTheRequest(): void
    {
        /** @Given a request carrying a correlation identifier */
        $request = new ServerRequest('PATCH', '/v1/orders/1?token=secret')
            ->withAttribute(CorrelationIdMiddleware::ATTRIBUTE_NAME, $this->createStub(CorrelationId::class));

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware whose priority rule throws */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withPriority(resolver: static fn(): ReportingPriority => throw new DomainException('No priority.'))
            ->withReporter(reporter: $reporter)
            ->build();

        /** @And a layer below that names the route and tags the request before it fails */
        $handler = new RoutingHandler(
            handler: new TaggingHandler(key: 'tenant', value: 'acme', failure: new RuntimeException('Down.')),
            middleware: RouteMiddleware::resolvedBy(resolver: static fn(): string => '/v1/orders/{id}')
        );

        /** @When the middleware handles the failure of that request */
        $middleware->process($request, $handler);

        /** @Then the exception is reported with the default priority */
        self::assertCount(2, $reporter->errors);
        self::assertSame('Down.', $reporter->errors[0]->exception->getMessage());
        self::assertSame(ReportingPriority::HIGH, $reporter->errors[0]->priority);

        /** @And the failure of the rule is an unmapped server error of the same request */
        self::assertSame('No priority.', $reporter->errors[1]->exception->getMessage());
        self::assertSame(ReportingPriority::CRITICAL, $reporter->errors[1]->priority);
        self::assertSame(Code::INTERNAL_SERVER_ERROR, $reporter->errors[1]->status);
        self::assertFalse($reporter->errors[1]->wasMapped());
        self::assertSame('PATCH', $reporter->errors[1]->method);
        self::assertSame('/v1/orders/1', $reporter->errors[1]->path);
        self::assertSame(['tenant' => 'acme'], $reporter->errors[1]->tags);
        self::assertSame('/v1/orders/{id}', $reporter->errors[1]->route);
        self::assertSame($reporter->errors[0]->correlationId, $reporter->errors[1]->correlationId);
        self::assertNotNull($reporter->errors[1]->correlationId);
    }

    public function testProcessWhenTheMappingThrowsWithoutFallbackThenTheErrorIsAnswered(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a middleware that rethrows what no rule describes, and whose only rule throws */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnresolvableExceptions())
            ->withFallbackOnUnmapped(fallbackOnUnmapped: false)
            ->build();

        /** @When the middleware handles an exception the rule describes */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the caller is answered, because a rule matched the exception */
        self::assertSame(Code::INTERNAL_SERVER_ERROR->value, $actual->getStatusCode());
    }

    public function testProcessWhenTheExceptionCannotNameItsPriorityThenTheDefaultApplies(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware reporting to it */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: $reporter)
            ->build();

        /** @When the middleware handles an exception that throws when asked for its priority */
        $middleware->process($request, new ThrowingHandler(exception: new UndecidedException('Down.')));

        /** @Then the exception is reported with the priority its status justifies, and the failure after it */
        self::assertCount(2, $reporter->errors);
        self::assertSame('Down.', $reporter->errors[0]->exception->getMessage());
        self::assertSame(ReportingPriority::CRITICAL, $reporter->errors[0]->priority);
        self::assertSame('The priority is unknown.', $reporter->errors[1]->exception->getMessage());
    }

    public function testProcessWhenTheMappingDeclinesWithoutFallbackThenTheExceptionPropagates(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And an exception the outer handler knows */
        $exception = new RuntimeException('Down.');

        /** @And a middleware that rethrows what no rule describes, and whose only rule declines it */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new DecliningExceptions())
            ->withFallbackOnUnmapped(fallbackOnUnmapped: false)
            ->build();

        /** @Then the outer handler receives the exception itself */
        $this->expectExceptionObject($exception);

        /** @When the middleware handles it */
        $middleware->process($request, new ThrowingHandler(exception: $exception));
    }
}
