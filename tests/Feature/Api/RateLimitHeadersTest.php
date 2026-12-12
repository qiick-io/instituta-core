<?php

declare(strict_types=1);

it('sends the IETF RateLimit fields on keyless API traffic, next to the deprecated X-RateLimit ones', function (): void {
    $this->freezeSecond();
    config(['instituta.mcp.rate_limit_per_minute' => 5]);

    $this->getJson('/api/v1/openapi.json')
        ->assertOk()
        ->assertHeader('RateLimit-Policy', '"instituta-api";q=5;w=60')
        ->assertHeader('RateLimit', '"instituta-api";a=4;w=60')
        ->assertHeader('X-RateLimit-Remaining', '4');
});

it('answers the keyless 429 with Retry-After and an exhausted RateLimit', function (): void {
    $this->freezeSecond();
    config(['instituta.mcp.rate_limit_per_minute' => 1]);

    $this->getJson('/api/v1/openapi.json')->assertOk();
    $this->getJson('/api/v1/openapi.json')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit', '"instituta-api";a=0;w=60');
});

it('exposes the RateLimit fields to browsers through CORS', function (): void {
    expect(config('cors.exposed_headers'))->toContain('RateLimit', 'RateLimit-Policy');
});
