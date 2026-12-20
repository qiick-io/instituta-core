<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

it('names the MCP endpoint, the REST API and the health probe so request metrics can group them', function (): void {
    $unnamed = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => $route->getName() === null
            && (str_starts_with($route->uri(), 'api/') || $route->uri() === 'up' || ($route->uri() === 'mcp' && in_array('POST', $route->methods(), true))))
        ->map(fn (RoutingRoute $route): string => implode('|', $route->methods()).' '.$route->uri())
        ->values()->all();

    expect($unnamed)->toBe([])
        ->and(route('mcp.server', absolute: false))->toBe('/mcp')
        ->and(route('health.up', absolute: false))->toBe('/up');
});
