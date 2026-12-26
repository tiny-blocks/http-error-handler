<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

final readonly class ThrowingHandler implements RequestHandlerInterface
{
    public function __construct(private Throwable $exception)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        throw $this->exception;
    }
}
