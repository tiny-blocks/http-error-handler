<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\ServerRequest;
use Test\TinyBlocks\Http\ErrorHandler\Unit\ThrowingHandler;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnmappedExceptions;
use Test\TinyBlocks\Http\ErrorHandler\Unit\UnreachableReporter;
use TinyBlocks\Http\ErrorHandler\ErrorMiddleware;

require sprintf('%s/vendor/autoload.php', dirname(__DIR__, 3));

$response = ErrorMiddleware::create()
    ->withMapping(mapping: new UnmappedExceptions())
    ->withReporter(reporter: new UnreachableReporter())
    ->build()
    ->process(new ServerRequest('GET', '/v1/orders'), new ThrowingHandler(exception: new RuntimeException('Down.')));

echo $response->getStatusCode();
