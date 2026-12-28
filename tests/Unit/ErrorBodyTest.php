<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Uri;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class ErrorBodyTest extends TestCase
{
    public function testWithDetailsWhenGivenThenTheOriginalRuleIsUnchanged(): void
    {
        /** @Given a rule without details */
        $mapped = new MappedError(code: 'INVALID_USER', status: 422, message: 'Not valid.', headers: ['X-Id' => '1']);

        /** @When the details are given */
        $detailed = $mapped->withDetails(details: ['field' => 'email']);

        /** @Then the original rule has none, and the copy keeps everything else */
        self::assertSame([], $mapped->details);
        self::assertSame(['field' => 'email'], $detailed->details);
        self::assertSame(
            ['INVALID_USER', 422, 'Not valid.', ['X-Id' => '1']],
            [$detailed->code, $detailed->status, $detailed->message, $detailed->headers]
        );
    }

    public function testProcessWhenTheRuleCarriesDetailsThenTheBodyHoldsThem(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And a rule naming the fields that failed validation */
        $mapped = new MappedError(code: 'INVALID_USER', status: 422, message: 'The user is not valid.')
            ->withDetails(details: ['errors' => [['field' => 'email']]]);

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Invalid.')));

        /** @Then the details follow the code and the message */
        self::assertSame(
            '{"code":"INVALID_USER","message":"The user is not valid.","errors":[{"field":"email"}]}',
            (string)$actual->getBody()
        );
    }

    #[DataProvider('allowedMethodsDataProvider')]
    public function testProcessWhenTheExceptionOffersMethodsThenAllowNamesThem(
        mixed $allowedMethods,
        string $expected
    ): void {
        /** @Given a request using a method the resource does not support */
        $request = new ServerRequest('DELETE', '/v1/users');

        /** @And a middleware that maps none of the framework exceptions */
        $middleware = ErrorMiddleware::create()->withMapping(mapping: new UnmappedExceptions())->build();

        /** @When the middleware handles the exception the framework raises for it */
        $actual = $middleware->process(
            $request,
            new ThrowingHandler(exception: new MethodRefused(allowedMethods: $allowedMethods))
        );

        /** @Then the response names them, and only them */
        self::assertSame(Code::METHOD_NOT_ALLOWED->value, $actual->getStatusCode());
        self::assertSame($expected, $actual->getHeaderLine('Allow'));
        self::assertSame($expected !== '', $actual->hasHeader('Allow'));
    }

    public function testProcessWhenTheMessageHoldsInvalidUtf8ThenTheBodyIsKept(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And a rule whose message carries a byte that is not UTF-8 */
        $mapped = new MappedError(code: 'INVALID_NAME', status: 422, message: "The name \xFF is not valid.");

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Invalid.')));

        /** @Then the body keeps the code and the rest of the message */
        self::assertSame(
            "{\"code\":\"INVALID_NAME\",\"message\":\"The name \u{FFFD} is not valid.\"}",
            (string)$actual->getBody()
        );
    }

    public function testProcessWhenDetailsAreDisplayedThenTheBodyTellsTheReason(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And the exception that caused another one, of a class without a name */
        $cause = new class ('The column is missing.') extends LogicException {
        };

        /** @And the exception the handler throws */
        $exception = new RuntimeException('The user was not saved.', 0, $cause);

        /** @And a middleware that displays the details and nothing else */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: false,
                logErrorDetails: false,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: $exception));

        /** @Then the body has the text of the exception, where it was raised, and what caused it */
        $body = (array)json_decode((string)$actual->getBody(), true);
        self::assertSame(
            [
                'code'      => 'INTERNAL_ERROR',
                'message'   => 'An unexpected error occurred.',
                'reason'    => 'The user was not saved.',
                'exception' => RuntimeException::class,
                'file'      => __FILE__,
                'line'      => $exception->getLine(),
                'previous'  => [
                    [
                        'message'   => 'The column is missing.',
                        'exception' => 'LogicException@anonymous',
                        'file'      => __FILE__,
                        'line'      => $cause->getLine()
                    ]
                ]
            ],
            array_diff_key($body, ['trace' => []])
        );
    }

    public function testProcessWhenDetailsNameTheCodeOrTheMessageThenBothAreKept(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And a rule whose details name the entries the middleware owns */
        $mapped = new MappedError(code: 'INVALID_USER', status: 422, message: 'The user is not valid.')
            ->withDetails(details: ['code' => 'OTHER', 'field' => 'email', 'message' => 'Other.']);

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Invalid.')));

        /** @Then only the entry nobody owns is added */
        self::assertSame(
            '{"code":"INVALID_USER","message":"The user is not valid.","field":"email"}',
            (string)$actual->getBody()
        );
    }

    public function testProcessWhenTheOfferedMethodsAreMalformedThenAllowIsAbsent(): void
    {
        /** @Given a request using a method the resource does not support */
        $request = new ServerRequest('DELETE', '/v1/users');

        /** @And a reporter keeping everything it is told */
        $reporter = new AccumulatingReporter();

        /** @And a middleware reporting to it */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: $reporter)
            ->build();

        /** @When the middleware handles an exception whose methods cannot be written in a header */
        $actual = $middleware->process(
            $request,
            new ThrowingHandler(exception: new MethodRefused(allowedMethods: ["GET\r\nX-Other: 1"]))
        );

        /** @Then the response is answered without the header, and the failure is reported after the exception */
        self::assertSame(Code::METHOD_NOT_ALLOWED->value, $actual->getStatusCode());
        self::assertFalse($actual->hasHeader('Allow'));
        self::assertCount(2, $reporter->errors);
        self::assertInstanceOf(MethodRefused::class, $reporter->errors[0]->exception);
    }

    #[DataProvider('bodyHeadersDataProvider')]
    public function testProcessWhenARuleDescribesTheBodyThenThoseHeadersAreNotSent(array $headers): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And a rule carrying what the headers of an upstream response said about its own body */
        $mapped = new MappedError(code: 'GATEWAY_FAILED', status: 502, message: 'It failed.', headers: $headers);

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Failed.')));

        /** @Then the response carries only the headers that are true for its body */
        self::assertSame(['Content-Type', 'X-Id'], array_keys($actual->getHeaders()));
    }

    #[DataProvider('mappedMethodsDataProvider')]
    public function testProcessWhenARuleDescribesTheExceptionThenItsAllowHeaderWins(
        MappedError $mapped,
        string $expected
    ): void {
        /** @Given a request using a method the resource does not support */
        $request = new ServerRequest('DELETE', '/v1/users');

        /** @And a middleware whose rule describes the framework exception */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the exception the framework raises for it */
        $actual = $middleware->process(
            $request,
            new ThrowingHandler(exception: new MethodRefused(allowedMethods: ['GET', 'POST']))
        );

        /** @Then the response names the methods of the exception only for a 405 with no Allow of its own */
        self::assertSame($expected, $actual->getHeaderLine('Allow'));
    }

    #[DataProvider('scalarHeadersDataProvider')]
    public function testProcessWhenAHeaderIsNotWrittenAsTextThenTheResponseCarriesIt(
        array $headers,
        array $expected
    ): void {
        /** @Given a rule carrying a header that is not written as text */
        $mapped = new MappedError(code: 'LIMITED', status: 429, message: 'Too many requests.', headers: $headers);

        /** @And a request */
        $request = new ServerRequest('GET', '/v1/users');

        /** @And a middleware answering with that rule */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Limited.')));

        /** @Then the response carries the header */
        self::assertSame(Code::TOO_MANY_REQUESTS->value, $actual->getStatusCode());
        self::assertSame($expected, array_diff_key($actual->getHeaders(), ['Content-Type' => []]));
    }

    public function testProcessWhenNothingCausedTheExceptionThenTheBodyHasNoPrevious(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/users');

        /** @And a middleware that displays the details */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(settings: ErrorHandlingSettings::from(
                logErrors: false,
                logErrorDetails: false,
                displayErrorDetails: true
            ))
            ->build();

        /** @When the middleware handles an exception without a previous one */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the body ends with the trace */
        self::assertSame(
            ['code', 'message', 'reason', 'exception', 'file', 'line', 'trace'],
            array_keys((array)json_decode((string)$actual->getBody(), true))
        );
    }

    public static function bodyHeadersDataProvider(): array
    {
        return [
            'The length of another body'   => ['headers' => ['Content-Length' => '19', 'X-Id' => '1']],
            'The encoding of another body' => ['headers' => ['content-encoding' => 'gzip', 'X-Id' => '1']]
        ];
    }

    public static function mappedMethodsDataProvider(): array
    {
        return [
            'The rule answers with another status' => [
                'mapped'   => new MappedError(code: 'NOT_FOUND', status: 404, message: 'Not found.'),
                'expected' => ''
            ],
            'The rule declares no Allow header'    => [
                'mapped'   => new MappedError(code: 'NOT_ALLOWED', status: 405, message: 'Not allowed.'),
                'expected' => 'GET, POST'
            ],
            'The rule declares its own Allow'      => [
                'mapped'   => new MappedError(
                    code: 'NOT_ALLOWED',
                    status: 405,
                    message: 'Not allowed.',
                    headers: ['allow' => 'GET']
                ),
                'expected' => 'GET'
            ]
        ];
    }

    public static function scalarHeadersDataProvider(): array
    {
        return [
            'An integer value'        => ['headers' => ['Retry-After' => 60], 'expected' => ['Retry-After' => ['60']]],
            'A name made of digits'   => ['headers' => ['404' => 'yes'], 'expected' => ['404' => ['yes']]],
            'A Stringable value'      => [
                'headers'  => ['Link' => new Uri('https://user:secret@example.com:8443/terms')],
                'expected' => ['Link' => ['https://user:secret@example.com:8443/terms']]
            ],
            'A backed enum value'     => [
                'headers'  => ['X-Status' => Code::BAD_GATEWAY],
                'expected' => ['X-Status' => ['502']]
            ],
            'A list holding integers' => ['headers' => ['X-Limit' => [1, 2]], 'expected' => ['X-Limit' => ['1', '2']]],
            'A list holding objects'  => [
                'headers'  => ['X-Terms' => [new Uri('/terms'), Code::BAD_GATEWAY]],
                'expected' => ['X-Terms' => ['/terms', '502']]
            ]
        ];
    }

    public static function allowedMethodsDataProvider(): array
    {
        return [
            'No method'              => ['allowedMethods' => [], 'expected' => ''],
            'A single method'        => ['allowedMethods' => ['GET'], 'expected' => 'GET'],
            'Several methods'        => ['allowedMethods' => ['GET', 'POST'], 'expected' => 'GET, POST'],
            'Something else'         => ['allowedMethods' => 'GET', 'expected' => ''],
            'A list with other type' => ['allowedMethods' => ['GET', ['POST'], 1], 'expected' => 'GET']
        ];
    }
}
