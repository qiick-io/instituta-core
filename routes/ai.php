<?php

declare(strict_types=1);

use App\Http\Controllers\PreviewMcpOAuthConsentController;
use App\Http\Middleware\AuthenticateMcpMiddleware;
use App\Http\Middleware\EnsureMcpEnabledMiddleware;
use App\Http\Middleware\LimitMcpDatabaseWorkMiddleware;
use App\Http\Middleware\SetPermissionsTeamFromOrganisationMiddleware;
use App\Mcp\Servers\HttpBrainServer;
use App\Mcp\Servers\LocalBrainServer;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Qiick\McpOAuth\Http\Middleware\McpChallengeMiddleware;
use Qiick\McpOAuth\McpOAuthRoutes;

Mcp::local('instituta-local', LocalBrainServer::class);

Mcp::web('/mcp', HttpBrainServer::class)
    ->withoutMiddleware(AddWwwAuthenticateHeader::class)
    ->middleware([
        EnsureMcpEnabledMiddleware::class,
        LimitMcpDatabaseWorkMiddleware::class,
        McpChallengeMiddleware::class,
        AuthenticateMcpMiddleware::class,
        SetPermissionsTeamFromOrganisationMiddleware::class,
        'throttle:instituta-api',
    ])
    ->name('mcp.server');

McpOAuthRoutes::register(PreviewMcpOAuthConsentController::class);
