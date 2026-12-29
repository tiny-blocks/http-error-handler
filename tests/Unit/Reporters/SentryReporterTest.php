<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit\Reporters;

use DateTimeImmutable;
use Exception;
use GuzzleHttp\Psr7\ServerRequest;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Frame;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\Stacktrace;
use Sentry\UserDataBag;
use Test\TinyBlocks\Http\ErrorHandler\Unit\ContextualException;
use Test\TinyBlocks\Http\ErrorHandler\Unit\LoginHandler;
use Test\TinyBlocks\Http\ErrorHandler\Unit\PrioritizedException;
use Test\TinyBlocks\Http\ErrorHandler\Unit\RecordingSentry;
use Test\TinyBlocks\Http\ErrorHandler\Unit\RoutingHandler;
use Test\TinyBlocks\Http\ErrorHandler\Unit\TaggedName;
use Test\TinyBlocks\Http\ErrorHandler\Unit\TaggedRegion;
use Test\TinyBlocks\Http\ErrorHandler\Unit\TaggedStatus;
use Test\TinyBlocks\Http\ErrorHandler\Unit\TaggingHandler;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnavailableContext;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnavailableExceptions;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnmappedExceptions;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnprocessableExceptions;
use TinyBlocks\Http\Code;
use TinyBlocks\Http\CorrelationId\CorrelationId;
use TinyBlocks\Http\CorrelationId\CorrelationIdMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\MappedError;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\Reporters\SentryReporter;
use TinyBlocks\Http\ErrorHandler\ReportingFilter;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;
use TinyBlocks\Http\ErrorHandler\RouteMiddleware;

use function Sentry\captureException;

final class SentryReporterTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        SentryReporter::initializedWith(
            dsn: 'https://examplePublicKey@o0.ingest.sentry.io/1',
            release: '',
            environment: 'local'
        );
    }

    protected function setUp(): void
    {
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        SentrySdk::endContext();
        ini_restore('zend.exception_ignore_args');
    }

    #[DataProvider('tagValuesDataProvider')]
    public function testReportWhenATagIsNotTextThenTheEventIsSent(array $tags, array $expected): void
    {
        /** @Given a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And an error whose exception carries the given tags */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new ContextualException(tags: $tags)
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the event has each tag that has a text, next to the ones of the library */
        self::assertNotNull($sentry->sent);
        self::assertSame(
            array_replace($expected, ['status_code' => '503', 'error_mapped' => 'false']),
            $sentry->sent->getTags()
        );
    }

    public function testReportWhenServerErrorThenEventReachesSentry(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the event carries the exception the middleware handled */
        self::assertNotNull($sentry->sent);
        self::assertSame('Boom', $sentry->sent->getExceptions()[0]->getValue());
        self::assertSame(Exception::class, $sentry->sent->getExceptions()[0]->getType());
    }

    public function testReportWhenClientErrorThenNothingReachesSentry(): void
    {
        /** @Given a request */
        $request = new ServerRequest('PUT', '/v1/orders/1');

        /** @And a handler that throws an exception a rule maps to 422 */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new LogicException('Invalid payload'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client under the default filter */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnprocessableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the quota is spared, because a 4xx is the described outcome of a client mistake */
        self::assertNull($sentry->sent);
    }

    public function testInitializedWithThenTheSdkNeverReadsTheRequestBody(): void
    {
        /** @Given the deployment values an application resolves from its environment */
        $dsn = 'https://examplePublicKey@o0.ingest.sentry.io/1';

        /** @When a reporter is built from them */
        SentryReporter::initializedWith(dsn: $dsn, release: 'client-gateway@1.0.0', environment: 'development');

        /** @Then the SDK is told never to read a body, so a password in one is never gathered */
        $options = SentrySdk::getClient()->getOptions();
        self::assertSame('never', $options->getMaxRequestBodySize());
    }

    public function testInitializedWithWhenDsnIsEmptyThenTheSdkStaysDisabled(): void
    {
        /** @Given an environment with reporting switched off */
        $dsn = '';

        /** @When a reporter is built from it */
        SentryReporter::initializedWith(dsn: $dsn, release: 'client-gateway@1.0.0', environment: 'local');

        /** @Then the SDK holds no DSN, so nothing is ever sent */
        self::assertNull(SentrySdk::getClient()->getOptions()->getDsn());
    }

    public function testReportWhenServerErrorThenContextCarriesMethodAndPath(): void
    {
        /** @Given a request carrying a method and a path */
        $request = new ServerRequest('POST', '/v1/orders');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the path travels as context, never as a tag, because a tag is an index */
        self::assertNotNull($sentry->sent);
        self::assertSame('POST', $sentry->sent->getContexts()['http']['method']);
        self::assertSame('/v1/orders', $sentry->sent->getContexts()['http']['path']);
        self::assertArrayNotHasKey('path', $sentry->sent->getTags());
    }

    public function testInitializedWithWhenFramesCarryArgumentsThenNoneIsSent(): void
    {
        /** @Given a reporter built from the deployment values */
        SentryReporter::initializedWith(
            dsn: 'https://examplePublicKey@o0.ingest.sentry.io/1',
            release: 'client-gateway@1.0.0',
            environment: 'development'
        );

        /** @And a frame holding the argument of a login */
        $raised = new Frame(functionName: 'login', file: 'Login.php', line: 9, vars: ['password' => 'hunter2']);

        /** @And another one the SDK gathers for the event itself */
        $gathered = new Frame(functionName: 'capture', file: 'Kernel.php', line: 3, vars: ['password' => 'hunter2']);

        /** @And the event of a fatal error, whose message prints the trace */
        $event = Event::createEvent()
            ->setStacktrace(stacktrace: new Stacktrace(frames: [$gathered]))
            ->setExceptions(exceptions: [
                new ExceptionDataBag(
                    exception: new Exception(
                        "Uncaught Refused: No.\nStack trace:\n#0 Login.php(9): login('hunter2')\n#1 {main}\n  thrown"
                    ),
                    stacktrace: new Stacktrace(frames: [$raised])
                )
            ]);

        /** @When the SDK runs the hook it calls before sending */
        $options = SentrySdk::getClient()->getOptions();
        $sent = ($options->getBeforeSendCallback())($event, null);

        /** @Then no frame holds an argument, and neither does the message */
        self::assertNotNull($sent);
        self::assertSame([], $raised->getVars());
        self::assertSame([], $gathered->getVars());
        self::assertSame("Uncaught Refused: No.\n  thrown", $sent->getExceptions()[0]->getValue());
    }

    public function testReportWhenMappedServerErrorThenTagsCarryTheMappedCode(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception a rule maps to 503 */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('Upstream down'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the tags carry the rule that matched, which groups the issue by domain outcome */
        self::assertNotNull($sentry->sent);
        self::assertSame('503', $sentry->sent->getTags()['status_code']);
        self::assertSame('true', $sentry->sent->getTags()['error_mapped']);
        self::assertSame('UPSTREAM_UNAVAILABLE', $sentry->sent->getTags()['error_code']);
    }

    public function testReportWhenTheClientTagsABuiltInNameThenTheBuiltInWins(): void
    {
        /** @Given the default tags of an application, some with a name that the library sends */
        $tags = [
            'service'        => 'payment',
            'error_code'     => 'OWN_CODE',
            'status_code'    => '200',
            'error_mapped'   => 'no',
            'correlation_id' => 'own-identifier'
        ];

        /** @And the identifier of the request */
        $correlationId = new readonly class implements CorrelationId {
            public function toString(): string
            {
                return '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
            }
        };

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And that client sending them with every event */
        $sentry->client()->getOptions()->setTags(tags: $tags);

        /** @And an error that a rule described */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Upstream down'),
            mapped: new MappedError(code: 'UPSTREAM_UNAVAILABLE', status: 503, message: 'Try again soon.'),
            correlationId: $correlationId
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the library keeps its own tags, and the other default still travels */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                'service'        => 'payment',
                'error_code'     => 'UPSTREAM_UNAVAILABLE',
                'status_code'    => '503',
                'error_mapped'   => 'true',
                'correlation_id' => '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'
            ],
            $sentry->sent->getTags()
        );
    }

    public function testInitializedWithThenTheSdkGathersNoPersonalDataByItself(): void
    {
        /** @Given the deployment values an application resolves from its environment */
        $dsn = 'https://examplePublicKey@o0.ingest.sentry.io/1';

        /** @When a reporter is built from them */
        SentryReporter::initializedWith(dsn: $dsn, release: 'client-gateway@1.0.0', environment: 'development');

        /** @Then no category that can hold personal data is gathered */
        $collection = SentrySdk::getClient()->getOptions()->getDataCollection();
        self::assertSame([], $collection->getHttpBodies());
        self::assertSame(['inputs' => false, 'outputs' => false], $collection->getGenAi());
        self::assertFalse($collection->shouldCollectQueues());
        self::assertFalse($collection->shouldCollectUserInfo());
        self::assertFalse($collection->shouldCollectDatabaseQueryData());
        self::assertTrue($collection->getCookies()->isOff());
        self::assertTrue($collection->getUrlQueryParams()->isOff());
        self::assertTrue($collection->getStackFrameVariables()->isOff());

        /** @And neither are the headers of a request and of a response */
        $headers = $collection->getHttpHeaders();
        self::assertTrue($headers['request']->isOff());
        self::assertTrue($headers['response']->isOff());
    }

    public function testReportWhenRequestCarriesCorrelationIdThenEventIsTagged(): void
    {
        /** @Given a correlation identifier the request carries */
        $correlationId = new readonly class implements CorrelationId {
            public function toString(): string
            {
                return '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
            }
        };

        /** @And a request carrying it */
        $request = new ServerRequest('GET', '/v1/orders')
            ->withAttribute(CorrelationIdMiddleware::ATTRIBUTE_NAME, $correlationId);

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the issue and the log entries of every service share one identifier */
        self::assertNotNull($sentry->sent);
        self::assertSame('0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', $sentry->sent->getTags()['correlation_id']);
    }

    public function testReportWhenRequestCarriesNoCorrelationIdThenTagIsAbsent(): void
    {
        /** @Given a request with no correlation identifier */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the tag is absent instead of invented */
        self::assertNotNull($sentry->sent);
        self::assertArrayNotHasKey('correlation_id', $sentry->sent->getTags());
    }

    public function testReportWhenTheRequestTagsABuiltInNameThenTheBuiltInWins(): void
    {
        /** @Given the tags of a request, some with a name that the library sends */
        $tags = [
            'service'        => 'payment',
            'error_code'     => 'OWN_CODE',
            'status_code'    => '200',
            'error_mapped'   => 'no',
            'correlation_id' => 'own-identifier'
        ];

        /** @And the identifier of the request */
        $correlationId = new readonly class implements CorrelationId {
            public function toString(): string
            {
                return '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
            }
        };

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And an error that a rule described */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Upstream down'),
            tags: $tags,
            mapped: new MappedError(code: 'UPSTREAM_UNAVAILABLE', status: 503, message: 'Try again soon.'),
            correlationId: $correlationId
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the library keeps its own tags, and the other tag still travels */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                'service'        => 'payment',
                'error_code'     => 'UPSTREAM_UNAVAILABLE',
                'status_code'    => '503',
                'error_mapped'   => 'true',
                'correlation_id' => '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'
            ],
            $sentry->sent->getTags()
        );
    }

    public function testReportWhenUnmappedFilterThenMappedClientErrorIsDropped(): void
    {
        /** @Given a request */
        $request = new ServerRequest('PUT', '/v1/orders/1');

        /** @And a handler that throws an exception a rule maps to 422 */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new LogicException('Invalid payload'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose filter adds back what no rule described */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnprocessableExceptions())
            ->withReporter(
                reporter: SentryReporter::from(
                    client: $sentry->client(),
                    filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED
                )
            )
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then a described client error stays out, because validation is expected behavior */
        self::assertNull($sentry->sent);
    }

    public function testReportWhenUnmappedServerErrorThenTagsDescribeTheStatus(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the tags state the status and that no rule described the exception */
        self::assertNotNull($sentry->sent);
        self::assertSame('500', $sentry->sent->getTags()['status_code']);
        self::assertSame('false', $sentry->sent->getTags()['error_mapped']);
        self::assertArrayNotHasKey('error_code', $sentry->sent->getTags());
    }

    public function testInitializedWithWhenReleaseIsEmptyThenNoReleaseIsReported(): void
    {
        /** @Given a deployment that carries no version, as a working tree does not */
        $release = '';

        /** @When a reporter is built from it */
        SentryReporter::initializedWith(
            dsn: 'https://examplePublicKey@o0.ingest.sentry.io/1',
            release: $release,
            environment: 'local'
        );

        /** @Then the release is absent instead of an empty one */
        self::assertNull(SentrySdk::getClient()->getOptions()->getRelease());
    }

    public function testReportWhenALayerBelowTagsTheRequestThenTheEventCarriesIt(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a layer that learns the tenant while handling it, then fails */
        $handler = new TaggingHandler(
            key: 'organization_id',
            value: '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b',
            failure: new RuntimeException('Upstream down')
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then what the request accumulated below survives the immutable copies above it */
        self::assertNotNull($sentry->sent);
        self::assertSame('0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', $sentry->sent->getTags()['organization_id']);
    }

    public function testReportWhenTheExceptionTagsABuiltInNameThenTheBuiltInWins(): void
    {
        /** @Given the tags of an exception, some with a name that the library sends */
        $tags = [
            'service'        => 'payment',
            'error_code'     => 'OWN_CODE',
            'status_code'    => '200',
            'error_mapped'   => 'no',
            'correlation_id' => 'own-identifier'
        ];

        /** @And the identifier of the request */
        $correlationId = new readonly class implements CorrelationId {
            public function toString(): string
            {
                return '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
            }
        };

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And an error that a rule described */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new ContextualException(tags: $tags),
            mapped: new MappedError(code: 'UPSTREAM_UNAVAILABLE', status: 503, message: 'Try again soon.'),
            correlationId: $correlationId
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the library keeps its own tags, and the other tag still travels */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                'service'        => 'payment',
                'error_code'     => 'UPSTREAM_UNAVAILABLE',
                'status_code'    => '503',
                'error_mapped'   => 'true',
                'correlation_id' => '0199a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'
            ],
            $sentry->sent->getTags()
        );
    }

    public function testReportWhenContextDeclaresNoPriorityThenTheStatusDecidesIt(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/unknown');

        /** @And a handler throwing a 4xx no rule describes, whose context declares no priority */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(
            new ContextualException(tags: ['service' => 'identity'], status: Code::NOT_FOUND->value)
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose filter adds back what no rule described */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(
                reporter: SentryReporter::from(
                    client: $sentry->client(),
                    filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED
                )
            )
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the client error falls back to the middle of the scale, and the tags still travel */
        self::assertNotNull($sentry->sent);
        self::assertSame('identity', $sentry->sent->getTags()['service']);
        self::assertEquals(Severity::warning(), $sentry->sent->getLevel());
    }

    public function testReportWhenExceptionCarriesContextThenItsTagsReachTheEvent(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler throwing an exception that names the service that refused */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new ContextualException(tags: ['service' => 'payment']));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then what only the raising site knew becomes an index at the provider */
        self::assertNotNull($sentry->sent);
        self::assertSame('payment', $sentry->sent->getTags()['service']);
        self::assertEquals(Severity::fatal(), $sentry->sent->getLevel());
    }

    public function testReportWhenUndescribedServerErrorThenEventIsLeveledAsFatal(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then a condition nobody described reaches the provider at the top of the scale */
        self::assertNotNull($sentry->sent);
        self::assertEquals(Severity::fatal(), $sentry->sent->getLevel());
    }

    public function testReportWhenTheConsumerReplacesTheRuleThenItsPriorityDecides(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler throwing a server error the library would call high */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('Upstream down'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose consumer decided a 5xx deserves no interruption */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withPriority(
                resolver: static fn(?MappedError $mapped, Code $status): ReportingPriority => ReportingPriority::LOW
            )
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the rule the consumer registered replaces the one the library ships */
        self::assertNotNull($sentry->sent);
        self::assertEquals(Severity::info(), $sentry->sent->getLevel());
    }

    public function testReportWhenUnmappedFilterThenMappedServerErrorReachesSentry(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler that throws an exception a rule maps to 503 */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('Upstream down'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose filter adds back what no rule described */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(
                reporter: SentryReporter::from(
                    client: $sentry->client(),
                    filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED
                )
            )
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then a described server failure still reaches the provider */
        self::assertNotNull($sentry->sent);
        self::assertSame('503', $sentry->sent->getTags()['status_code']);
    }

    public function testReportWhenClientErrorIsForwardedThenEventIsLeveledAsWarning(): void
    {
        /** @Given a request */
        $request = new ServerRequest('PUT', '/v1/orders/1');

        /** @And a handler that throws an exception a rule maps to 422 */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new LogicException('Invalid payload'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose filter keeps every handled error */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnprocessableExceptions())
            ->withReporter(
                reporter: SentryReporter::from(
                    client: $sentry->client(),
                    filter: ReportingFilter::EVERY_ERROR
                )
            )
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then a client error is a warning, the same split the log entry uses */
        self::assertNotNull($sentry->sent);
        self::assertEquals(Severity::warning(), $sentry->sent->getLevel());
    }

    public function testReportWhenTheRouteIsNamedThenTheEventCarriesItAsTransaction(): void
    {
        /** @Given a request whose path carries an identifier */
        $request = new ServerRequest('POST', '/v1/orders/1');

        /** @And a handler that throws an exception no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request through a stack that names the route */
        $middleware->process($request, new RoutingHandler(
            handler: $handler,
            middleware: RouteMiddleware::resolvedBy(
                resolver: static fn(ServerRequestInterface $request): string => 'POST /v1/orders/{id}'
            )
        ));

        /** @Then the transaction is the pattern, which is what keeps the dimension low cardinality */
        self::assertNotNull($sentry->sent);
        self::assertSame('POST /v1/orders/{id}', $sentry->sent->getTransaction());
    }

    public function testReportWhenContextDeclaresACriticalFailureThenSeverityIsFatal(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler throwing a failure the raising site considers the worst it can name */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(
            new PrioritizedException(priority: ReportingPriority::CRITICAL)
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the top of the neutral scale reaches the provider as the top of its own */
        self::assertNotNull($sentry->sent);
        self::assertEquals(Severity::fatal(), $sentry->sent->getLevel());
    }

    public function testReportWhenUnmappedFilterThenUnmappedClientErrorReachesSentry(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/unknown');

        /** @And a handler that throws an exception declaring a 4xx that no rule describes */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new Exception('Boom', Code::NOT_FOUND->value));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware whose filter adds back what no rule described */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(
                reporter: SentryReporter::from(
                    client: $sentry->client(),
                    filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED
                )
            )
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the gap in the mapping table surfaces even though the status is a 4xx */
        self::assertNotNull($sentry->sent);
        self::assertSame('404', $sentry->sent->getTags()['status_code']);
    }

    public function testInitializedWithThenTheCurrentClientCarriesTheDeploymentValues(): void
    {
        /** @Given the deployment values an application resolves from its environment */
        $dsn = 'https://examplePublicKey@o0.ingest.sentry.io/1';

        /** @When a reporter is built from them */
        SentryReporter::initializedWith(dsn: $dsn, release: 'client-gateway@1.0.0', environment: 'development');

        /** @Then the SDK is booted and its client is the current one, carrying those values */
        $options = SentrySdk::getClient()->getOptions();
        self::assertSame('client-gateway@1.0.0', $options->getRelease());
        self::assertSame('development', $options->getEnvironment());
        self::assertSame('1', $options->getDsn()?->getProjectId());
    }

    public function testReportWhenEachRequestHasItsContextThenTheEventCarriesItsScope(): void
    {
        /** @Given a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And its client as the current one of a worker */
        SentrySdk::init(client: $sentry->client());

        /** @And a reporter wired when the worker started */
        $reporter = SentryReporter::from(client: SentrySdk::getClient());

        /** @And a request served in a context of its own */
        SentrySdk::startContext();

        /** @And what that request left in the scope of its context */
        SentrySdk::getIsolationScope()->setTag(key: 'tenant', value: 'acme');

        /** @When an error of that request is reported */
        $reporter->report(error: new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        ));

        /** @Then the event has the scope of the request */
        self::assertNotNull($sentry->sent);
        self::assertSame('acme', $sentry->sent->getTags()['tenant']);
    }

    public function testReportWhenPhpCollectsArgumentsThenNoFrameOfTheChainCarriesThem(): void
    {
        /** @Given a request */
        $request = new ServerRequest('POST', '/v1/sessions');

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to a client the application holds */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnmappedExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware handles a login that fails with the password in two chained exceptions */
        $middleware->process($request, new LoginHandler(password: 'hunter2'));

        /** @Then both exceptions are sent */
        $exceptions = ($sentry->sent?->getExceptions() ?? []);
        self::assertCount(2, $exceptions);

        /** @And no frame of either carries an argument */
        $frames = array_merge(...array_map(
            static fn(ExceptionDataBag $exception): array => ($exception->getStacktrace()?->getFrames() ?? []),
            $exceptions
        ));
        self::assertNotEmpty($frames);
        self::assertSame([], array_filter(array_map(static fn(Frame $frame): array => $frame->getVars(), $frames)));
    }

    public function testReportWhenExceptionCarriesNoContextThenNothingIsAddedToTheEvent(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler throwing an exception that carries no supplement */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(new RuntimeException('Upstream down'));

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the event carries the request tags alone, the behavior every exception had before */
        self::assertNotNull($sentry->sent);
        self::assertArrayNotHasKey('service', $sentry->sent->getTags());
        self::assertEquals(Severity::error(), $sentry->sent->getLevel());
    }

    public function testReportWhenContextOverridesPriorityThenSeverityFollowsTheOverride(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a handler throwing a server error the raising site considers unremarkable */
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willThrowException(
            new PrioritizedException(priority: ReportingPriority::LOW)
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the declared priority wins over the one a 503 would have yielded */
        self::assertNotNull($sentry->sent);
        self::assertEquals(Severity::info(), $sentry->sent->getLevel());
    }

    public function testReportWhenTheApplicationCapturedTheExceptionThenItIsSentOnlyOnce(): void
    {
        /** @Given a client with the integrations that the SDK has by default */
        $sentry = new RecordingSentry(defaultIntegrations: true);
        SentrySdk::init(client: $sentry->client());

        /** @And an exception that the application captured by itself */
        $exception = new RuntimeException('Down.');
        captureException(exception: $exception);
        $captured = $sentry->sent;

        /** @When the same exception is reported */
        SentryReporter::from(client: $sentry->client())->report(error: new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: $exception
        ));

        /** @Then the event of the application is the only one */
        self::assertNotNull($captured);
        self::assertSame($captured, $sentry->sent);
    }

    public function testReportWhenTheClientHasDefaultTagsThenTheExceptionAndTheRequestWin(): void
    {
        /** @Given a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And that client sending default tags with every event */
        $sentry->client()->getOptions()->setTags(
            tags: ['zone' => 'default', 'region' => 'default', 'service' => 'default']
        );

        /** @And an error whose request and exception refine two of them */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new ContextualException(tags: ['region' => 'exception']),
            tags: ['zone' => 'request', 'region' => 'request']
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the default travels only where nobody refined it */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                'zone'         => 'request',
                'region'       => 'exception',
                'service'      => 'default',
                'status_code'  => '503',
                'error_mapped' => 'false'
            ],
            $sentry->sent->getTags()
        );
    }

    public function testReportWhenTheLibraryHasNoValueForABuiltInNameThenTheOwnTagTravels(): void
    {
        /** @Given the tags of an exception, named as two that depend on the rule and on the identifier */
        $tags = ['error_code' => 'OWN_CODE', 'correlation_id' => 'own-identifier'];

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And an error with no rule and no identifier */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new ContextualException(tags: $tags)
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then nothing collides, so both travel */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                'error_code'     => 'OWN_CODE',
                'status_code'    => '503',
                'error_mapped'   => 'false',
                'correlation_id' => 'own-identifier'
            ],
            $sentry->sent->getTags()
        );
    }

    public function testReportWhenTheRequestAndTheExceptionTagANumberThenTheExceptionWins(): void
    {
        /** @Given a layer tagging a number the exception also carries */
        $handler = new TaggingHandler(
            key: '404',
            value: 'request',
            failure: new ContextualException(tags: ['404' => 'exception'])
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes a request */
        $middleware->process(new ServerRequest('GET', '/v1/orders'), $handler);

        /** @Then the number is still the name of the tag, with the value of the exception */
        self::assertNotNull($sentry->sent);
        self::assertEquals(
            [
                '404'          => 'exception',
                'status_code'  => '500',
                'error_mapped' => 'false'
            ],
            $sentry->sent->getTags()
        );
    }

    #[DataProvider('paddedDsnDataProvider')]
    public function testInitializedWithWhenTheDsnHasWhiteSpaceAroundItThenTheProjectIsKept(string $dsn): void
    {
        /** @Given the DSN of a project, as a secret read from a file gives it */

        /** @When a reporter is built from it */
        SentryReporter::initializedWith(dsn: $dsn, release: '', environment: 'production');

        /** @Then the reports go to that project */
        self::assertSame(
            'https://examplePublicKey@o0.ingest.sentry.io/1',
            (string)SentrySdk::getClient()->getOptions()->getDsn()
        );
    }

    public function testReportWhenTheCurrentClientIsAnotherThenOnlyTheOneOfTheReporterSends(): void
    {
        /** @Given a client that the application uses for everything else */
        $current = new RecordingSentry();
        SentrySdk::init(client: $current->client());

        /** @And another client for the errors */
        $sentry = new RecordingSentry();

        /** @When an error is reported to the second one */
        SentryReporter::from(client: $sentry->client())->report(error: new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new RuntimeException('Down.')
        ));

        /** @Then only the second one sends it */
        self::assertNull($current->sent);
        self::assertNotNull($sentry->sent);

        /** @And the first one is still the current client */
        self::assertSame($current->client(), SentrySdk::getClient());
    }

    public function testReportWhenTheExceptionHasNoTextForATagThenTheOneOfTheRequestTravels(): void
    {
        /** @Given a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And an error whose request has a tag that the exception leaves empty */
        $error = new ReportedError(
            path: '/v1/orders',
            method: 'GET',
            status: Code::SERVICE_UNAVAILABLE,
            priority: ReportingPriority::HIGH,
            exception: new ContextualException(tags: ['tenant' => null]),
            tags: ['tenant' => 'acme']
        );

        /** @When the error is reported */
        SentryReporter::from(client: $sentry->client())->report(error: $error);

        /** @Then the event has the tag of the request */
        self::assertNotNull($sentry->sent);
        self::assertSame('acme', $sentry->sent->getTags()['tenant']);
    }

    public function testReportWhenTheExceptionCannotNameItsTagsThenTheOnesOfTheRequestTravel(): void
    {
        /** @Given a layer tagging the request, and an exception that cannot name its own tags */
        $handler = new TaggingHandler(key: 'tenant', value: 'acme', failure: new UnavailableContext());

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes a request */
        $middleware->process(new ServerRequest('GET', '/v1/orders'), $handler);

        /** @Then the event is sent with the tag of the request */
        self::assertNotNull($sentry->sent);
        self::assertSame('acme', $sentry->sent->getTags()['tenant']);
    }

    public function testInitializedWithWhenTheSdkGathersTheRequestAndTheUserThenNeitherIsSent(): void
    {
        /** @Given a reporter built from the deployment values */
        SentryReporter::initializedWith(
            dsn: 'https://examplePublicKey@o0.ingest.sentry.io/1',
            release: 'client-gateway@1.0.0',
            environment: 'development'
        );

        /** @And an event carrying what the SDK gathers on its own while a login fails */
        $user = UserDataBag::createFromUserIdentifier(id: '0199a1b2-7c3d-7e4f-8a5b-6c7d8e9f0a1b')
            ->setEmail(email: 'ana@example.com');

        $event = Event::createEvent()
            ->setUser(user: $user)
            ->setRequest(request: [
                'url'          => 'https://api.example.com/v1/sessions?phone=5511999999999',
                'data'         => ['email' => 'ana@example.com', 'password' => 'correct horse'],
                'method'       => 'POST',
                'headers'      => ['Authorization' => ['Bearer token']],
                'query_string' => 'phone=5511999999999'
            ]);

        /** @When the SDK runs the hook it calls before sending */
        $options = SentrySdk::getClient()->getOptions();
        $sent = ($options->getBeforeSendCallback())($event, null);

        /** @Then the event leaves without the request and without the user */
        self::assertNotNull($sent);
        self::assertNull($sent->getUser());
        self::assertSame([], $sent->getRequest());
    }

    public function testReportWhenBothTheRequestAndTheExceptionTagTheSameNameThenTheExceptionWins(): void
    {
        /** @Given a request */
        $request = new ServerRequest('GET', '/v1/orders');

        /** @And a layer tagging a name the exception also carries */
        $handler = new TaggingHandler(
            key: 'service',
            value: 'organization',
            failure: new ContextualException(tags: ['service' => 'payment'])
        );

        /** @And a Sentry transport recording whatever the client sends */
        $sentry = new RecordingSentry();

        /** @And a middleware reporting to that client */
        $middleware = ErrorMiddleware::create()
            ->withMapping(mapping: new UnavailableExceptions())
            ->withReporter(reporter: SentryReporter::from(client: $sentry->client()))
            ->build();

        /** @When the middleware processes the request */
        $middleware->process($request, $handler);

        /** @Then the one that describes this failure beats the one that describes the request */
        self::assertNotNull($sentry->sent);
        self::assertSame('payment', $sentry->sent->getTags()['service']);
    }

    public static function paddedDsnDataProvider(): array
    {
        return [
            'Space around'            => ['dsn' => ' https://examplePublicKey@o0.ingest.sentry.io/1 '],
            'Line feed at the end'    => ['dsn' => "https://examplePublicKey@o0.ingest.sentry.io/1\n"],
            'Windows line at the end' => ['dsn' => "https://examplePublicKey@o0.ingest.sentry.io/1\r\n"]
        ];
    }

    public static function tagValuesDataProvider(): array
    {
        return [
            'Date'                   => ['tags' => ['due' => new DateTimeImmutable()], 'expected' => []],
            'List'                   => ['tags' => ['carrier'], 'expected' => ['carrier']],
            'Null'                   => ['tags' => ['tenant' => null], 'expected' => []],
            'True'                   => ['tags' => ['retried' => true], 'expected' => ['retried' => 'true']],
            'Array'                  => ['tags' => ['ids' => [1, 2]], 'expected' => []],
            'False'                  => ['tags' => ['retried' => false], 'expected' => ['retried' => 'false']],
            'Float'                  => ['tags' => ['ratio' => 1.5], 'expected' => ['ratio' => '1.5']],
            'Integer'                => ['tags' => ['order' => 42], 'expected' => ['order' => '42']],
            'Pure enum'              => [
                'tags'     => ['region' => TaggedRegion::SOUTH],
                'expected' => ['region' => 'SOUTH']
            ],
            'Stringable'             => [
                'tags'     => ['service' => new TaggedName(name: 'carrier')],
                'expected' => ['service' => 'carrier']
            ],
            'Backed enum'            => [
                'tags'     => ['outcome' => TaggedStatus::REFUSED],
                'expected' => ['outcome' => 'refused']
            ],
            'Numeric name'           => ['tags' => ['404' => 'yes'], 'expected' => ['404' => 'yes']],
            'Stringable that throws' => [
                'tags'     => ['service' => new TaggedName(name: null), 'tenant' => 'acme'],
                'expected' => ['tenant' => 'acme']
            ]
        ];
    }
}
