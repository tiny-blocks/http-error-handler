# Http Error Handler

[![License](https://img.shields.io/badge/license-MIT-green)](https://github.com/tiny-blocks/http-error-handler/blob/main/LICENSE)

* [Overview](#overview)
* [Installation](#installation)
* [How to use](#how-to-use)
    + [Mapping exceptions](#mapping-exceptions)
    + [Building the response from the exception](#building-the-response-from-the-exception)
    + [Unmapped exceptions](#unmapped-exceptions)
    + [Rewriting the message](#rewriting-the-message)
    + [Logging errors](#logging-errors)
    + [Reporting errors](#reporting-errors)
        - [Tags](#tags)
        - [Priority](#priority)
    + [Reporting to Sentry](#reporting-to-sentry)
    + [Naming the matched route](#naming-the-matched-route)
    + [When a rule throws](#when-a-rule-throws)
    + [Configuration errors](#configuration-errors)
* [License](#license)
* [Contributing](#contributing)

## Overview

A PSR-15 middleware that catches the exceptions of an HTTP application and answers with a JSON error. You declare which
exception becomes which code, status, and message, and the middleware logs and reports it.

It works with any PSR-15 framework. Log entries and reports carry the correlation identifier of the request when
[tiny-blocks/http-correlation-id](https://github.com/tiny-blocks/http-correlation-id) is registered above it.

## Installation

```bash
composer require tiny-blocks/http-error-handler
```

## How to use

The examples use the messages of `guzzlehttp/psr7`. Any PSR-7 implementation works.

### Mapping exceptions

Implement `ExceptionMapping` with your rules, and register the middleware outside the router, so it also catches the
exceptions of the routing.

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

$middleware = ErrorMiddleware::create()
    ->withMapping(mapping: new OrderExceptionMapping())
    ->build();

$response = $middleware->process(new ServerRequest('GET', '/orders/42'), $handler);

$response->getStatusCode(); # 404
echo $response->getBody();  # {"code":"ORDER_NOT_FOUND","message":"The order does not exist."}
```

The rules are evaluated in the order declared, and the first match wins.

| Method           | Matches                                      |
|------------------|----------------------------------------------|
| `when`           | Exactly the class given, not its subclasses. |
| `whenAny`        | Exactly one of the classes in a list.        |
| `whenSubclassOf` | The class given and every subclass.          |
| `mapsTo`         | Closes the rule with a fixed answer.         |
| `resolvesWith`   | Closes the rule with a closure.              |

`mapsTo` also takes `headers`, such as `['Retry-After' => '30']`. When several modules own a mapping, pass them to
`withMappings`, which evaluates them in the order given.

### Building the response from the exception

`resolvesWith` receives the exception and returns a `MappedError`. `withDetails` adds entries to the body, next to the
code and the message.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ExceptionMappingTable;
use TinyBlocks\Http\ErrorHandler\MappedError;

final class UserIsInvalid extends DomainException
{
    public function __construct(public readonly array $errors)
    {
        parent::__construct(message: 'The user is not valid.');
    }
}

# Return this table from the mappings() method of your ExceptionMapping.
$table = ExceptionMappingTable::create()
    ->when(exceptionClass: UserIsInvalid::class)
    ->resolvesWith(
        resolver: static fn(UserIsInvalid $exception): MappedError => new MappedError(
            code: 'USER_IS_INVALID',
            status: 422,
            message: $exception->getMessage()
        )->withDetails(details: ['errors' => $exception->errors])
    );

# new UserIsInvalid(errors: ['email' => 'The address has no domain.']) is answered with
# {"code":"USER_IS_INVALID","message":"The user is not valid.","errors":{"email":"The address has no domain."}}
```

A detail named `code` or `message` is not written. `ExceptionMappingTable::mapTo` returns the `MappedError` of an
exception, or `null`, which is useful to test a mapping.

### Unmapped exceptions

| Exception                      | Answer                                                                    |
|--------------------------------|---------------------------------------------------------------------------|
| Its code is a known 4xx status | That status, such as `404 {"code":"NOT_FOUND","message":"Not Found."}`    |
| Any other                      | `500 {"code":"INTERNAL_ERROR","message":"An unexpected error occurred."}` |

The first row covers the routing exceptions of a framework. A `405` carries the `Allow` header when the exception has
`getAllowedMethods()`, as the one of Slim does.

An HTTP client may use the status of the upstream as the code of its exception. Map these exceptions, otherwise an
expired credential of yours tells your caller that they are not authenticated.

To rethrow unmapped exceptions to an outer handler, call `withFallbackOnUnmapped(fallbackOnUnmapped: false)` on the
builder. They are then neither logged nor reported.

### Rewriting the message

`withMessage` settles the message the client reads, for example to translate it. The closure receives an `ErrorPayload`
with `code`, `status`, `message`, and `wasMapped`, and the request.

```php
<?php

declare(strict_types=1);

use Psr\Http\Message\ServerRequestInterface;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\ErrorPayload;

$messages = ['ORDER_NOT_FOUND' => 'O pedido não existe.'];

$builder = ErrorMiddleware::create()
    ->withMessage(resolver: static fn(ErrorPayload $payload, ServerRequestInterface $request): string
        => $messages[$payload->code] ?? $payload->message);
```

### Logging errors

Nothing is logged by default. Set a PSR-3 logger and turn `logErrors` on. A 4xx answer is logged as `warning` and a
5xx as `error`.

```php
<?php

declare(strict_types=1);

use Psr\Log\NullLogger;
use TinyBlocks\Http\ErrorHandler\ErrorHandlingSettings;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;

# Replace NullLogger with the logger of your application.
$builder = ErrorMiddleware::create()
    ->withLogger(logger: new NullLogger())
    ->withSettings(settings: ErrorHandlingSettings::from(
        logErrors: true,
        logErrorDetails: true,
        displayErrorDetails: false
    ));
```

`displayErrorDetails` adds the class, file, line, and trace to the generic `500`. Keep it off in production. Every flag
is `false` in `ErrorHandlingSettings::default()`.

| Context key             | Value                                                     |
|-------------------------|-----------------------------------------------------------|
| `message`, `exception`  | Message and class of the exception.                       |
| `status`, `code`        | Status and error code of the response.                    |
| `method`, `path`        | Method and path of the request, without the query string. |
| `previous`              | Previous exceptions, when there are any.                  |
| `file`, `line`, `trace` | Where it was raised, with `logErrorDetails`.              |
| `correlation_id`        | Identifier of the request, when it carries one.           |

A trace never has the arguments of the functions, in the log or in the response. The message of an exception is logged
as it is, so keep secrets out of it.

### Reporting errors

An `ErrorReporter` forwards handled errors to an error tracker, a metrics backend, or an audit trail. Call
`withReporter` once per reporter.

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

$builder = ErrorMiddleware::create()
    ->withReporter(reporter: new AuditReporter(filter: ReportingFilter::SERVER_ERRORS_AND_UNMAPPED));
```

A `ReportedError` has `exception`, `status`, `method`, `path`, `route`, `priority`, `tags`, `mapped` (the `MappedError`
or `null`), and `correlationId`. `wasMapped()` tells whether a rule matched.

| Filter                       | Accepts                                 |
|------------------------------|-----------------------------------------|
| `SERVER_ERRORS`              | Every 5xx.                              |
| `SERVER_ERRORS_AND_UNMAPPED` | Every 5xx and every unmapped exception. |
| `EVERY_ERROR`                | Everything.                             |

Reporters run before the response is sent, so a slow one delays it. An exception they throw is discarded.
`SilentErrorReporter` reports nothing, for an environment where reporting is off.

#### Tags

An exception that implements `ReportingContext` carries the tags of its failure. A middleware or a handler below the
error middleware adds the tags of the request through `ReportingTags`.

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use TinyBlocks\Http\ErrorHandler\ReportingContext;
use TinyBlocks\Http\ErrorHandler\ReportingTags;

final class CarrierUnavailable extends RuntimeException implements ReportingContext
{
    public function reportingTags(): array
    {
        return ['service' => 'carrier'];
    }
}

# The request your middleware or handler receives.
$request = new ServerRequest('GET', '/orders/42');

# from() returns null when no error middleware is above, so the call does nothing there.
ReportingTags::from(request: $request)?->add(key: 'organization_id', value: 'acme');
```

`ReportedError::$tags` has the tags of the request. A reporter of yours reads the ones of the exception from
`reportingTags()`. `SentryReporter` sends both, and the exception wins over a request tag of the same name.

#### Priority

Each error has a `ReportingPriority`.

| Priority   | Default for                                          |
|------------|------------------------------------------------------|
| `CRITICAL` | A server error that no rule describes.               |
| `HIGH`     | A server error that a rule describes.                |
| `MEDIUM`   | A client error.                                      |
| `LOW`      | Nothing. Only you know which failure is known noise. |

An exception that implements `PrioritizedError` names its own. `withPriority` replaces the default for all the others.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\Code;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\MappedError;
use TinyBlocks\Http\ErrorHandler\PrioritizedError;
use TinyBlocks\Http\ErrorHandler\ReportingPriority;

final class PaymentTimedOut extends RuntimeException implements PrioritizedError
{
    public function reportingPriority(): ReportingPriority
    {
        return ReportingPriority::CRITICAL;
    }
}

$builder = ErrorMiddleware::create()
    ->withPriority(resolver: static fn(?MappedError $mapped, Code $status): ReportingPriority
        => $status === Code::NOT_FOUND
            ? ReportingPriority::LOW
            : ReportingPriority::from(mapped: $mapped, status: $status));
```

### Reporting to Sentry

`SentryReporter` needs the SDK, which you install yourself.

```bash
composer require sentry/sentry
```

`initializedWith` starts the SDK and binds it as the current hub, so fatal errors reach the same project. An empty DSN
leaves it disabled.

```php
<?php

declare(strict_types=1);

use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;
use TinyBlocks\Http\ErrorHandler\Reporters\SentryReporter;

$builder = ErrorMiddleware::create()
    ->withReporter(reporter: SentryReporter::initializedWith(
        dsn: '',
        release: 'orders@1.4.0',
        environment: 'production'
    ));
```

When the application already starts the SDK, pass its hub.

```php
SentryReporter::from(hub: SentrySdk::getCurrentHub(), filter: ReportingFilter::EVERY_ERROR);
```

Both take a `filter`, `SERVER_ERRORS` by default. The arguments of the functions in a stack trace are never sent. With
`initializedWith`, the body, the headers, the query string, and the user of the request are not sent either. With
`from`, your hub decides that.

| Sentry field     | Value                                                              |
|------------------|--------------------------------------------------------------------|
| `error_code`     | Tag. Code of the rule that matched, when one did.                  |
| `error_mapped`   | Tag. `true` or `false`.                                            |
| `status_code`    | Tag. Status of the response.                                       |
| `correlation_id` | Tag. Identifier of the request, when it carries one.               |
| `http`           | Context. Method and path of the request, without the query string. |
| Level            | `fatal`, `error`, `warning`, or `info`, from `CRITICAL` to `LOW`.  |
| Transaction      | The [matched route](#naming-the-matched-route), when it is known.  |

### Naming the matched route

A path has identifiers, so it names one request. Register `RouteMiddleware` inside the router to report the pattern
instead, which is safe to index. The closure reads it from your framework, Slim in this example.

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

$application = AppFactory::create();
$application->get('/orders/{id}', static fn() => throw new RuntimeException(message: 'Failure.'));

# In Slim the last middleware added is the outermost, so keep this order.
$application->add(RouteMiddleware::resolvedBy(
    resolver: static fn(ServerRequestInterface $request): ?string
        => RouteContext::fromRequest($request)->getRoute()?->getPattern()
));
$application->addRoutingMiddleware();
$application->add(ErrorMiddleware::create()->withMapping(mapping: $mapping)->withReporter(reporter: $reporter)->build());

$application->handle(new ServerRequest('GET', '/orders/42')); # /orders/{id}
```

### When a rule throws

The client still gets an answer when your own code fails while an exception is handled.

| What throws                                          | Answer                                              |
|------------------------------------------------------|-----------------------------------------------------|
| The closure of `resolvesWith`                        | The generic `500`.                                  |
| The closure of `withMessage`                         | The same response, with the message of the payload. |
| The closure of `withPriority`, or `PrioritizedError` | The same response, with the default priority.       |
| A detail that cannot be encoded as JSON              | The same response, without the details.             |
| The logger or a reporter                             | The same response, and the failure is discarded.    |

Except in the last case, both the original exception and the new failure are logged and reported. A closure of
`resolvesWith` that rethrows the exception it received declines it, and the exception is handled as unmapped.

### Configuration errors

| Exception              | Raised when                                                             |
|------------------------|-------------------------------------------------------------------------|
| `MappingNotConfigured` | `build()` is called without a mapping.                                  |
| `HttpStatusOutOfRange` | A `MappedError` has a status that is not a known 4xx or 5xx.            |
| `HttpHeaderMalformed`  | A header of a `MappedError` is malformed or specific to the connection. |

A rule closed with `mapsTo` raises the last two when the middleware is configured, and one closed with `resolvesWith`
only when the exception happens, where it counts as [a rule that throws](#when-a-rule-throws).

## License

**Http Error Handler** is licensed under [MIT](LICENSE).

## Contributing

Please follow the [contributing guidelines](https://github.com/tiny-blocks/.github/blob/main/CONTRIBUTING.md) to
contribute to the project.
