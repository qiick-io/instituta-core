<?php

declare(strict_types=1);

namespace App\Data;

/** What a browser hands over when its owner allows notifications. */
final readonly class WebPushSubscriptionData
{
    public function __construct(
        #[\SensitiveParameter] public string $endpoint,
        #[\SensitiveParameter] public string $p256dh,
        #[\SensitiveParameter] public string $auth,
        public string $label,
    ) {}
}
