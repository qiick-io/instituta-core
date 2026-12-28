<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Ai\AiChatController;
use App\Http\Controllers\Ai\AiConversationController;
use App\Http\Controllers\Ai\AiDraftController;
use App\Http\Controllers\Ai\AiPageController;
use App\Http\Controllers\Ai\AiStatusController;
use App\Http\Controllers\Ai\ProposalExplanationController;
use App\Http\Controllers\Auth\AcceptInvitationController;
use App\Http\Controllers\Auth\SetupController;
use App\Http\Controllers\Brain\BrainAreasController;
use App\Http\Controllers\Brain\BrainAssetController;
use App\Http\Controllers\Brain\ClientCompanyFormController;
use App\Http\Controllers\Brain\ClientEraseController;
use App\Http\Controllers\Brain\ClientExportController;
use App\Http\Controllers\Brain\ClientLogoController;
use App\Http\Controllers\Brain\ClientProductFormController;
use App\Http\Controllers\Brain\ClientProductsController;
use App\Http\Controllers\Brain\ClientsController;
use App\Http\Controllers\Brain\DocumentUploadController;
use App\Http\Controllers\Brain\EndAgentLessonController;
use App\Http\Controllers\Brain\ExplorerController;
use App\Http\Controllers\Brain\GapsController;
use App\Http\Controllers\Brain\GraphController;
use App\Http\Controllers\Brain\GraphPreviewController;
use App\Http\Controllers\Brain\LegacyBrainRedirectController;
use App\Http\Controllers\Brain\MarkdownPreviewController;
use App\Http\Controllers\Brain\MoveSourceController;
use App\Http\Controllers\Brain\NativePublishingAreasController;
use App\Http\Controllers\Brain\NativePublishingRuleController;
use App\Http\Controllers\Brain\NativeSourcePolicyController;
use App\Http\Controllers\Brain\OnboardSourceController;
use App\Http\Controllers\Brain\ProposalsController;
use App\Http\Controllers\Brain\ReconnectSourceController;
use App\Http\Controllers\Brain\ResolvedActionCheckController;
use App\Http\Controllers\Brain\ResolvedController;
use App\Http\Controllers\Brain\ReviewDecisionsController;
use App\Http\Controllers\Brain\ScopeSwitcherController;
use App\Http\Controllers\Brain\SessionReplayController;
use App\Http\Controllers\Brain\SourceAccessController;
use App\Http\Controllers\Brain\SourceItemsController;
use App\Http\Controllers\Brain\SourcePersonalDataController;
use App\Http\Controllers\Brain\SourcesController;
use App\Http\Controllers\Brain\SourceSyncController;
use App\Http\Controllers\Brain\SourceTrustController;
use App\Http\Controllers\Brain\TablesController;
use App\Http\Controllers\Brain\UpdateAgentLessonSuspensionController;
use App\Http\Controllers\BrainValueController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Settings\ApiKeyScopeOptionsController;
use App\Http\Controllers\Settings\GitCredentialsController;
use App\Http\Controllers\Settings\KeysController;
use App\Http\Controllers\Settings\PreviewApiKeyAccessController;
use App\Http\Controllers\WebAppManifestController;
use App\Http\Middleware\EnsureAiAssistantEnabledMiddleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
})->name('home');

Route::get('branding/{asset}', [BrandingController::class, 'show'])
    ->where('asset', 'logo|logo-dark|favicon')
    ->name('branding.show');

Route::get('manifest.webmanifest', WebAppManifestController::class)->name('web-app-manifest');

Route::get('setup', [SetupController::class, 'show'])->name('setup.show');
Route::middleware('throttle:10,1,setup:')->group(function (): void {
    Route::post('setup/validate', [SetupController::class, 'validateLink'])->name('setup.validate');
    Route::post('setup', [SetupController::class, 'store'])->name('setup.store');
});

Route::middleware('throttle:organisation-invitations')->group(function (): void {
    Route::get('invitations/{token}', [AcceptInvitationController::class, 'show'])
        ->where('token', '[A-Za-z0-9_-]+')
        ->name('invitations.accept');
    Route::post('invitations/{token}', [AcceptInvitationController::class, 'store'])
        ->where('token', '[A-Za-z0-9_-]+')
        ->name('invitations.accept.store');
    Route::post('invitations/{token}/password', [AcceptInvitationController::class, 'storePassword'])
        ->middleware('auth')
        ->where('token', '[A-Za-z0-9_-]+')
        ->name('invitations.password');
    Route::get('invitations/{token}/passkey', [AcceptInvitationController::class, 'showPasskey'])
        ->middleware('auth')
        ->where('token', '[A-Za-z0-9_-]+')
        ->name('invitations.passkey');
    Route::post('invitations/{token}/passkey', [AcceptInvitationController::class, 'storePasskey'])
        ->middleware('auth')
        ->where('token', '[A-Za-z0-9_-]+')
        ->name('invitations.passkey.store');
});

Route::middleware(['auth', 'verified'])->whereUuid([
    'company', 'decisionSet', 'gap', 'gitCredential', 'key', 'offboarding', 'product', 'proposal', 'source',
])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::get('dashboard/value', [BrainValueController::class, 'value'])->name('dashboard.value');
    Route::get('dashboard/activity', [BrainValueController::class, 'activity'])->name('dashboard.activity');

    Route::get('notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');
    Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->name('notifications.unread-count');
    Route::post('notifications/read', [NotificationController::class, 'markRead'])
        ->name('notifications.read');
    Route::post('notifications/unread', [NotificationController::class, 'markUnread'])
        ->name('notifications.unread');

    Route::get('search', GlobalSearchController::class)
        ->middleware('throttle:60,1')
        ->name('search');

    Route::post('scope', ScopeSwitcherController::class)->name('scope.update');

    // The brain as files (#253) and as a graph.
    Route::redirect('map', 'explorer')->name('map');
    Route::get('explorer', [ExplorerController::class, 'index'])->name('explorer.index');
    Route::get('explorer/{item}', [ExplorerController::class, 'show'])
        ->where('item', '.*')
        ->name('explorer.show');
    Route::get('graph', GraphController::class)->name('graph');
    Route::get('graph/preview/{item}', GraphPreviewController::class)
        ->where('item', '.*')
        ->name('graph.preview');
    Route::get('brain-assets/{item}', BrainAssetController::class)->name('brain.assets.show');
    Route::get('resolved', ResolvedController::class)->name('resolved');
    Route::post('resolved/check', ResolvedActionCheckController::class)
        ->middleware('throttle:30,1')
        ->name('resolved.check');
    Route::get('tables', [TablesController::class, 'index'])->name('tables.index');
    Route::get('tables/{item}/{table}', [TablesController::class, 'show'])->name('tables.show');

    // What waits for a person: proposed changes and reported gaps.
    Route::redirect('review', 'review/proposals')->name('review.index');
    Route::get('review/proposals', [ProposalsController::class, 'index'])->name('review.proposals.index');
    Route::post('review/proposals', [ProposalsController::class, 'store'])->name('review.proposals.store');
    Route::post('review/proposals/documents', DocumentUploadController::class)
        ->middleware('throttle:20,1')->name('review.proposals.documents.store');
    Route::post('review/proposals/preview', MarkdownPreviewController::class)
        ->middleware('throttle:60,1')->name('review.proposals.preview');
    Route::get('review/proposals/publishing/areas', NativePublishingAreasController::class)->name('review.proposals.publishing.areas');
    Route::patch('review/proposals/publishing', NativePublishingRuleController::class)->name('review.proposals.publishing.update');
    Route::patch('review/proposals/native-source-policy', NativeSourcePolicyController::class)
        ->middleware('throttle:sensitive-action')->name('review.proposals.source-policy.update');
    Route::get('review/proposals/{proposal}', [ProposalsController::class, 'show'])->name('review.proposals.show');
    Route::patch('review/proposals/{proposal}', [ProposalsController::class, 'update'])->name('review.proposals.update');
    Route::post('review/proposals/{proposal}/retry', [ProposalsController::class, 'retry'])->name('review.proposals.retry');
    Route::patch('review/proposals/{proposal}/lesson-recall', UpdateAgentLessonSuspensionController::class)
        ->middleware('throttle:sensitive-action')->name('review.proposals.lesson.update');
    // Decisions an agent prepared: the person who created its key confirms them once.
    Route::post('review/decisions', [ReviewDecisionsController::class, 'store'])->name('review.decisions.store');
    Route::get('review/decisions/{decisionSet}', [ReviewDecisionsController::class, 'show'])->name('review.decisions.show');
    Route::post('review/decisions/{decisionSet}', [ReviewDecisionsController::class, 'confirm'])
        ->middleware('throttle:sensitive-action')->name('review.decisions.confirm');
    Route::post('review/decisions/{decisionSet}/cancel', [ReviewDecisionsController::class, 'cancel'])->name('review.decisions.cancel');
    Route::post('review/proposals/{proposal}/lesson-ending', EndAgentLessonController::class)
        ->middleware('throttle:sensitive-action')->name('review.proposals.lesson.end');
    Route::get('review/gaps', [GapsController::class, 'index'])->name('review.gaps.index');
    Route::delete('review/gaps/{gap}', [GapsController::class, 'destroy'])->name('review.gaps.destroy');

    // Brain settings: the repositories the brain reads and the API keys agents use.
    Route::get('settings/sources', [SourcesController::class, 'index'])->name('repositories.index');
    Route::get('settings/sources/{source}/items', SourceItemsController::class)->name('repositories.items.index');
    Route::get('settings/repositories', fn (Request $request) => to_route('repositories.index', $request->query()))->name('repositories.legacy');
    Route::post('settings/sources/check-access', SourceAccessController::class)->middleware('throttle:source-access-check')->name('sources.check-access');
    Route::post('settings/sources', OnboardSourceController::class)->middleware(['throttle:source-sync', 'throttle:sensitive-action'])->name('sources.store');
    Route::post('settings/sources/{source}/reconnect', ReconnectSourceController::class)->middleware('throttle:source-sync')->name('sources.reconnect');
    Route::patch('settings/sources/{source}/scope', MoveSourceController::class)
        ->middleware('throttle:sensitive-action')->name('sources.move');
    Route::post('settings/repositories', [SourcesController::class, 'store'])
        ->middleware('throttle:source-sync')
        ->name('repositories.store');
    Route::put('settings/repositories/{source}', [SourcesController::class, 'update'])->name('repositories.update');
    Route::delete('settings/repositories/{source}', [SourcesController::class, 'destroy'])->name('repositories.destroy');
    Route::post('settings/repositories/{source}/sync', SourceSyncController::class)
        ->middleware('throttle:source-sync')
        ->name('repositories.sync');
    Route::patch('settings/repositories/{source}/trust', SourceTrustController::class)
        ->middleware('throttle:sensitive-action')
        ->name('repositories.trust.update');
    Route::patch('settings/repositories/{source}/personal-data', SourcePersonalDataController::class)
        ->middleware('throttle:sensitive-action')
        ->name('repositories.personal-data.update');
    Route::get('settings/api-keys', [KeysController::class, 'index'])->name('api-keys.index');
    Route::get('settings/api-keys/scope-options', ApiKeyScopeOptionsController::class)->name('api-keys.scope-options');
    Route::get('settings/api-keys/effective-access', PreviewApiKeyAccessController::class)->name('api-keys.effective-access');
    Route::post('settings/api-keys', [KeysController::class, 'store'])->name('api-keys.store');
    Route::post('settings/api-keys/{key}/rotate', [KeysController::class, 'rotate'])->name('api-keys.rotate');
    Route::delete('settings/api-keys/{key}', [KeysController::class, 'destroy'])->name('api-keys.destroy');

    Route::middleware('permission:'.PermissionEnum::CanManageGitCredentials->value)->group(function (): void {
        Route::get('settings/integrations', [GitCredentialsController::class, 'index'])->name('integrations.index');
        Route::get('settings/integrations/git-credentials', [GitCredentialsController::class, 'index'])->name('integrations.git-credentials.index');
        Route::post('settings/integrations/git-credentials', [GitCredentialsController::class, 'store'])->name('integrations.git-credentials.store');
        Route::post('settings/integrations/git-credentials/test/{gitCredential?}', [GitCredentialsController::class, 'test'])
            ->middleware('throttle:10,1')
            ->name('integrations.git-credentials.test');
        Route::put('settings/integrations/git-credentials/{gitCredential}', [GitCredentialsController::class, 'update'])->name('integrations.git-credentials.update');
        Route::delete('settings/integrations/git-credentials/{gitCredential}', [GitCredentialsController::class, 'destroy'])->name('integrations.git-credentials.destroy');
    });

    Route::post('areas', [BrainAreasController::class, 'store'])->name('areas.store');
    Route::put('areas', [BrainAreasController::class, 'update'])->name('areas.update');

    Route::get('clients', [ClientsController::class, 'index'])->name('clients.index');
    Route::get('clients/create', [ClientCompanyFormController::class, 'create'])->name('clients.create');
    Route::post('clients', [ClientsController::class, 'store'])->name('clients.store');
    Route::get('clients/{company}/logo', [ClientLogoController::class, 'company'])->name('clients.logo');
    Route::get('clients/{company}/edit', [ClientCompanyFormController::class, 'edit'])->name('clients.edit');
    Route::put('clients/{company}', [ClientsController::class, 'update'])->name('clients.update');
    Route::get('clients/{company}/products', [ClientProductsController::class, 'index'])
        ->name('clients.products.index');
    Route::get('clients/{company}/products/create', [ClientProductFormController::class, 'create'])
        ->name('clients.products.create');
    Route::post('clients/{company}/products', [ClientProductsController::class, 'store'])
        ->name('clients.products.store');
    Route::get('clients/{company}/products/{product}/edit', [ClientProductFormController::class, 'edit'])
        ->name('clients.products.edit');
    Route::get('clients/{company}/products/{product}/logo', [ClientLogoController::class, 'product'])
        ->scopeBindings()->name('clients.products.logo');
    Route::put('clients/{company}/products/{product}', [ClientProductsController::class, 'update'])
        ->name('clients.products.update');
    Route::post('clients/{company}/export', [ClientExportController::class, 'store'])
        ->name('clients.export.store');
    Route::get('clients/{company}/exports/{offboarding}/download', [ClientExportController::class, 'download'])
        ->name('clients.export.download');
    Route::post('clients/{company}/exports/{offboarding}/erase', ClientEraseController::class)
        ->name('clients.export.erase');

    Route::get('activity/agent-calls', SessionReplayController::class)->name('activity.agent-calls');

    // Links from before #252 keep working.
    Route::get('brain/{path}', LegacyBrainRedirectController::class)->where('path', '.*')->name('brain.legacy');
    Route::get('activity', [ActivityLogController::class, 'index'])->name('activity.index');
    Route::get('activity/export', [ActivityLogController::class, 'export'])->name('activity.export');
});

require __DIR__.'/admin.php';
require __DIR__.'/settings.php';

// The in-app assistant (#203): status is open to every AI user, the rest needs the assistant switch (Settings → AI → Models).
Route::middleware(['auth', 'verified', 'permission:'.PermissionEnum::CanUseAi->value])
    ->prefix('ai')
    ->name('ai.')
    ->group(function (): void {
        Route::get('/', AiPageController::class)->name('index');
        Route::get('status', AiStatusController::class)->name('status');

        Route::middleware(EnsureAiAssistantEnabledMiddleware::class)->group(function (): void {
            Route::post('chat', AiChatController::class)->middleware('throttle:20,1')->name('chat');
            Route::post('drafts', AiDraftController::class)->middleware('throttle:20,1')->name('drafts');
            Route::post('proposals/{proposal}/explanation', ProposalExplanationController::class)->whereUuid('proposal')->middleware('throttle:20,1')->name('proposals.explanation');
            Route::get('conversations', [AiConversationController::class, 'index'])->name('conversations.index');
            Route::get('conversations/{conversation}', [AiConversationController::class, 'show'])->whereUuid('conversation')->name('conversations.show');
            Route::delete('conversations/{conversation}', [AiConversationController::class, 'destroy'])->whereUuid('conversation')->name('conversations.destroy');
        });
    });
