# Http Error Handler

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-error-handler/blob/main/LICENSE)

Documentation: [tiny-blocks.github.io/http-error-handler](https://tiny-blocks.github.io/http-error-handler/)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Registering](#registering)
        - [Pipeline order](#pipeline-order)
    + [Mapping](#mapping)
        - [when, whenAny, and whenSubclassOf](#when-whenany-and-whensubclassof)
        - [mapsTo](#mapsto)
        - [resolvesWith](#resolveswith)
        - [withDetails](#withdetails)
        - [mapTo](#mapto)
        - [mergedWith](#mergedwith)
    + [Configuring](#configuring)
        - [withMapping and withMappings](#withmapping-and-withmappings)
        - [withMessage](#withmessage)
        - [withLogger](#withlogger)
        - [withSettings](#withsettings)
        - [withReporter](#withreporter)
        - [withPriority](#withpriority)
        - [withFallbackOnUnmapped](#withfallbackonunmapped)
    + [Answering](#answering)
        - [withFormat](#withformat)
        - [Unmapped exceptions](#unmapped-exceptions)
        - [When a rule throws](#when-a-rule-throws)
    + [Logging](#logging)
        - [Levels](#levels)
        - [Fields](#fields)
        - [Sensitive data](#sensitive-data)
        - [Correlation identifier](#correlation-identifier)
    + [Reporting](#reporting)
        - [ErrorReporter](#errorreporter)
        - [DeferredErrorReporter](#deferrederrorreporter)
        - [ReportedError](#reportederror)
        - [ReportingFilter](#reportingfilter)
        - [ReportingContext](#reportingcontext)
        - [ReportingTags](#reportingtags)
        - [ReportingPriority](#reportingpriority)
        - [RouteMiddleware](#routemiddleware)
    + [Sentry](#sentry)
        - [initializedWith](#initializedwith)
        - [from](#from)
        - [What Sentry receives](#what-sentry-receives)
* [License](#license)
* [Contributing](#contributing)

## Overview

A PSR-15 middleware that catches the exceptions of an HTTP application and answers with a JSON error. You declare which
exception becomes which code, status, and message.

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

# Your framework supplies the handler. This one fails.
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw new OutOfBoundsException(message: 'No row for order 42.');
    }
};

$middleware = ErrorMiddleware::create()->withMapping(mapping: new OrderExceptionMapping())->build();

$response = $middleware->process(new ServerRequest('GET', '/orders/42'), $handler);

echo $response->getStatusCode(); # 404
echo $response->getBody();       # {"code":"ORDER_NOT_FOUND","message":"The order does not exist."}
```

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works. The short examples below use the
same imports, and the other classes they name are in the same namespace, `TinyBlocks\Http\ErrorHandler`.

### Registering

#### Pipeline order

The position of the middleware decides what it catches. In Slim, the last middleware added runs first:

```php
$application->add($errorMiddleware);
$application->add($logMiddleware);
$application->add($correlationIdMiddleware); # Runs first.
```

| Other middleware                                | Runs                                                        |
|-------------------------------------------------|-------------------------------------------------------------|
| `CorrelationIdMiddleware`                       | Before this one, so logs and reports have the identifier.   |
| One that logs requests, such as `LogMiddleware` | Before this one, so it logs the error response.             |
| The routing of the framework                    | After this one, so an unknown path is answered as an error. |
| [RouteMiddleware](#routemiddleware)             | After the routing, where the matched route is known.        |

`LogMiddleware` is in [tiny-blocks/http-logging](https://github.com/tiny-blocks/http-logging).

### Mapping

`ExceptionMappingTable` holds the rules, in the order declared. The first rule that matches wins, so declare the
specific ones first. The table is read once, when the middleware is configured.

#### when, whenAny, and whenSubclassOf

Open a rule by saying which exceptions it matches.

| Method                           | Matches                                                |
|----------------------------------|--------------------------------------------------------|
| `when(exceptionClass:)`          | Exactly the class given, not its subclasses.           |
| `whenAny(exceptionClasses:)`     | Exactly one of the classes of a list.                  |
| `whenSubclassOf(baseException:)` | The class or interface given, and everything below it. |

```php
$rule = ExceptionMappingTable::create()->whenAny(exceptionClasses: [LengthException::class, RangeException::class]);
$table = $rule->mapsTo(code: 'INVALID_INPUT', status: 400, message: 'The request is invalid.');
```

#### mapsTo

Closes a rule with a fixed answer. The `status` is a number or a case of `TinyBlocks\Http\Code`, and `headers` is
optional.

```php
$rule = ExceptionMappingTable::create()->when(exceptionClass: RuntimeException::class);
$table = $rule->mapsTo(code: 'BUSY', status: 503, message: 'Try again soon.', headers: ['Retry-After' => '30']);
```

Raises, in `TinyBlocks\Http\ErrorHandler\Exceptions`:

| Exception              | When                                                                                     |
|------------------------|------------------------------------------------------------------------------------------|
| `HttpStatusOutOfRange` | The status is not a known 4xx or 5xx.                                                    |
| `HttpHeaderMalformed`  | The name or the value of a header is not valid, or the header belongs to the connection. |

The headers of the connection are `Connection`, `Keep-Alive`, `Proxy-Connection`, `Transfer-Encoding`, `Upgrade`, and
`TE` with a value other than `trailers`. Both exceptions are raised while the table is declared, so a wrong rule fails
when the middleware is configured.

#### resolvesWith

Closes a rule with a closure that receives the exception and returns a `MappedError`. Use it when the answer depends on
the exception.

```php
$rule = ExceptionMappingTable::create()->when(exceptionClass: RuntimeException::class);
$table = $rule->resolvesWith(resolver: static fn(RuntimeException $exception): MappedError
    => new MappedError(code: 'GATEWAY_FAILED', status: 502, message: $exception->getMessage()));
```

`MappedError` takes the same arguments as [mapsTo](#mapsto), and raises the same exceptions. Here they are raised when
the rule runs, so they count as [a rule that throws](#when-a-rule-throws). A closure that throws the exception it
received declines it, and the exception is handled as unmapped.

#### withDetails

Adds entries to the body of a `MappedError`, next to the code and the message. Use it for what the client needs beyond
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

# new UserIsInvalid(errors: ['email' => 'The address has no domain.']) is answered with
# {"code":"USER_IS_INVALID","message":"The user is not valid.","errors":{"email":"The address has no domain."}}
```

A detail never replaces the code, the message, or the status of the body.

#### mapTo

Returns the `MappedError` of an exception, or `null` when no rule matches. Use it to test a mapping without the
middleware.

```php
$table = new OrderExceptionMapping()->mappings();
$table->mapTo(exception: new DomainException())->code; # ORDER_REFUSED
$table->mapTo(exception: new LogicException());        # null
```

#### mergedWith

Returns a table with the rules of this one, followed by the rules of another. Use it to build one mapping from parts.

```php
$defaults = ExceptionMappingTable::create()->when(exceptionClass: LogicException::class);
$defaults = $defaults->mapsTo(code: 'FAILED', status: 500, message: 'The operation failed.');
$table = new OrderExceptionMapping()->mappings()->mergedWith(other: $defaults);
```

### Configuring

`ErrorMiddleware::create()` returns the builder. Only a mapping is required. The builder never changes. Each method
returns a copy, so use what it returns. Several middlewares can start from the same builder.

#### withMapping and withMappings

Set the rules. When several modules own a mapping, pass them all to `withMappings`. They are evaluated in the order
given, as if they were one table.

```php
$mappings = [new OrderExceptionMapping(), new UserExceptionMapping()];
$middleware = ErrorMiddleware::create()->withMappings(...$mappings)->build();
```

`build()` raises `MappingNotConfigured` when there is no mapping.

#### withMessage

Changes the message that the client reads, for example to translate it. The closure receives an `ErrorPayload`, with
`code`, `status`, `message`, and `wasMapped`, and the request. Without it, the client reads the message of the rule.

```php
$messages = ['ORDER_NOT_FOUND' => 'O pedido não existe.'];
$translate = static fn(ErrorPayload $payload): string => $messages[$payload->code] ?? $payload->message;
$builder = ErrorMiddleware::create()->withMessage(resolver: $translate);
# The order of the main example is answered with {"code":"ORDER_NOT_FOUND","message":"O pedido não existe."}
```

#### withLogger

Sets the PSR-3 logger. **Nothing is logged until `logErrors` is on in [withSettings](#withsettings).**

```php
$builder = ErrorMiddleware::create()->withLogger(logger: $logger);
```

#### withSettings

Sets what is logged and shown. When it is omitted, every flag is `false`, as in `ErrorHandlingSettings::default()`.

| Flag                  | Effect                                                                                    |
|-----------------------|-------------------------------------------------------------------------------------------|
| `logErrors`           | Logs every handled error.                                                                 |
| `logErrorDetails`     | Adds the file, line, and trace to the entry.                                              |
| `displayErrorDetails` | Adds `reason`, `exception`, `file`, `line`, `trace`, and `previous` to the generic `500`. |

```php
$settings = ErrorHandlingSettings::from(logErrors: true, logErrorDetails: true, displayErrorDetails: false);
$builder = ErrorMiddleware::create()->withLogger(logger: $logger)->withSettings(settings: $settings);
```

**Keep `displayErrorDetails` off in production**, because it shows the inside of your application to the client.

#### withReporter

Adds an [ErrorReporter](#errorreporter). Call it once for each reporter.

```php
$builder = ErrorMiddleware::create()->withReporter(reporter: new SilentErrorReporter());
```

`SilentErrorReporter`, in `TinyBlocks\Http\ErrorHandler\Reporters`, reports nothing. Use it where reporting is off, so
the wiring stays the same in every environment.

#### withPriority

Replaces the rule that gives a [ReportingPriority](#reportingpriority) to each error. The closure receives the
`MappedError`, or `null`, and the status, a `TinyBlocks\Http\Code`.

```php
$priority = static fn(?MappedError $mapped, Code $status): ReportingPriority
    => $status === Code::NOT_FOUND ? ReportingPriority::LOW : ReportingPriority::from(mapped: $mapped, status: $status);
$builder = ErrorMiddleware::create()->withPriority(resolver: $priority);
```

#### withFallbackOnUnmapped

Pass `false` to rethrow the exceptions that no rule matches, so that an outer handler sees them. They are then neither
logged nor reported. When it is omitted, the middleware [answers them](#unmapped-exceptions).

```php
$builder = ErrorMiddleware::create()->withFallbackOnUnmapped(fallbackOnUnmapped: false);
```

### Answering

The client always receives JSON, whatever fails. It has a `code` and a `message` unless you choose another format.

#### withFormat

Changes the body to another format. `ErrorFormat::PROBLEM_DETAILS` answers every error as `application/problem+json`,
the format of RFC 9457, with the message in `detail`. A rule sets its own `type` and `title` with
[withDetails](#withdetails).

```php
$settings = ErrorHandlingSettings::default()->withFormat(format: ErrorFormat::PROBLEM_DETAILS);
$builder = ErrorMiddleware::create()->withSettings(settings: $settings);
# The order of the main example is answered with {"code":"ORDER_NOT_FOUND","status":404,
# "detail":"The order does not exist.","type":"about:blank","title":"Not Found"}
```

#### Unmapped exceptions

| Exception                      | Answer                                                                    |
|--------------------------------|---------------------------------------------------------------------------|
| Its code is a known 4xx        | That status, such as `404 {"code":"NOT_FOUND","message":"Not Found."}`    |
| Any other, a 5xx code included | `500 {"code":"INTERNAL_ERROR","message":"An unexpected error occurred."}` |

The first row covers the routing exceptions whose code is the status, as the ones of Slim, which need no rule. A
framework that keeps the status in `getStatusCode()` needs a rule for its base exception. A `405` has the `Allow` header
when the exception has `getAllowedMethods()`, as the one of Slim does. A rule that answers `405` without that header
gets it too.

**Map the exceptions of your HTTP client.** It may use the status of the other service as the code of its exception. A
`401` caused by an expired credential of yours would then tell your caller that they are not authenticated.

#### When a rule throws

The client still gets an answer when your own code fails while an exception is handled.

| What throws                                            | Answer                                                    |
|--------------------------------------------------------|-----------------------------------------------------------|
| The closure of `resolvesWith`                          | The generic `500`.                                        |
| The closure of `withMessage`                           | The same response, with the message of the payload.       |
| The closure of `withPriority`, or `PrioritizedError`   | The same response, with the default priority.             |
| A detail that cannot be encoded as JSON, such as `INF` | The same response, without the details.                   |
| The logger or a reporter                               | The same response. The failure goes to the PHP error log. |

Except in the last case, the original exception is logged and reported first, and then the failure, as an unmapped error
with status `500` and priority `CRITICAL`. With no logger and no reporter, neither of them leaves a trace.

### Logging

Each handled error is one entry with the message `error`. It requires [withLogger](#withlogger) and the `logErrors`
flag.

#### Levels

| Status of the response | Level     |
|------------------------|-----------|
| 4xx                    | `warning` |
| 5xx                    | `error`   |

The priority of a report does not change the level.

#### Fields

| Field                   | Value                                                                        |
|-------------------------|------------------------------------------------------------------------------|
| `message`, `exception`  | The message and the class of the exception.                                  |
| `status`, `code`        | The status and the error code of the response.                               |
| `method`, `path`        | The method and the path of the request, without the query.                   |
| `previous`              | The previous exceptions, the nearest first. Absent when there is none.       |
| `file`, `line`, `trace` | Where the exception was raised, with `logErrorDetails`.                      |
| `correlation_id`        | The [identifier of the request](#correlation-identifier), when there is one. |

Each previous exception has its own `message` and `exception`, and its `file` and `line` with `logErrorDetails`.

#### Sensitive data

**The message of an exception is logged as it is**, so keep secrets out of it. A trace has the names of the functions
and never their arguments, in the log and in the response, whatever `zend.exception_ignore_args` says.

#### Correlation identifier

Entries and reports have the identifier of the request when `CorrelationIdMiddleware` runs before this middleware. It
comes from [tiny-blocks/http-correlation-id](https://github.com/tiny-blocks/http-correlation-id), which is installed
with this library, and there is nothing else to configure.

### Reporting

A reporter forwards the handled errors to an error tracker, a metrics backend, or an audit trail.

#### ErrorReporter

Implement it to adapt one destination.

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

Reporters run before the response is sent, so a slow one delays it. When the destination is reached over the network,
wrap the reporter in a [DeferredErrorReporter](#deferrederrorreporter).

#### DeferredErrorReporter

`TinyBlocks\Http\ErrorHandler\Reporters\DeferredErrorReporter` keeps the errors, and gives them to another reporter when
the script ends, after PHP-FPM sent the response.

```php
$sentry = SentryReporter::initializedWith(dsn: $dsn, release: 'orders@1.4.0', environment: 'production');
$reporter = DeferredErrorReporter::from(reporter: $sentry);
$builder = ErrorMiddleware::create()->withReporter(reporter: $reporter);
```

The worker stays busy until the last report ends. Without `fastcgi_finish_request` the client waits for it too.
**In a process that serves many requests, call `$reporter->flush()` after each response**, or the errors stay in memory.

#### ReportedError

It is what a reporter receives.

| Property         | Value                                                                                  |
|------------------|----------------------------------------------------------------------------------------|
| `exception`      | The exception.                                                                         |
| `status`         | The status of the response, a `TinyBlocks\Http\Code`.                                  |
| `mapped`         | The `MappedError` of the rule, or `null`. `wasMapped()` tells which.                   |
| `method`, `path` | The method and the path of the request, without the query.                             |
| `route`          | The pattern of the matched route, from [RouteMiddleware](#routemiddleware), or `null`. |
| `tags`           | The tags of the request, from [ReportingTags](#reportingtags).                         |
| `priority`       | The [ReportingPriority](#reportingpriority).                                           |
| `correlationId`  | The identifier of the request, or `null`.                                              |

The path has identifiers, so do not use it as the label of a metric. Use the route.

#### ReportingFilter

Decides which errors are worth reporting. `accepts` answers for one error, as in the reporter above.

| Filter                       | Accepts                                 |
|------------------------------|-----------------------------------------|
| `SERVER_ERRORS`              | Every 5xx.                              |
| `SERVER_ERRORS_AND_UNMAPPED` | Every 5xx and every unmapped exception. |
| `EVERY_ERROR`                | Everything.                             |

#### ReportingContext

An exception implements it to carry the tags of its own failure, such as the service that refused.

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

They are not in `ReportedError::$tags`, so a reporter of yours reads them from the exception. Trackers index each tag,
so use stable names and values from a small set. In Sentry, [four names](#what-sentry-receives) belong to the library.

#### ReportingTags

A middleware or a handler that runs after this one adds the tags of the whole request, such as the customer it belongs
to.

```php
ReportingTags::from(request: $request)?->add(key: 'organization_id', value: 'acme');
```

`from` returns `null` when the error middleware is not in the pipeline, so the call does nothing there.

#### ReportingPriority

Tells how much attention an error deserves.

| Priority   | Default for                                          |
|------------|------------------------------------------------------|
| `CRITICAL` | A server error that no rule describes.               |
| `HIGH`     | A server error that a rule describes.                |
| `MEDIUM`   | A client error.                                      |
| `LOW`      | Nothing. Only you know which failure is known noise. |

[withPriority](#withpriority) replaces the default. An exception that implements `PrioritizedError` names its own, and
wins over both.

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

#### RouteMiddleware

Reports the pattern of the matched route, such as `/orders/{id}`, which names the endpoint instead of one request. The
closure reads it from your framework, Slim in this example, and returns `null` when no route matched.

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
    public function report(ReportedError $error): void
    {
        echo $error->route;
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

$application->handle(new ServerRequest('GET', '/orders/42')); # /orders/{id}
```

### Sentry

`TinyBlocks\Http\ErrorHandler\Reporters\SentryReporter` reports to Sentry. It needs version 5 of the SDK, which you
install yourself:

```bash
composer require "sentry/sentry:^5.0"
```

Both ways to create it take a [filter](#reportingfilter), which is `SERVER_ERRORS` when omitted.

#### initializedWith

Starts the SDK for the whole process, so what the SDK captures by itself, such as a fatal error, reaches the same
project.

```php
$reporter = SentryReporter::initializedWith(dsn: $dsn, release: 'orders@1.4.0', environment: 'production');
$builder = ErrorMiddleware::create()->withReporter(reporter: $reporter);
```

An empty or invalid DSN leaves the SDK disabled, and an empty release sends none, so the same wiring serves every
environment.

#### from

Uses the client of an application that starts the SDK by itself, for example to set a sample rate. The client comes from
`Sentry\SentrySdk`.

```php
$reporter = SentryReporter::from(client: SentrySdk::getClient(), filter: ReportingFilter::EVERY_ERROR);
```

#### What Sentry receives

| Sentry field     | Value                                                                                |
|------------------|--------------------------------------------------------------------------------------|
| `error_code`     | Tag. The code of the rule that matched, when one did.                                |
| `error_mapped`   | Tag. `true` or `false`.                                                              |
| `status_code`    | Tag. The status of the response.                                                     |
| `correlation_id` | Tag. The identifier of the request, when there is one.                               |
| Your own tags    | The exception wins over the request, and both win over the tags of your SDK.         |
| `http`           | Context. The method and the path of the request, without the query.                  |
| Level            | `fatal`, `error`, `warning`, or `info`, from `CRITICAL` to `LOW`.                    |
| Transaction      | The matched route, when it is known.                                                 |

The first four tags belong to the library. When it sends one of them, a tag of yours with the same name is not sent. An
exception that your application already captured in the same request is not sent again.

The arguments of the functions in a stack trace are never sent. With `initializedWith`, the body, the headers, the
query, and the user of the request are not sent either. **With `from`, the `data_collection` option of your SDK decides
that, and by default it collects most of them.**

## License

**Http Error Handler** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
