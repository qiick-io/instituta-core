<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\AgentLessonSettingsController;
use App\Http\Controllers\Settings\AiModelsSettingsController;
use App\Http\Controllers\Settings\AiToolsSettingsController;
use App\Http\Controllers\Settings\AppearanceSettingsController;
use App\Http\Controllers\Settings\BrowserSessionController;
use App\Http\Controllers\Settings\ConnectedAppsController;
use App\Http\Controllers\Settings\IdentityRecoveryController;
use App\Http\Controllers\Settings\InstanceLocalizationSettingsController;
use App\Http\Controllers\Settings\InstanceSecuritySettingsController;
use App\Http\Controllers\Settings\InstanceSettingsController;
use App\Http\Controllers\Settings\IntegrationsSettingsController;
use App\Http\Controllers\Settings\JobsSettingsController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\MailSettingsController;
use App\Http\Controllers\Settings\NotificationPreferencesController;
use App\Http\Controllers\Settings\PasskeyRecoveryOptionsController;
use App\Http\Controllers\Settings\PerformanceSettingsController;
use App\Http\Controllers\Settings\PersonalDataExportController;
use App\Http\Controllers\Settings\PhonesController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SidebarSettingsController;
use App\Http\Controllers\Settings\SystemSettingsController;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Qiick\McpOAuth\McpOAuthAdminRoutes;
use Qiick\McpOAuth\McpOAuthSettingsRoutes;

// The passkeys package binds the bigint key on its own route.
app()->booted(static function (): void {
    $routes = Route::getRoutes();
    $routes->refreshNameLookups();
    $routes->getByName('passkey.destroy')?->whereNumber('passkey');
});

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::patch('settings/notification-preferences', [NotificationPreferencesController::class, 'update'])
        ->name('notification-preferences.update');

    Route::patch('settings/locale', [LocaleController::class, 'update'])->name('locale.update');
});

// Identity confirmation is attached by route name in IdentityConfirmationServiceProvider (StepUpActionService lists).
Route::middleware(['auth'])->group(function () {
    // The confirmation page returns to the protected page that asked for it.
    Route::get('user/identity-confirmation/finish', function (Request $request) {
        $download = session()->pull(RequireIdentityConfirmationMiddleware::DOWNLOAD_CONTEXT);
        $target = redirect()->intended(route('dashboard'))->getTargetUrl();
        $response = redirect($target);

        if (is_array($download)) {
            $proof = $request->header(RequireIdentityConfirmationMiddleware::PROOF);
            abort_unless(is_string($proof) && preg_match('/\A[0-9a-f]{64}\z/D', $proof) === 1, 403);
            session()->put(RequireIdentityConfirmationMiddleware::DOWNLOAD_PROOF, ['url' => $download['url'], 'proof' => $proof]);
            // Return to the page that starts the native download.
            $response = $download['purpose'] === 'profile.export'
                ? to_route('profile.edit')->with('status', ProfileController::EXPORT_READY)
                : to_route('clients.index')->with('confirmed_download_url', $download['url']);
        }

        // Inertia visits are not tracked, so a later back() without a Referer would return to the confirmation page.
        session()->setPreviousUrl($response->getTargetUrl());

        return $response;
    })->name('identity-confirmation.finish');
    // A sign-in with a saved recovery code lands here to restore an authenticator or a passkey.
    Route::get('settings/passkeys/recover', [IdentityRecoveryController::class, 'show'])
        ->middleware('verified')->name('identity-confirmation.recover-passkey');
    Route::get('settings/passkeys/recover/options', PasskeyRecoveryOptionsController::class)
        ->middleware(['verified', 'throttle:passkeys'])->name('identity-confirmation.recovery-options');
    Route::prefix('settings/passkeys/recover')->name('identity-confirmation.')->middleware(['verified', 'throttle:10,1,factor-recovery'])->group(function () {
        Route::post('totp', [IdentityRecoveryController::class, 'beginTotp'])->name('begin-recovered-totp');
        Route::post('totp/verify', [IdentityRecoveryController::class, 'completeTotp'])->name('complete-recovered-totp');
        Route::get('passkey', [IdentityRecoveryController::class, 'beginPasskey'])->name('begin-recovered-passkey');
        Route::post('passkey', [IdentityRecoveryController::class, 'completePasskey'])->name('complete-recovered-passkey');
    });
});

Route::middleware(['auth', 'verified'])->group(function () {
    // Keep the package's revoke route and serve its list in the product's settings shell.
    McpOAuthSettingsRoutes::register();
    // The package checks the requested organisation through its live oversight adapter.
    McpOAuthAdminRoutes::registerGrantOversight('auth');
    Route::get('settings/connected-apps', ConnectedAppsController::class)->name('mcp-oauth.connected-apps.index');

    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The file holds everything Instituta knows about the person: require exact confirmation and limit completed downloads.
    Route::get('settings/profile/export', PersonalDataExportController::class)
        ->middleware('throttle:personal-data-export')
        ->name('profile.export');

    Route::get('settings/security', [SecurityController::class, 'edit'])->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:sensitive-action')
        ->name('user-password.update');

    Route::get('settings/sessions', [BrowserSessionController::class, 'index'])->name('sessions.index');
    Route::delete('settings/sessions/others', [BrowserSessionController::class, 'destroyOthers'])->name('sessions.destroy-others');
    Route::delete('settings/sessions/{publicId}', [BrowserSessionController::class, 'destroy'])
        ->where('publicId', '[0-9a-f]{64}')
        ->name('sessions.destroy');

    Route::post('settings/phones', [PhonesController::class, 'store'])->middleware('throttle:sensitive-action')->name('phones.store');
    Route::post('settings/phones/current', [PhonesController::class, 'current'])->middleware('throttle:30,1,phones-current')->name('phones.current');
    Route::delete('settings/phones/{phone}', [PhonesController::class, 'destroy'])->whereUuid('phone')->name('phones.destroy');
    Route::post('settings/phones/{phone}/test', [PhonesController::class, 'test'])->whereUuid('phone')->middleware('throttle:5,1,phones-test')->name('phones.test');

    // Keep previous personal appearance URLs working through the controller redirect.
    Route::get('settings/appearance', [AppearanceSettingsController::class, 'edit'])->name('appearance.edit');

    // The policies limit these to an owner of the product, or of the organisation for the shared defaults.
    Route::get('settings/agent-lessons/{scopeId?}', [AgentLessonSettingsController::class, 'edit'])->whereUuid('scopeId')->name('agent-lessons.edit');
    Route::put('settings/agent-lessons/{scopeId}', [AgentLessonSettingsController::class, 'update'])->whereUuid('scopeId')->name('agent-lessons.update');

    // Instance settings require super-admin authority through SettingPolicy.
    Route::middleware('can:update,'.Setting::class)->group(function () {
        Route::get('settings/instance', [InstanceSettingsController::class, 'edit'])->name('instance.edit');
        Route::put('settings/instance', [InstanceSettingsController::class, 'update'])->name('instance.update');

        Route::get('settings/instance/localization', [InstanceLocalizationSettingsController::class, 'edit'])->name('instance.localization.edit');
        Route::put('settings/instance/localization', [InstanceLocalizationSettingsController::class, 'update'])->name('instance.localization.update');

        Route::get('settings/instance/security', [InstanceSecuritySettingsController::class, 'edit'])->name('instance.security.edit');
        Route::put('settings/instance/security', [InstanceSecuritySettingsController::class, 'update'])->name('instance.security.update');

        Route::get('settings/instance/mail', [MailSettingsController::class, 'edit'])->name('instance.mail.edit');
        Route::put('settings/instance/mail', [MailSettingsController::class, 'update'])->name('instance.mail.update');

        Route::get('settings/instance/sidebar', [SidebarSettingsController::class, 'edit'])->name('instance.sidebar.edit');
        Route::put('settings/instance/sidebar', [SidebarSettingsController::class, 'update'])->name('instance.sidebar.update');
        Route::get('settings/instance/performance', [PerformanceSettingsController::class, 'edit'])->name('instance.performance.edit');
        Route::get('settings/instance/integrations', [IntegrationsSettingsController::class, 'edit'])->name('instance.integrations.edit');
        Route::put('settings/instance/integrations/mcp-oauth', [IntegrationsSettingsController::class, 'updateMcpOAuth'])
            ->name('instance.integrations.mcp-oauth.update');

        Route::put('settings/appearance', [AppearanceSettingsController::class, 'update'])->name('appearance.update');

        Route::get('settings/jobs', [JobsSettingsController::class, 'index'])->name('jobs.index');
        Route::get('settings/system', [SystemSettingsController::class, 'index'])->name('system.index');

        Route::get('settings/ai/models', [AiModelsSettingsController::class, 'edit'])->name('ai-settings.models.edit');
        Route::put('settings/ai/models', [AiModelsSettingsController::class, 'update'])->name('ai-settings.models.update');
        Route::get('settings/ai/tools', [AiToolsSettingsController::class, 'edit'])->name('ai-settings.tools.edit');
    });
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
