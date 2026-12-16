<?php

declare(strict_types=1);

use App\Http\Controllers\Settings\AiModelsSettingsController;
use App\Http\Controllers\Settings\AiToolsSettingsController;
use App\Http\Controllers\Settings\AppearanceSettingsController;
use App\Http\Controllers\Settings\BrowserSessionController;
use App\Http\Controllers\Settings\ConnectedAppsController;
use App\Http\Controllers\Settings\InstanceLocalizationSettingsController;
use App\Http\Controllers\Settings\InstanceSecuritySettingsController;
use App\Http\Controllers\Settings\InstanceSettingsController;
use App\Http\Controllers\Settings\IntegrationsSettingsController;
use App\Http\Controllers\Settings\JobsSettingsController;
use App\Http\Controllers\Settings\LocaleController;
use App\Http\Controllers\Settings\MailSettingsController;
use App\Http\Controllers\Settings\McpOAuthStepUpController;
use App\Http\Controllers\Settings\NotificationPreferencesController;
use App\Http\Controllers\Settings\PerformanceSettingsController;
use App\Http\Controllers\Settings\PersonalDataExportController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SidebarSettingsController;
use App\Http\Controllers\Settings\SystemSettingsController;
use App\Models\Setting;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Qiick\McpOAuth\McpOAuthAdminRoutes;
use Qiick\McpOAuth\McpOAuthSettingsRoutes;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::patch('settings/notification-preferences', [NotificationPreferencesController::class, 'update'])
        ->name('notification-preferences.update');

    Route::patch('settings/locale', [LocaleController::class, 'update'])->name('locale.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // Keep the package's revoke route and serve its list in the product's settings shell.
    McpOAuthSettingsRoutes::register();
    // The package checks the requested organisation through its live oversight adapter.
    McpOAuthAdminRoutes::registerGrantOversight('auth');
    Route::get('settings/connected-apps', ConnectedAppsController::class)->name('mcp-oauth.connected-apps.index');
    Route::post('settings/connected-apps/step-up', [McpOAuthStepUpController::class, 'begin'])
        ->middleware('throttle:12,1,mcp-oauth-step-up-begin')->name('mcp-oauth.step-up.begin');
    Route::post('settings/connected-apps/step-up/verify', [McpOAuthStepUpController::class, 'verify'])
        ->middleware('throttle:6,1,mcp-oauth-step-up-verify')->name('mcp-oauth.step-up.verify');

    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // The file holds everything Instituta knows about the person: password again, and few per hour (as Excubia).
    Route::get('settings/profile/export', PersonalDataExportController::class)
        ->middleware([RequirePassword::class, 'throttle:5,60'])
        ->name('profile.export');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/sessions', [BrowserSessionController::class, 'index'])
        ->middleware(RequirePassword::class)
        ->name('sessions.index');
    Route::delete('settings/sessions/others', [BrowserSessionController::class, 'destroyOthers'])
        ->middleware(RequirePassword::class)
        ->name('sessions.destroy-others');
    Route::delete('settings/sessions/{publicId}', [BrowserSessionController::class, 'destroy'])
        ->middleware(RequirePassword::class)
        ->name('sessions.destroy');

    // Keep previous personal appearance URLs working through the controller redirect.
    Route::get('settings/appearance', [AppearanceSettingsController::class, 'edit'])->name('appearance.edit');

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
            ->middleware(RequirePassword::class)->name('instance.integrations.mcp-oauth.update');
        Route::put('settings/instance/integrations/mcp-oauth/cimd', [IntegrationsSettingsController::class, 'updateCimd'])
            ->middleware(RequirePassword::class)->name('instance.integrations.mcp-oauth.cimd.update');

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
