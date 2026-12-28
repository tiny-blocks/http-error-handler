<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorFormat;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class ErrorFormatTest extends TestCase
{
    public function testWithFormatThenTheFlagsAreKept(): void
    {
        /** @Given settings with every flag on */
        $settings = ErrorHandlingSettings::from(logErrors: true, logErrorDetails: true, displayErrorDetails: true);

        /** @When the format is given */
        $formatted = $settings->withFormat(format: ErrorFormat::PROBLEM_DETAILS);

        /** @Then the copy has the format and the flags */
        self::assertSame(
            [ErrorFormat::PROBLEM_DETAILS, true, true, true],
            [
                $formatted->format,
                $formatted->logErrors,
                $formatted->logErrorDetails,
                $formatted->displayErrorDetails
            ]
        );

        /** @And the original settings keep the default format */
        self::assertSame(ErrorFormat::CODE_AND_MESSAGE, $settings->format);
    }

    #[DataProvider('unmappedExceptionsDataProvider')]
    public function testProcessWhenNoRuleMatchesThenAProblemIsAnswered(int $code, array $expected): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a middleware answering problem details */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(
                settings: ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::PROBLEM_DETAILS)
            )
            ->build();

        /** @When the middleware handles an exception no rule describes */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.', $code)));

        /** @Then the response is a problem of RFC 9457 */
        self::assertSame(['application/problem+json'], $actual->getHeader('Content-Type'));
        self::assertSame($expected, json_decode((string)$actual->getBody(), true));
    }

    public function testProcessWhenCodeAndMessageIsNamedThenTheBodyIsTheDefaultOne(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a middleware that names the default format */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withSettings(
                settings: ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::CODE_AND_MESSAGE)
            )
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Down.')));

        /** @Then the body has the code and the message */
        self::assertSame(['application/json; charset=utf-8'], $actual->getHeader('Content-Type'));
        self::assertSame(
            '{"code":"INTERNAL_ERROR","message":"An unexpected error occurred."}',
            (string)$actual->getBody()
        );
    }

    public function testProcessWhenARuleDescribesTheProblemThenItsMembersAreAnswered(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/orders');

        /** @And a rule naming the type and the title of the problem, and a status that is not the one answered */
        $mapped = new MappedError(code: 'OUT_OF_CREDIT', status: 403, message: 'The balance is 30.')
            ->withDetails(details: [
                'type'    => 'https://example.com/problems/out-of-credit',
                'title'   => 'You do not have enough credit.',
                'status'  => 200,
                'balance' => 30
            ]);

        /** @And a middleware answering problem details, whose message rule adds to the message */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->withMessage(resolver: static fn(ErrorPayload $payload): string => strtoupper($payload->message))
            ->withSettings(
                settings: ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::PROBLEM_DETAILS)
            )
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Refused.')));

        /** @Then the problem is the one of the rule, with the status of the response */
        self::assertJsonStringEqualsJsonString(
            '{
                "code": "OUT_OF_CREDIT",
                "type": "https://example.com/problems/out-of-credit",
                "title": "You do not have enough credit.",
                "status": 403,
                "detail": "THE BALANCE IS 30.",
                "balance": 30
            }',
            (string)$actual->getBody()
        );
    }

    public function testProcessWhenARuleNamesTheContentTypeOfAProblemThenTheRuleWins(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a rule carrying its own content type, and a detail JSON cannot express */
        $mapped = new MappedError(
            code: 'LIMITED',
            status: 429,
            message: 'Too many requests.',
            headers: ['content-type' => 'application/vnd.orders+json']
        )->withDetails(details: ['limit' => INF]);

        /** @And a middleware answering problem details */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new ResolvedExceptions(mapped: $mapped))
            ->withSettings(
                settings: ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::PROBLEM_DETAILS)
            )
            ->build();

        /** @When the middleware handles the failure of that request */
        $actual = $middleware->process($request, new ThrowingHandler(exception: new RuntimeException('Limited.')));

        /** @Then the response has the content type of the rule */
        self::assertSame(Code::TOO_MANY_REQUESTS->value, $actual->getStatusCode());
        self::assertSame('application/vnd.orders+json', $actual->getHeaderLine('Content-Type'));

        /** @And the problem is complete without the detail */
        self::assertJsonStringEqualsJsonString(
            '{
                "code": "LIMITED",
                "type": "about:blank",
                "title": "Too Many Requests",
                "status": 429,
                "detail": "Too many requests."
            }',
            (string)$actual->getBody()
        );
    }

    public static function unmappedExceptionsDataProvider(): array
    {
        return [
            'A client error'  => [
                'code'     => 404,
                'expected' => [
                    'code'   => 'NOT_FOUND',
                    'status' => 404,
                    'detail' => 'Not Found.',
                    'type'   => 'about:blank',
                    'title'  => 'Not Found'
                ]
            ],
            'Any other error' => [
                'code'     => 0,
                'expected' => [
                    'code'   => 'INTERNAL_ERROR',
                    'status' => 500,
                    'detail' => 'An unexpected error occurred.',
                    'type'   => 'about:blank',
                    'title'  => 'Internal Server Error'
                ]
            ]
        ];
    }
}
