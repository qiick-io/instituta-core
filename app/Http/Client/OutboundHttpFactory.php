<?php

declare(strict_types=1);

namespace App\Http\Client;

use Illuminate\Http\Client\Factory;

/**
 * Keep Laravel's HTTP fakes and defaults while using the guarded handler order.
 */
final class OutboundHttpFactory extends Factory
{
    protected function newPendingRequest(): OutboundPendingRequest
    {
        return (new OutboundPendingRequest($this, $this->globalMiddleware))->withOptions(value($this->globalOptions));
    }
}
