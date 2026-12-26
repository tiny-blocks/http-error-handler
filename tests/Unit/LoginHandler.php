<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

final readonly class LoginHandler implements RequestHandlerInterface
{
    public function __construct(private string $password)
    {
    }

    public function login(string $password): ResponseInterface
    {
        throw new RuntimeException('The login failed.', strlen($password));
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return array_map($this->login(...), [$this->password])[0];
        } catch (Throwable $exception) {
            return $this->refuse(password: $this->password, exception: $exception);
        }
    }

    public function refuse(string $password, Throwable $exception): ResponseInterface
    {
        throw new LoginRefused(message: 'The session was not opened.', code: strlen($password), previous: $exception);
    }
}
