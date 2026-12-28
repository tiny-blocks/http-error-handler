<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;

final class StackTraceTest extends TestCase
{
    private const string PASSWORD = 'hunter2';

    protected function setUp(): void
    {
        ini_set('zend.exception_ignore_args', '0');
        ini_set('zend.exception_string_param_max_len', '15');
    }

    protected function tearDown(): void
    {
        ini_restore('zend.exception_ignore_args');
        ini_restore('zend.exception_string_param_max_len');
    }

    public function testProcessWhenPhpCollectsArgumentsThenTheLogHasNone(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/sessions');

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

        /** @When the middleware handles a login that fails with the password in its stack frames */
        $middleware->process($request, new LoginHandler(password: self::PASSWORD));

        /** @Then the entry keeps the trace */
        $entries = (string)json_encode($logger->entries);
        self::assertStringContainsString('LoginHandler->refuse()', $entries);

        /** @And the password is nowhere in it */
        self::assertStringNotContainsString(self::PASSWORD, $entries);
    }

    public function testProcessWhenPhpCollectsArgumentsThenTheBodyHasNone(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/sessions');

        /** @And a middleware that displays the details */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: false,
                logErrorDetails: false,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles a login that fails with the password in its stack frames */
        $actual = $middleware->process($request, new LoginHandler(password: self::PASSWORD));

        /** @Then the body keeps the trace */
        self::assertStringContainsString('LoginHandler->refuse()', (string)$actual->getBody());

        /** @And the password is nowhere in it */
        self::assertStringNotContainsString(self::PASSWORD, (string)$actual->getBody());
    }

    public function testProcessWhenPhpCallsTheFunctionThenItsFrameHasNoFile(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/sessions');

        /** @And a rule that displays the failure raised inside a function PHP calls */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: false,
                logErrorDetails: false,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles it */
        $actual = $middleware->process($request, new CallbackHandler());

        /** @Then the frame has no file, and says so */
        self::assertSame(
            '#0 [internal function]: Test\TinyBlocks\Http\ErrorHandler\Unit\CallbackHandler->fail()',
            json_decode((string)$actual->getBody(), true)['trace'][0]
        );
    }

    public function testProcessWhenAClassHasNoNameThenTheTraceIsTheOnePhpPrints(): void
    {
        /** @Given a process that collects no argument */
        ini_set('zend.exception_ignore_args', '1');

        /** @And a request */
        $request = new ServerRequest('POST', '/v1/sessions');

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

        /** @And an exception of a class without a name, raised below a closure of a handler without one */
        $handler = new class implements RequestHandlerInterface {
            public string $printed = '';

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $fail = function (): never {
                    $exception = new class ('The login failed.') extends RuntimeException {
                    };
                    $this->printed = $exception->getTraceAsString();

                    throw $exception;
                };

                $fail();
            }
        };

        /** @When the middleware handles it */
        $middleware->process($request, $handler);

        /** @Then the entry names the class without the path PHP keeps behind it */
        self::assertSame('RuntimeException@anonymous', $logger->entries[0]['exception']);

        /** @And the trace is the one PHP prints, apart from the path an include shows */
        self::assertSame(
            preg_replace('/(include|require)(_once)?\(.+\)$/m', '$1$2()', $handler->printed),
            $logger->entries[0]['trace']
        );
    }

    public function testProcessWhenPhpCollectsNoArgumentThenTheTraceIsTheOnePhpPrints(): void
    {
        /** @Given a process that collects no argument */
        ini_set('zend.exception_ignore_args', '1');

        /** @And a request */
        $request = new ServerRequest('POST', '/v1/sessions');

        /** @And a logger keeping its entries */
        $logger = new RecordingLogger();

        /** @And a reporter keeping what was thrown */
        $reporter = new AccumulatingReporter();

        /** @And a middleware that displays and logs the details */
        $middleware = ErrorMiddleware::create()
            ->withLogger(logger: $logger)
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: $reporter)
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: true,
                logErrorDetails: true,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles a login that fails */
        $actual = $middleware->process($request, new LoginHandler(password: self::PASSWORD));

        /** @Then every line of the trace is the one PHP prints, apart from the path an include shows */
        $printed = preg_replace(
            '/(include|require)(_once)?\(.+\)$/m',
            '$1$2()',
            $reporter->errors[0]->exception->getTraceAsString()
        );
        self::assertSame($printed, $logger->entries[0]['trace']);
        self::assertSame(explode("\n", (string)$printed), json_decode((string)$actual->getBody(), true)['trace']);
    }
}
