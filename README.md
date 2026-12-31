# Http Error Handler

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-error-handler/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [ErrorMiddleware](#errormiddleware)
    + [ErrorMiddlewareBuilder](#errormiddlewarebuilder)
    + [ExceptionMapping](#exceptionmapping)
    + [ExceptionMappingTable](#exceptionmappingtable)
    + [ExceptionMappingRule](#exceptionmappingrule)
    + [MappedError](#mappederror)
    + [ErrorPayload](#errorpayload)
    + [ErrorHandlingSettings](#errorhandlingsettings)
    + [ErrorFormat](#errorformat)
    + [ErrorReporter](#errorreporter)
    + [ReportedError](#reportederror)
    + [ReportingFilter](#reportingfilter)
    + [ReportingContext](#reportingcontext)
    + [ReportingTags](#reportingtags)
    + [ReportingPriority](#reportingpriority)
    + [PrioritizedError](#prioritizederror)
    + [RouteMiddleware](#routemiddleware)
    + [SentryReporter](#sentryreporter)
    + [DeferredErrorReporter](#deferrederrorreporter)
    + [SilentErrorReporter](#silenterrorreporter)
    + [ExceptionMatcher](#exceptionmatcher)
* [FAQ](#faq)
* [License](#license)
* [Contributing](#contributing)

## Overview

[Http Error Handler](https://tiny-blocks.github.io/http-error-handler/) catches the exceptions of an HTTP application
and answers with a JSON error. It is a PSR-15 middleware, and you declare which exception becomes which code, status,
and message.

It can also log each error and report it to an error tracker. A reporter for Sentry comes with the library.

## Installation

```bash
composer require tiny-blocks/http-error-handler
```

## How to use

Implement `ExceptionMapping` with your rules, and build `ErrorMiddleware` with it. This example calls the middleware
directly, as a framework does.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;

final readonly class OrderExceptionMapping implements ExceptionMapping
{
    public function mappings(): ExceptionMappingTable
    {
        return ExceptionMappingTable::create()
            ->when(exceptionClass: OutOfBoundsException::class)
            ->mapsTo(code: 'ORDER_NOT_FOUND', status: 404, message: 'The order does not exist.')
            ->whenSubclassOf(baseException: DomainException::class)
            ->mapsTo(code: 'ORDER_REFUSED', status: 422, message: 'The order was refused.');
    }
}

# Your framework supplies the request and the handler. This handler fails.
$request = new ServerRequest('GET', '/orders/42');
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new OutOfBoundsException(message: 'No row for order 42.');
    }
};

$middleware = ErrorMiddleware::create()->withMapping(mapping: new OrderExceptionMapping())->build();

$response = $middleware->process($request, $handler);

$response->getStatusCode(); # 404
$response->getBody();       # {"code":"ORDER_NOT_FOUND","message":"The order does not exist."}
```

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works. The short examples below use the
names of this one, and the other classes they name are in the same namespace, `TinyBlocks\Http\ErrorHandler`, unless the
text gives another.

The exceptions are in `TinyBlocks\Http\ErrorHandler\Exceptions`.

### ErrorMiddleware

The middleware, which implements `MiddlewareInterface` of PSR-15. The client always receives JSON, whatever fails. It
has a `code` and a `message` unless you choose another [ErrorFormat](#errorformat).

The position of the middleware decides what it catches. In Slim, the last middleware added runs first:

```php
$application->add($errorMiddleware);
$application->add($logMiddleware);
# Runs first.
$application->add($correlationIdMiddleware);
```

| Other middleware                                | Runs                                                        |
|-------------------------------------------------|-------------------------------------------------------------|
| `CorrelationIdMiddleware`                       | Before this one, so logs and reports have the identifier.   |
| One that logs requests, such as `LogMiddleware` | Before this one, so it logs the error response.             |
| The routing of the framework                    | After this one, so an unknown path is answered as an error. |
| [RouteMiddleware](#routemiddleware)             | After the routing, where the matched route is known.        |

`LogMiddleware` is in [tiny-blocks/http-logging](https://github.com/tiny-blocks/http-logging). `CorrelationIdMiddleware`
is in [tiny-blocks/http-correlation-id](https://github.com/tiny-blocks/http-correlation-id), which is installed with
this library, and there is nothing else to configure.

#### ErrorMiddleware::create

Returns an [ErrorMiddlewareBuilder](#errormiddlewarebuilder), where you set the rules and the options.

```php
$middleware = ErrorMiddleware::create()->withMapping(mapping: new OrderExceptionMapping())->build();
```

#### ErrorMiddleware::build

Creates the middleware from all its parts at once, without defaults except the reporter. The builder calls it. Prefer
[ErrorMiddleware::create](#errormiddlewarecreate), which asks only for a mapping.

```php
$middleware = ErrorMiddleware::build(
    logger: null,
    message: static fn(ErrorPayload $payload): string => $payload->message,
    mappings: new OrderExceptionMapping()->mappings(),
    priority: ReportingPriority::from(...),
    settings: ErrorHandlingSettings::default(),
    fallbackOnUnmapped: true
);
```

### ErrorMiddlewareBuilder

Sets the options of the middleware. Only a mapping is required. The builder never changes. Each method returns a copy,
so use what it returns. Several middlewares can start from the same builder.

#### ErrorMiddlewareBuilder::withMapping

Adds the rules of an [ExceptionMapping](#exceptionmapping) after the ones already there. The rules are read once, here.

```php
$builder = ErrorMiddleware::create()->withMapping(mapping: new OrderExceptionMapping());
```

#### ErrorMiddlewareBuilder::withMappings

Adds the rules of several mappings, for when several modules own one. They are evaluated in the order given, as if they
were one table.

```php
$mappings = [new OrderExceptionMapping(), new UserExceptionMapping()];
$middleware = ErrorMiddleware::create()->withMappings(...$mappings)->build();
```

#### ErrorMiddlewareBuilder::withMessage

Changes the message that the client reads, for example to translate it. The closure receives an
[ErrorPayload](#errorpayload) and the request. Without it, the client reads the message of the rule.

```php
$messages = ['ORDER_NOT_FOUND' => 'O pedido não existe.'];
$translate = static fn(ErrorPayload $payload): string => $messages[$payload->code] ?? $payload->message;
$builder = ErrorMiddleware::create()->withMessage(resolver: $translate);
```

With it, the order of the main example is answered with `{"code":"ORDER_NOT_FOUND","message":"O pedido não existe."}`.

#### ErrorMiddlewareBuilder::withLogger

Sets the PSR-3 logger, or removes it with `null`. **Nothing is logged until `logErrors` is on in
[ErrorHandlingSettings](#errorhandlingsettings)**, which also describes the entry.

```php
$builder = ErrorMiddleware::create()->withLogger(logger: $logger);
```

#### ErrorMiddlewareBuilder::withSettings

Sets what is logged and shown, and the format of the body. When it is omitted, the settings are
[ErrorHandlingSettings::default](#errorhandlingsettingsdefault).

```php
$settings = ErrorHandlingSettings::from(logErrors: true, logErrorDetails: true, displayErrorDetails: false);
$builder = ErrorMiddleware::create()->withLogger(logger: $logger)->withSettings(settings: $settings);
```

#### ErrorMiddlewareBuilder::withReporter

Adds an [ErrorReporter](#errorreporter). Call it once for each reporter.

```php
$builder = ErrorMiddleware::create()->withReporter(reporter: new SilentErrorReporter());
```

#### ErrorMiddlewareBuilder::withPriority

Replaces the rule that gives a [ReportingPriority](#reportingpriority) to each error. The closure receives the
[MappedError](#mappederror), or `null`, and the status, a `TinyBlocks\Http\Code`.

```php
$priority = static fn(?MappedError $mapped, Code $status): ReportingPriority
    => $status === Code::NOT_FOUND ? ReportingPriority::LOW : ReportingPriority::from(mapped: $mapped, status: $status);
$builder = ErrorMiddleware::create()->withPriority(resolver: $priority);
```

An exception that implements [PrioritizedError](#prioritizederror) wins over this rule.

#### ErrorMiddlewareBuilder::withFallbackOnUnmapped

Sets what happens to the exceptions that no rule matches. When it is omitted, or `true`, the middleware answers them:

| Exception                      | Answer                                                                    |
|--------------------------------|---------------------------------------------------------------------------|
| Its code is a known 4xx        | That status, such as `404 {"code":"NOT_FOUND","message":"Not Found."}`    |
| Any other, a 5xx code included | `500 {"code":"INTERNAL_ERROR","message":"An unexpected error occurred."}` |

The first row covers the routing exceptions whose code is the status, as the ones of Slim, which need no rule. A
framework that keeps the status in `getStatusCode()` needs a rule for its base exception.

**Map the exceptions of your HTTP client.** It may use the status of the other service as the code of its exception. A
`401` caused by an expired credential of yours would then tell your caller that they are not authenticated.

Pass `false` to rethrow these exceptions, so that an outer handler sees them. They are then neither logged nor reported.

```php
$builder = ErrorMiddleware::create()->withFallbackOnUnmapped(fallbackOnUnmapped: false);
```

#### ErrorMiddlewareBuilder::build

Creates the [ErrorMiddleware](#errormiddleware).

```php
$middleware = ErrorMiddleware::create()->withMapping(mapping: new OrderExceptionMapping())->build();
$middleware->process($request, $handler)->getStatusCode(); # 404
```

Raises `MappingNotConfigured` when there is no mapping.

### ExceptionMapping

The interface you implement to declare your rules, usually one class for each module. The main example has an
implementation.

#### ExceptionMapping::mappings

Returns the [ExceptionMappingTable](#exceptionmappingtable) with the rules of this mapping.

```php
$table = new OrderExceptionMapping()->mappings();
$table->mapTo(exception: new OutOfBoundsException())->message; # The order does not exist.
```

### ExceptionMappingTable

The rules, in the order declared. The first rule that matches wins, so declare the specific ones first. A table never
changes. Each rule added gives a new one.

A rule opens with `when`, `whenAny`, or `whenSubclassOf`, and is closed by an
[ExceptionMappingRule](#exceptionmappingrule).

#### ExceptionMappingTable::create

Creates a table without rules.

```php
ExceptionMappingTable::create()->mapTo(exception: new DomainException()); # null
```

#### ExceptionMappingTable::when

Opens a rule for exactly the class given, not its subclasses. The name is compared as it is written, so an alias never
matches.

```php
$rule = ExceptionMappingTable::create()->when(exceptionClass: OutOfBoundsException::class);
$table = $rule->mapsTo(code: 'ORDER_NOT_FOUND', status: 404, message: 'The order does not exist.');
```

#### ExceptionMappingTable::whenAny

Opens a rule for exactly one of the classes of a list, compared as in
[ExceptionMappingTable::when](#exceptionmappingtablewhen).

```php
$rule = ExceptionMappingTable::create()->whenAny(exceptionClasses: [LengthException::class, RangeException::class]);
$table = $rule->mapsTo(code: 'INVALID_INPUT', status: 400, message: 'The request is invalid.');
```

#### ExceptionMappingTable::whenSubclassOf

Opens a rule for the class or interface given, and everything below it.

```php
$rule = ExceptionMappingTable::create()->whenSubclassOf(baseException: DomainException::class);
$table = $rule->mapsTo(code: 'ORDER_REFUSED', status: 422, message: 'The order was refused.');
```

#### ExceptionMappingTable::mergedWith

Returns a table with the rules of this one, followed by the rules of another. Use it to build one mapping from parts.

```php
$defaults = ExceptionMappingTable::create()->when(exceptionClass: LogicException::class);
$defaults = $defaults->mapsTo(code: 'FAILED', status: 500, message: 'The operation failed.');
$table = new OrderExceptionMapping()->mappings()->mergedWith(other: $defaults);
```

#### ExceptionMappingTable::mapTo

Returns the [MappedError](#mappederror) of an exception, or `null` when no rule matches. Use it to test a mapping
without the middleware.

```php
$table = new OrderExceptionMapping()->mappings();
$table->mapTo(exception: new DomainException())->code; # ORDER_REFUSED
$table->mapTo(exception: new LogicException());        # null
```

It lets through any `Throwable` that the closure of
[ExceptionMappingRule::resolvesWith](#exceptionmappingruleresolveswith) throws.

### ExceptionMappingRule

A rule that has its exceptions and not its answer yet. Each of its methods closes the rule and returns the
[ExceptionMappingTable](#exceptionmappingtable), where the next one can open. The constructor takes a table and an
[ExceptionMatcher](#exceptionmatcher), for a condition of your own.

#### ExceptionMappingRule::mapsTo

Closes the rule with a fixed answer. The `status` is a number or a case of `TinyBlocks\Http\Code`, and `headers` is
optional.

```php
$rule = ExceptionMappingTable::create()->when(exceptionClass: RuntimeException::class);
$table = $rule->mapsTo(code: 'BUSY', status: 503, message: 'Try again soon.', headers: ['Retry-After' => '30']);
```

The value of a header is a text, a `Stringable`, a backed enum, or a list of them. `Content-Length` and
`Content-Encoding` are not sent, because the middleware writes the body. A `405` without the `Allow` header gets it when
the exception has `getAllowedMethods()`, as the one of Slim does, with a rule or without one.

Raises `HttpStatusOutOfRange` when the status is not a known 4xx or 5xx.

Raises `HttpHeaderMalformed` when the name or the value of a header is not valid, or the header belongs to the
connection. Those are `Connection`, `Keep-Alive`, `Proxy-Connection`, `Transfer-Encoding`, `Upgrade`, and `TE` with a
value other than `trailers`.

Both are raised while the table is declared, so a wrong rule fails when the middleware is configured.

#### ExceptionMappingRule::resolvesWith

Closes the rule with a closure that receives the exception and returns a [MappedError](#mappederror). Use it when the
answer depends on the exception.

```php
$rule = ExceptionMappingTable::create()->when(exceptionClass: RuntimeException::class);
$table = $rule->resolvesWith(resolver: static fn(RuntimeException $exception): MappedError
    => new MappedError(code: 'GATEWAY_FAILED', status: 502, message: $exception->getMessage()));
```

A closure that throws the exception it received declines it, and the exception is handled as unmapped. The [FAQ](#faq)
says what the client receives when it throws another one.

### MappedError

The answer for an exception. The constructor takes the same arguments as
[ExceptionMappingRule::mapsTo](#exceptionmappingrulemapsto), and raises the same exceptions. In the closure of
[ExceptionMappingRule::resolvesWith](#exceptionmappingruleresolveswith) they are raised when the rule runs, so they
count as a rule that throws.

Its properties are `code`, `status` (an `int`), `message`, `headers`, and `details`.

```php
$error = new MappedError(code: 'GATEWAY_FAILED', status: 502, message: 'The gateway failed.');
$error->status; # 502
```

#### MappedError::withDetails

Returns a copy with entries for the body, next to the code and the message. Use it for what the client needs beyond
them, such as the fields that failed validation.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class UserIsInvalid extends DomainException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct(message: 'The user is not valid.');
    }
}

final readonly class UserExceptionMapping implements ExceptionMapping
{
    public function mappings(): ExceptionMappingTable
    {
        return ExceptionMappingTable::create()
            ->when(exceptionClass: UserIsInvalid::class)
            ->resolvesWith(resolver: static fn(UserIsInvalid $exception): MappedError => new MappedError(
                code: 'USER_IS_INVALID',
                status: 422,
                message: $exception->getMessage()
            )->withDetails(details: ['errors' => $exception->errors]));
    }
}

$exception = new UserIsInvalid(errors: ['email' => 'The address has no domain.']);
$error = new UserExceptionMapping()->mappings()->mapTo(exception: $exception);

$error->details; # ['errors' => ['email' => 'The address has no domain.']]
```

The body of the response is then:

```json
{"code":"USER_IS_INVALID","message":"The user is not valid.","errors":{"email":"The address has no domain."}}
```

A detail never replaces the code, the message, or the status of the body.

### ErrorPayload

What the closure of [ErrorMiddlewareBuilder::withMessage](#errormiddlewarebuilderwithmessage) receives. It describes the
answer before its message is final.

| Property    | Value                                                 |
|-------------|-------------------------------------------------------|
| `code`      | The error code of the response.                       |
| `status`    | The status of the response, a `TinyBlocks\Http\Code`. |
| `message`   | The message of the rule, or the generic one.          |
| `wasMapped` | Whether a rule matched the exception.                 |

### ErrorHandlingSettings

What is logged and shown, and the format of the body. It has three flags and a `format`, all of them readable as
properties.

| Flag                  | Effect                                                                                    |
|-----------------------|-------------------------------------------------------------------------------------------|
| `logErrors`           | Logs every handled error, when there is a logger.                                         |
| `logErrorDetails`     | Adds the file, line, and trace to the entry.                                              |
| `displayErrorDetails` | Adds `reason`, `exception`, `file`, `line`, `trace`, and `previous` to the generic `500`. |

**Keep `displayErrorDetails` off in production**, because it shows the inside of your application to the client.

Each handled error is one entry with the message `error`. Its level is `warning` when the status of the response is 4xx,
and `error` when it is 5xx. The priority of a report does not change the level. The context of the entry has these
fields:

| Field                   | Value                                                                                                          |
|-------------------------|----------------------------------------------------------------------------------------------------------------|
| `message`, `exception`  | The message and the class of the exception.                                                                    |
| `status`, `code`        | The status and the error code of the response.                                                                 |
| `method`, `path`        | The method and the path of the request, without the query.                                                     |
| `previous`              | The previous exceptions, the nearest first. Absent when there is none.                                         |
| `file`, `line`, `trace` | Where the exception was raised, with `logErrorDetails`.                                                        |
| `correlation_id`        | The identifier of the request, when `CorrelationIdMiddleware` runs before [ErrorMiddleware](#errormiddleware). |

Each previous exception has its own `message` and `exception`, and its `file` and `line` with `logErrorDetails`.

**The message of an exception is logged as it is**, so keep secrets out of it. A trace has the names of the functions
and never their arguments, in the log and in the response, whatever `zend.exception_ignore_args` says.

#### ErrorHandlingSettings::from

Creates the settings from the three flags, with the format `CODE_AND_MESSAGE`.

```php
$settings = ErrorHandlingSettings::from(logErrors: true, logErrorDetails: true, displayErrorDetails: false);
```

#### ErrorHandlingSettings::default

Creates the settings with every flag `false`.

```php
ErrorHandlingSettings::default()->logErrors; # false
```

#### ErrorHandlingSettings::withFormat

Returns a copy with another [ErrorFormat](#errorformat) for the body.

```php
$settings = ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::PROBLEM_DETAILS);
$builder = ErrorMiddleware::create()->withSettings(settings: $settings);
```

### ErrorFormat

The format of the body of every error, set with [ErrorHandlingSettings::withFormat](#errorhandlingsettingswithformat).

| Case               | Body                                                                                          |
|--------------------|-----------------------------------------------------------------------------------------------|
| `CODE_AND_MESSAGE` | `code` and `message`. It is the default.                                                      |
| `PROBLEM_DETAILS`  | The format of RFC 9457, answered as `application/problem+json`, with the message in `detail`. |

With `PROBLEM_DETAILS`, the order of the main example is answered with:

```json
{
    "code": "ORDER_NOT_FOUND",
    "status": 404,
    "detail": "The order does not exist.",
    "type": "about:blank",
    "title": "Not Found"
}
```

A rule sets its own `type` and `title` with [MappedError::withDetails](#mappederrorwithdetails).

### ErrorReporter

The interface you implement to forward the handled errors to one destination, such as an error tracker, a metrics
backend, or an audit trail. [SentryReporter](#sentryreporter) is one for Sentry.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\ReportingFilter;

final readonly class AuditReporter implements ErrorReporter
{
    public function __construct(private ReportingFilter $filter)
    {
    }

    public function report(ReportedError $error): void
    {
        if (!$this->filter->accepts(error: $error)) {
            return;
        }

        $template = '%s %s answered %d';
        error_log(sprintf($template, $error->method, $error->path, $error->status->value));
    }
}

$reporter = new AuditReporter(filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED);
$builder = ErrorMiddleware::create()->withReporter(reporter: $reporter);
```

#### ErrorReporter::report

Receives a [ReportedError](#reportederror) and forwards it. It may throw, and the response is not affected. It runs
after the entry is logged and before the response is sent, so a slow one delays it. When the destination is reached over
the network, wrap the reporter in a [DeferredErrorReporter](#deferrederrorreporter).

```php
$exception = new RuntimeException(message: 'The carrier did not answer.');
$error = new ReportedError('/orders/42', 'GET', Code::BAD_GATEWAY, ReportingPriority::HIGH, $exception);
new AuditReporter(filter: ReportingFilter::SERVER_ERRORS)->report(error: $error);
# GET /orders/42 answered 502
```

### ReportedError

What a reporter receives.

| Property         | Value                                                                                  |
|------------------|----------------------------------------------------------------------------------------|
| `exception`      | The exception.                                                                         |
| `status`         | The status of the response, a `TinyBlocks\Http\Code`.                                  |
| `mapped`         | The [MappedError](#mappederror) of the rule, or `null`.                                |
| `method`, `path` | The method and the path of the request, without the query.                             |
| `route`          | The pattern of the matched route, from [RouteMiddleware](#routemiddleware), or `null`. |
| `tags`           | The tags of the request, from [ReportingTags](#reportingtags).                         |
| `priority`       | The [ReportingPriority](#reportingpriority).                                           |
| `correlationId`  | The identifier of the request, or `null`.                                              |

The path has identifiers, so do not use it as the label of a metric. Use the route.

#### ReportedError::wasMapped

Tells whether a rule matched the exception.

```php
$exception = new RuntimeException(message: 'The carrier did not answer.');
$error = new ReportedError('/orders/42', 'GET', Code::INTERNAL_SERVER_ERROR, ReportingPriority::CRITICAL, $exception);
$error->wasMapped(); # false
```

### ReportingFilter

Decides which errors are worth reporting.

| Case                         | Accepts                                 |
|------------------------------|-----------------------------------------|
| `SERVER_ERRORS`              | Every 5xx.                              |
| `SERVER_ERRORS_AND_UNMAPPED` | Every 5xx and every unmapped exception. |
| `EVERY_ERROR`                | Everything.                             |

#### ReportingFilter::accepts

Tells whether an error passes the filter. [ErrorReporter](#errorreporter) has a reporter that calls it.

```php
$error = new ReportedError('/orderz', 'GET', Code::NOT_FOUND, ReportingPriority::MEDIUM, new RuntimeException());
ReportingFilter::SERVER_ERRORS->accepts(error: $error);              # false
ReportingFilter::SERVER_ERRORS_AND_UNMAPPED->accepts(error: $error); # true
```

### ReportingContext

The interface an exception implements to carry the tags of its own failure, such as the service that refused.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ReportingContext;

final class CarrierUnavailable extends RuntimeException implements ReportingContext
{
    public function reportingTags(): array
    {
        return ['service' => 'carrier'];
    }
}
```

#### ReportingContext::reportingTags

Returns the tags, each one a text under its name. They are not in `ReportedError::$tags`, so a reporter of yours reads
them from the exception. Trackers index each tag, so use stable names and values from a small set. In Sentry, four names
belong to [SentryReporter](#sentryreporter).

```php
new CarrierUnavailable()->reportingTags(); # ['service' => 'carrier']
```

### ReportingTags

The tags of the whole request, such as the customer it belongs to. The error middleware puts it on the request, and a
middleware or a handler that runs after it adds what it learns.

#### ReportingTags::from

Returns the tags of a request, or `null` when the error middleware is not in the pipeline, so the call below does
nothing there.

```php
ReportingTags::from(request: $request)?->add(key: 'organization_id', value: 'acme');
```

#### ReportingTags::pending

Creates an empty list of tags. Use it to test a class of yours without the middleware.

```php
$tagged = $request->withAttribute(ReportingTags::ATTRIBUTE_NAME, ReportingTags::pending());
ReportingTags::from(request: $tagged)->toArray(); # []
```

#### ReportingTags::add

Records a value under a name, and replaces the one it had. It changes the object, and returns nothing.

```php
$tags = ReportingTags::pending();
$tags->add(key: 'organization_id', value: 'acme');
$tags->toArray(); # ['organization_id' => 'acme']
```

#### ReportingTags::toArray

Returns the values under their names. A name that is a whole number, such as `404`, becomes an `int` key.

```php
$tags = ReportingTags::pending();
$tags->add(key: '404', value: 'order');
$tags->toArray(); # [404 => 'order']
```

### ReportingPriority

How much attention an error deserves.

| Case       | Default for                                          |
|------------|------------------------------------------------------|
| `CRITICAL` | A server error that no rule describes.               |
| `HIGH`     | A server error that a rule describes.                |
| `MEDIUM`   | A client error.                                      |
| `LOW`      | Nothing. Only you know which failure is known noise. |

[ErrorMiddlewareBuilder::withPriority](#errormiddlewarebuilderwithpriority) replaces the default. An exception that
implements [PrioritizedError](#prioritizederror) names its own, and wins over both.

#### ReportingPriority::from

Returns the default priority, from the [MappedError](#mappederror), or `null`, and the status.

```php
ReportingPriority::from(mapped: null, status: Code::INTERNAL_SERVER_ERROR); # ReportingPriority::CRITICAL
```

### PrioritizedError

The interface an exception implements to name its own [ReportingPriority](#reportingpriority).

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\PrioritizedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final class PaymentTimedOut extends RuntimeException implements PrioritizedError
{
    public function reportingPriority(): ReportingPriority
    {
        return ReportingPriority::CRITICAL;
    }
}
```

#### PrioritizedError::reportingPriority

Returns the priority of the failure.

```php
new PaymentTimedOut()->reportingPriority(); # ReportingPriority::CRITICAL
```

### RouteMiddleware

A PSR-15 middleware that reports the pattern of the matched route, such as `/orders/{id}`, which names the endpoint
instead of one request. It runs after the routing.

#### RouteMiddleware::resolvedBy

Creates the middleware from a closure that receives the request and returns the pattern, or `null` when no route
matched. The closure reads it from your framework, Slim in this example.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteContext;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorReporter;
use TinyBlocks\Http\ErrorHandler\ExceptionMapping;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\ReportedError;
use TinyBlocks\Http\ErrorHandler\RouteMiddleware;

$mapping = new class implements ExceptionMapping {
    public function mappings(): ExceptionMappingTable
    {
        return ExceptionMappingTable::create();
    }
};

$reporter = new class implements ErrorReporter {
    public ?string $route = null;

    public function report(ReportedError $error): void
    {
        $this->route = $error->route;
    }
};

$middleware = ErrorMiddleware::create()->withMapping(mapping: $mapping)->withReporter(reporter: $reporter)->build();

$application = AppFactory::create();
$application->get('/orders/{id}', static fn() => throw new RuntimeException(message: 'Failure.'));

# The last one added runs first: errors, then routing, then the name of the route.
$application->add(RouteMiddleware::resolvedBy(
    resolver: static fn(ServerRequestInterface $request): ?string
        => RouteContext::fromRequest($request)->getRoute()?->getPattern()
));
$application->addRoutingMiddleware();
$application->add($middleware);

$application->handle(new ServerRequest('GET', '/orders/42'));

$reporter->route; # /orders/{id}
```

### SentryReporter

An [ErrorReporter](#errorreporter) for Sentry, in `TinyBlocks\Http\ErrorHandler\Reporters`. It needs version 5 of the
SDK, which you install yourself:

```bash
composer require "sentry/sentry:^5.0"
```

Both ways to create it take a [ReportingFilter](#reportingfilter), which is `SERVER_ERRORS` when omitted. Sentry
receives:

| Sentry field     | Value                                                                        |
|------------------|------------------------------------------------------------------------------|
| `error_code`     | Tag. The code of the rule that matched, when one did.                        |
| `error_mapped`   | Tag. `true` or `false`.                                                      |
| `status_code`    | Tag. The status of the response.                                             |
| `correlation_id` | Tag. The identifier of the request, when there is one.                       |
| Your own tags    | The exception wins over the request, and both win over the tags of your SDK. |
| `http`           | Context. The method and the path of the request, without the query.          |
| Level            | `fatal`, `error`, `warning`, or `info`, from `CRITICAL` to `LOW`.            |
| Transaction      | The matched route, when it is known.                                         |

The first four tags belong to the library. When it sends one of them, a tag of yours with the same name is not sent. An
exception that your application already captured in the same request is not sent again, unless `default_integrations` is
off in the SDK options.

The arguments of the functions in a stack trace are never sent.

#### SentryReporter::initializedWith

Starts the SDK for the whole process, so what the SDK captures by itself, such as a fatal error, reaches the same
project.

```php
$reporter = SentryReporter::initializedWith(dsn: $dsn, release: 'orders@1.4.0', environment: 'production');
$builder = ErrorMiddleware::create()->withReporter(reporter: $reporter);
```

An empty or invalid DSN leaves the SDK disabled, and an empty release sends none, so the same wiring serves every
environment.

The body, the headers, the query, and the user of the request are not sent.

#### SentryReporter::from

Uses the client of an application that starts the SDK by itself, for example to set a sample rate. The client comes from
`Sentry\SentrySdk`.

```php
$reporter = SentryReporter::from(client: SentrySdk::getClient(), filter: ReportingFilter::EVERY_ERROR);
```

**The `data_collection` option of your SDK decides whether the body, the headers, the query, and the user of the request
are sent, and by default it collects most of them.**

### DeferredErrorReporter

An [ErrorReporter](#errorreporter), in `TinyBlocks\Http\ErrorHandler\Reporters`, that keeps the errors and gives them to
another reporter when the script ends, after PHP-FPM sent the response.

The worker stays busy until the last report ends. Without `fastcgi_finish_request` the client waits for it too.

#### DeferredErrorReporter::from

Creates it from the reporter that receives the errors later.

```php
$sentry = SentryReporter::initializedWith(dsn: $dsn, release: 'orders@1.4.0', environment: 'production');
$reporter = DeferredErrorReporter::from(reporter: $sentry);
$builder = ErrorMiddleware::create()->withReporter(reporter: $reporter);
```

#### DeferredErrorReporter::flush

Forwards the errors kept so far, and forgets them. It runs by itself when the script ends. **In a process that serves
many requests, call it after each response**, or the errors stay in memory.

```php
$reporter->flush();
```

Where `fastcgi_finish_request` exists it closes the response, so nothing written afterwards reaches the client.

### SilentErrorReporter

An [ErrorReporter](#errorreporter), in `TinyBlocks\Http\ErrorHandler\Reporters`, that reports nothing. Use it where
reporting is off, so the wiring stays the same in every environment.
[ErrorMiddlewareBuilder::withReporter](#errormiddlewarebuilderwithreporter) has an example.

### ExceptionMatcher

The interface you implement for a rule whose condition is not only the class of the exception. Give it to the
constructor of [ExceptionMappingRule](#exceptionmappingrule).

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ExceptionMappingRule;
use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\ExceptionMatcher;

final readonly class DuplicateKey implements ExceptionMatcher
{
    public function matches(Throwable $exception): bool
    {
        return $exception instanceof PDOException && $exception->getCode() === '23505';
    }
}

$rule = new ExceptionMappingRule(table: ExceptionMappingTable::create(), matcher: new DuplicateKey());
$table = $rule->mapsTo(code: 'ALREADY_EXISTS', status: 409, message: 'It already exists.');

$table->mapTo(exception: new PDOException(message: 'Connection lost.')); # null
```

#### ExceptionMatcher::matches

Returns `true` when the rule applies to the exception.

```php
new DuplicateKey()->matches(exception: new DomainException()); # false
```

## FAQ

### 01. What does the client receive when a rule of mine throws?

The client still gets an answer when your own code fails while an exception is handled.

| What throws                                                                                                                          | Answer                                                    |
|--------------------------------------------------------------------------------------------------------------------------------------|-----------------------------------------------------------|
| The closure of [ExceptionMappingRule::resolvesWith](#exceptionmappingruleresolveswith)                                               | The generic `500`.                                        |
| The closure of [ErrorMiddlewareBuilder::withMessage](#errormiddlewarebuilderwithmessage)                                             | The same response, with the message of the payload.       |
| The closure of [ErrorMiddlewareBuilder::withPriority](#errormiddlewarebuilderwithpriority), or [PrioritizedError](#prioritizederror) | The same response, with the default priority.             |
| A detail that cannot be encoded as JSON, such as `INF`                                                                               | The same response, without the details.                   |
| The logger or a reporter                                                                                                             | The same response. The failure goes to the PHP error log. |

Except in the last case, the original exception is logged and reported first, and then the failure, as an unmapped error
with status `500` and priority `CRITICAL`. With no logger and no reporter, neither of them leaves a trace.

## License

**Http Error Handler** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
