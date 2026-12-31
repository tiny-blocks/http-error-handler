<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use GuzzleHttp\Psr7\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpHeaderMalformed;
use TinyBlocks\Http\ErrorHandler\Exceptions\HttpStatusOutOfRange;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class MappedErrorTest extends TestCase
{
    public function testConstructionWhenHeadersAreProvidedThenAreExposed(): void
    {
        /** @Given a set of headers to include in the error response */
        $headers = ['Retry-After' => '60'];

        /** @When constructing a MappedError with those headers */
        $error = new MappedError(
            code: 'LOGIN_THROTTLED',
            status: 429,
            message: 'Too many failed login attempts.',
            headers: $headers
        );

        /** @Then the headers should be preserved as provided */
        self::assertSame($headers, $error->headers);
    }

    public function testConstructionWhenStatusIsACodeThenTheStatusIsItsNumber(): void
    {
        /** @When constructing a MappedError from a case of the enum */
        $error = new MappedError(code: 'ERR', status: Code::NOT_FOUND, message: 'An error occurred.');

        /** @Then the status is the number of that case */
        self::assertSame(404, $error->status);
    }

    public function testConstructionWhenHeadersAreOmittedThenDefaultsToEmptyArray(): void
    {
        /** @When constructing a MappedError without providing headers */
        $error = new MappedError(code: 'ERR', status: 422, message: 'An error occurred.');

        /** @Then headers should default to an empty array */
        self::assertSame([], $error->headers);
    }

    public function testConstructionWhenHeaderValueIsArrayThenMultiValueIsPreserved(): void
    {
        /** @Given a multi-value header */
        $headers = ['X-Custom' => ['a', 'b']];

        /** @When constructing a MappedError with multi-value headers */
        $error = new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);

        /** @Then the multi-value header should be preserved */
        self::assertSame($headers, $error->headers);
    }

    public function testConstructionWhenHeaderValueIsNotTextThenTheHeaderHoldsItsText(): void
    {
        /** @Given a header holding an object that has a text, and another one holding an enum */
        $headers = ['Link' => new Uri('https://example.com/terms'), 'X-Status' => Code::BAD_GATEWAY];

        /** @When constructing a MappedError with those headers */
        $error = new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);

        /** @Then the headers hold what the response sends */
        self::assertSame(['Link' => 'https://example.com/terms', 'X-Status' => 502], $error->headers);
    }

    public function testConstructionWhenStatusIsAtLowerBoundaryThenNoExceptionIsThrown(): void
    {
        /** @Given the minimum valid HTTP error status */
        $status = 400;

        /** @When constructing a MappedError at the lower boundary */
        $error = new MappedError(code: 'ERR', status: $status, message: 'msg');

        /** @Then it should be created successfully with the expected status */
        self::assertSame(400, $error->status);
    }

    public function testConstructionWhenStatusIsAtUpperBoundaryThenNoExceptionIsThrown(): void
    {
        /** @Given the maximum valid HTTP error status */
        $status = 511;

        /** @When constructing a MappedError at the upper boundary */
        $error = new MappedError(code: 'ERR', status: $status, message: 'msg');

        /** @Then it should be created successfully with the expected status */
        self::assertSame(511, $error->status);
    }

    public function testConstructionWhenCodeIsNotAnErrorThenHttpStatusOutOfRangeIsThrown(): void
    {
        /** @Then an exception indicating the status is out of range should be thrown */
        $this->expectException(HttpStatusOutOfRange::class);
        $this->expectExceptionMessage('HTTP status <200> is not a known HTTP error status.');

        /** @When constructing a MappedError from a case that describes a success */
        new MappedError(code: 'ERR', status: Code::OK, message: 'An error occurred.');
    }

    #[DataProvider('trailersOnlyTeHeadersProvider')]
    public function testConstructionWhenTeHeaderCarriesOnlyTrailersThenHeaderIsPreserved(array $headers): void
    {
        /** @Given a TE header whose every value is trailers, the only TE value a response may carry */

        /** @When constructing a MappedError with that header */
        $error = new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);

        /** @Then the header should be preserved as provided */
        self::assertSame($headers, $error->headers);
    }

    public function testConstructionWhenHeaderNameIsMalformedThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a header whose name carries a character no HTTP field name admits */
        $headers = ["Retry\nAfter" => '60'];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 429, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenStatusHasNoKnownCaseThenHttpStatusOutOfRangeIsThrown(): void
    {
        /** @Then an exception indicating the status is out of range should be thrown */
        $this->expectException(HttpStatusOutOfRange::class);
        $this->expectExceptionMessage('HTTP status <419> is not a known HTTP error status.');

        /** @When constructing a MappedError from a status inside the range that no HTTP status names */
        new MappedError(code: 'ERR', status: 419, message: 'msg');
    }

    public function testConstructionWhenHeaderValueIsMalformedThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a well-formed name carrying a value that breaks the field across lines */
        $headers = ['Retry-After' => "60\r\nX-Injected: 1"];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 429, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenHeaderNameEndsInLineFeedThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a header whose name ends in a line feed, which a dollar anchor alone would let through */
        $headers = ["Retry-After\n" => '60'];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 429, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenHeaderValueEndsInLineFeedThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a well-formed name carrying a value that ends in a line feed */
        $headers = ['Retry-After' => "60\n"];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 429, message: 'An error occurred.', headers: $headers);
    }

    #[DataProvider('connectionSpecificHeadersProvider')]
    public function testConstructionWhenHeaderIsConnectionSpecificThenHttpHeaderMalformedIsThrown(array $headers): void
    {
        /** @Given a connection-specific header, which HTTP/2 and HTTP/3 treat as a malformed response */

        /** @Then a malformed header exception says that the header belongs to the connection */
        $this->expectException(HttpHeaderMalformed::class);
        $this->expectExceptionMessageMatches('/^HTTP header <[A-Za-z-]+> belongs to the connection\.$/');

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 503, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenStatusExceedsUpperBoundaryThenHttpStatusOutOfRangeIsThrown(): void
    {
        /** @Then an exception indicating the status is out of range should be thrown */
        $this->expectException(HttpStatusOutOfRange::class);
        $this->expectExceptionMessage('HTTP status <600> is not a known HTTP error status.');

        /** @When constructing a MappedError above the upper boundary */
        new MappedError(code: 'ERR', status: 600, message: 'msg');
    }

    public function testConstructionWhenStatusIsBelowLowerBoundaryThenHttpStatusOutOfRangeIsThrown(): void
    {
        /** @Then an exception indicating the status is out of range should be thrown */
        $this->expectException(HttpStatusOutOfRange::class);
        $this->expectExceptionMessage('HTTP status <399> is not a known HTTP error status.');

        /** @When constructing a MappedError below the lower boundary */
        new MappedError(code: 'ERR', status: 399, message: 'msg');
    }

    public function testConstructionWhenTheTextOfAnObjectIsMalformedThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a header holding an object whose text breaks the field across lines */
        $headers = ['X-Note' => new RuntimeException("a\r\nX-Injected: 1")];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);
        $this->expectExceptionMessage('HTTP header <X-Note> is malformed.');

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenMultiValueHeaderCarriesMalformedValueThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a multi-value header whose second value breaks the field across lines */
        $headers = ['X-Custom' => ['a', "b\r\nX-Injected: 1"]];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);
    }

    public function testConstructionWhenNumericHeaderNameCarriesMalformedValueThenHttpHeaderMalformedIsThrown(): void
    {
        /** @Given a numeric header name, which PHP stores as an integer key, carrying a malformed value */
        $headers = ['404' => "x\r\n"];

        /** @Then a malformed header exception should be thrown */
        $this->expectException(HttpHeaderMalformed::class);

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 422, message: 'An error occurred.', headers: $headers);
    }

    #[DataProvider('headersWithoutTextProvider')]
    public function testConstructionWhenHeaderValueHasNoTextThenHttpHeaderMalformedIsThrown(array $headers): void
    {
        /** @Given a header whose value cannot be written as text */

        /** @Then a malformed header exception should be thrown, instead of the header being lost */
        $this->expectException(HttpHeaderMalformed::class);
        $this->expectExceptionMessage('HTTP header <Retry-After> is malformed.');

        /** @When constructing a MappedError with that header */
        new MappedError(code: 'ERR', status: 503, message: 'An error occurred.', headers: $headers);
    }

    public static function headersWithoutTextProvider(): array
    {
        return [
            'Null'         => ['headers' => ['Retry-After' => null]],
            'Nested list'  => ['headers' => ['Retry-After' => [['60']]]],
            'Empty object' => ['headers' => ['Retry-After' => new stdClass()]]
        ];
    }

    public static function trailersOnlyTeHeadersProvider(): array
    {
        return [
            'TE with trailers'                => ['headers' => ['TE' => 'trailers']],
            'TE with padded capital trailers' => ['headers' => ['TE' => ' Trailers ']],
            'TE with trailers in every value' => ['headers' => ['te' => ['trailers', 'TRAILERS']]]
        ];
    }

    public static function connectionSpecificHeadersProvider(): array
    {
        return [
            'Connection'                     => ['headers' => ['Connection' => 'close']],
            'Keep-Alive'                     => ['headers' => ['Keep-Alive' => 'timeout=5']],
            'Proxy-Connection in upper case' => ['headers' => ['PROXY-CONNECTION' => 'keep-alive']],
            'Transfer-Encoding'              => ['headers' => ['Transfer-Encoding' => 'chunked']],
            'Upgrade in lower case'          => ['headers' => ['upgrade' => 'h2c']],
            'TE with a coding'               => ['headers' => ['TE' => 'gzip']],
            'TE with a numeric value'        => ['headers' => ['TE' => 1]],
            'TE with trailers and a coding'  => ['headers' => ['te' => ['trailers', 'gzip']]]
        ];
    }
}
