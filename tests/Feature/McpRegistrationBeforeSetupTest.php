<?php

declare(strict_types=1);

use App\Models\User;

it('opens client registration only once the first owner exists', function (): void {
    $register = fn () => $this->postJson('/oauth/register', [
        'client_name' => 'Unknown client',
        'redirect_uris' => ['http://127.0.0.1:9999/callback'],
        'token_endpoint_auth_method' => 'none',
    ]);

    $register()->assertNotFound();
    $this->assertDatabaseCount('oauth_clients', 0);

    User::factory()->create();
    $register()->assertCreated();
});
