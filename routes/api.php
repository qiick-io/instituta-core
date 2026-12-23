<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SourceWebhookController;
use App\Http\Controllers\Api\V1\BrainHealthController;
use App\Http\Controllers\Api\V1\ChangesController;
use App\Http\Controllers\Api\V1\ContextController;
use App\Http\Controllers\Api\V1\GapReportController;
use App\Http\Controllers\Api\V1\ItemController;
use App\Http\Controllers\Api\V1\ItemNeighboursController;
use App\Http\Controllers\Api\V1\ItemOutlineController;
use App\Http\Controllers\Api\V1\ItemSectionController;
use App\Http\Controllers\Api\V1\ItemTableController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\ProductResolveController;
use App\Http\Controllers\Api\V1\ProposalController;
use App\Http\Controllers\Api\V1\ScopeController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\SectionBatchController;
use App\Http\Controllers\Api\V1\SimilarSearchController;
use App\Http\Middleware\AuthenticateApiKeyMiddleware;
use App\Http\Middleware\RequireBrainWriteMiddleware;
use App\Http\Middleware\SetPermissionsTeamFromOrganisationMiddleware;
use Illuminate\Support\Facades\Route;
use Qiick\HttpBasics\Http\ThrottleRequestsWithRateLimitHeadersMiddleware;

Route::prefix('v1')
    ->middleware([ThrottleRequestsWithRateLimitHeadersMiddleware::using('instituta-api')])
    ->group(function (): void {
        Route::get('openapi.json', OpenApiController::class)->name('api.v1.openapi');
    });

Route::prefix('v1')
    ->middleware([
        AuthenticateApiKeyMiddleware::class,
        SetPermissionsTeamFromOrganisationMiddleware::class,
        // Keyed requests are limited per key in AuthenticateApiKeyMiddleware; this limiter covers keyless traffic.
        ThrottleRequestsWithRateLimitHeadersMiddleware::using('instituta-api'),
    ])
    ->group(function (): void {
        Route::get('scopes', ScopeController::class)->name('api.v1.scopes.index');
        Route::get('items', [ItemController::class, 'index'])->name('api.v1.items.index');
        Route::get('items/{id}/outline', ItemOutlineController::class)->name('api.v1.items.outline');
        Route::get('items/{id}/sections/{anchor}', ItemSectionController::class)->name('api.v1.items.sections.show');
        Route::get('items/{id}/tables/{key}', ItemTableController::class)->name('api.v1.items.tables.show');
        Route::post('sections', SectionBatchController::class)->name('api.v1.sections.batch');
        Route::get('items/{id}/neighbours', ItemNeighboursController::class)->name('api.v1.items.neighbours');
        Route::get('items/{id}', [ItemController::class, 'show'])->name('api.v1.items.show');
        Route::get('context', ContextController::class)->name('api.v1.context');
        Route::get('changes', ChangesController::class)->name('api.v1.changes');
        Route::post('gaps', GapReportController::class)->name('api.v1.gaps.store');
        Route::get('health/brain', BrainHealthController::class)->name('api.v1.health.brain');
        Route::get('search', SearchController::class)->name('api.v1.search');
        Route::get('similar', SimilarSearchController::class)->name('api.v1.similar');
        Route::get('products/{id}/resolved', ProductResolveController::class)->whereUuid('id')->name('api.v1.products.resolved');

        Route::middleware([RequireBrainWriteMiddleware::class])->group(function (): void {
            Route::get('proposals', [ProposalController::class, 'index'])->name('api.v1.proposals.index');
            Route::post('proposals', [ProposalController::class, 'store'])->name('api.v1.proposals.store');
            Route::patch('proposals/{id}', [ProposalController::class, 'update'])->name('api.v1.proposals.update');
        });
    });

// Push webhooks: signed per source, no API key (#199).
Route::post('webhooks/sources/{source}', SourceWebhookController::class)
    ->whereUuid('source')
    ->middleware('throttle:60,1')
    ->name('webhooks.sources');
