<?php

declare(strict_types=1);

namespace TinyBlocks\Http\ErrorHandler\Internal\Response;

use Psr\Http\Message\ResponseInterface;
use Throwable;
use TinyBlocks\Http\Code;

final readonly class AllowedMethods
{
    private const string HEADER = 'Allow';

    private function __construct(private Throwable $exception)
    {
    }

    public static function offeredBy(Throwable $exception): AllowedMethods
    {
        return new AllowedMethods(exception: $exception);
    }

    public function applyTo(ResponseInterface $response): ResponseInterface
    {
        $offer = [$this->exception, 'getAllowedMethods'];
        $isMissing = $response->getStatusCode() === Code::METHOD_NOT_ALLOWED->value
            && !$response->hasHeader(self::HEADER);
        $offered = $isMissing && is_callable($offer) ? $offer() : [];
        $methods = is_array($offered) ? array_filter($offered, is_string(...)) : [];

        return $methods === [] ? $response : $response->withHeader(self::HEADER, implode(', ', $methods));
    }
}
