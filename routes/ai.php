<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateMcpMiddleware;
use App\Http\Middleware\EnsureMcpEnabledMiddleware;
use App\Http\Middleware\SetPermissionsTeamFromOrganisationMiddleware;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Servers\LocalBrainServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Qiick\McpOAuth\Http\Middleware\McpChallengeMiddleware;
use Qiick\McpOAuth\McpOAuthRoutes;
use Qiick\McpOAuth\McpOAuthSettingsRoutes;

Mcp::local('instituta-local', LocalBrainServer::class);

Mcp::web('/mcp', HttpBrainServer::class)
    ->withoutMiddleware(AddWwwAuthenticateHeader::class)
    ->middleware([
        EnsureMcpEnabledMiddleware::class,
        McpChallengeMiddleware::class,
        AuthenticateMcpMiddleware::class,
        SetPermissionsTeamFromOrganisationMiddleware::class,
        'throttle:instituta-api',
    ]);

McpOAuthRoutes::register();

Route::middleware(['web', 'auth', 'verified'])->group(McpOAuthSettingsRoutes::register(...));
