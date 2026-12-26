<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final readonly class CallbackHandler implements RequestHandlerInterface
{
    public function fail(string $reason): ResponseInterface
    {
        throw new RuntimeException($reason);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return array_map($this->fail(...), ['The callback failed.'])[0];
    }
}
