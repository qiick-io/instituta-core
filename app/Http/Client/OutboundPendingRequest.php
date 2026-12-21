<?php

declare(strict_types=1);

namespace App\Http\Client;

use App\Http\Middleware\PinOutboundHttpMiddleware;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;

/**
 * Enforce the egress policy before Guzzle reads a caller's redirect options.
 */
final class OutboundPendingRequest extends PendingRequest
{
    /** @return HandlerStack<callable(RequestInterface, array<array-key, mixed>): PromiseInterface> */
    public function buildHandlerStack(): HandlerStack
    {
        $stack = parent::buildHandlerStack();
        $stack->before('allow_redirects', new PinOutboundHttpMiddleware);

        return $stack;
    }
}
