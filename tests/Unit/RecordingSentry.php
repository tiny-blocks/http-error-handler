<?php

declare(strict_types=1);

namespace Test\TinyBlocks\Http\ErrorHandler\Unit;

use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class RecordingSentry implements TransportInterface
{
    public ?Event $sent = null;

    private ClientInterface $client;

    public function __construct(bool $defaultIntegrations = false)
    {
        $this->client = ClientBuilder::create(options: ['default_integrations' => $defaultIntegrations])
            ->setTransport(transport: $this)
            ->getClient();
    }

    public function send(Event $event): Result
    {
        $this->sent = $event;

        return new Result(status: ResultStatus::success(), event: $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(status: ResultStatus::success());
    }

    public function client(): ClientInterface
    {
        return $this->client;
    }
}
