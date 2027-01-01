<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\RevokeMcpOAuthAfterAccountChangeAction;
use App\Models\User;
use App\Services\Mcp\McpOAuthAuditService;
use App\Services\Mcp\McpOAuthConsentService;
use App\Services\Mcp\McpOAuthCredentialService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\McpConsentConfirmationService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Qiick\McpOAuth\Contracts\AdminGrantOversightContract;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\AuditLoggerContract;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentSwitchContract;
use Qiick\McpOAuth\Contracts\ConsentProviderContract;
use Qiick\McpOAuth\Contracts\ConsentStepUpContract;
use Qiick\McpOAuth\Contracts\GrantAuthorizerContract;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Contracts\McpCredentialBinderContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\Events\McpRefreshTokenReusedEvent;
use Qiick\McpOAuth\Listeners\RecordRefreshTokenReuseListener;

/**
 * Connects the fleet MCP OAuth server to Instituta's application services.
 */
final class InstitutaMcpOAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AuditLoggerContract::class, McpOAuthAuditService::class);
        $this->app->bind(ConsentProviderContract::class, McpOAuthConsentService::class);
        $this->app->bind(ConsentStepUpContract::class, McpConsentConfirmationService::class);
        $this->app->scoped(McpOAuthGrantService::class);
        $this->app->alias(McpOAuthGrantService::class, GrantCeilingContract::class);
        $this->app->alias(McpOAuthGrantService::class, GrantStoreContract::class);
        $this->app->alias(McpOAuthGrantService::class, AdminGrantOversightContract::class);

        foreach ([ApiKeyAuthenticatorContract::class, GrantAuthorizerContract::class, McpCredentialBinderContract::class] as $contract) {
            $this->app->bind($contract, McpOAuthCredentialService::class);
        }

        $this->app->bind(AdminSwitchContract::class, fn (): AdminSwitchContract => new class($this->app->make(SettingsRepositoryService::class)) implements AdminSwitchContract
        {
            public function __construct(private readonly SettingsRepositoryService $settings) {}

            public function isEnabled(): bool
            {
                return $this->settings->isMcpOAuthAllowed();
            }
        });
        $this->app->bind(ClientMetadataDocumentSwitchContract::class, fn (): ClientMetadataDocumentSwitchContract => new class($this->app->make(SettingsRepositoryService::class)) implements ClientMetadataDocumentSwitchContract
        {
            public function __construct(private readonly SettingsRepositoryService $settings) {}

            public function isEnabled(): bool
            {
                return $this->settings->isMcpCimdAllowed();
            }
        });
    }

    public function boot(): void
    {
        // Passport's authorization-code factory leaves the provider unset for CIMD, DCR and the CLI.
        $clientModel = Passport::clientModel();
        $clientModel::creating(static function (Client $client): void {
            $client->provider ??= config()->string('auth.guards.web.provider');
        });

        Event::listen(McpRefreshTokenReusedEvent::class, RecordRefreshTokenReuseListener::class);
        Event::listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $event): void {
            $this->revokeAfterFactorChange($event->user, RevocationReasonEnum::TwoFactorDisabled);
        });
        Event::listen(TwoFactorAuthenticationEnabled::class, function (TwoFactorAuthenticationEnabled $event): void {
            if (($event->user->getPrevious()['two_factor_secret'] ?? null) !== null && ! request()->routeIs('identity-confirmation.complete-recovered-totp')) {
                $this->revokeAfterFactorChange($event->user, RevocationReasonEnum::TwoFactorReset);
            }
        });
        Event::listen(RecoveryCodesGenerated::class, function (RecoveryCodesGenerated $event): void {
            // Dedicated account recovery retires these grants after its credential transaction commits.
            if ($event->user->two_factor_secret !== null
                && ! request()->routeIs('two-factor.confirm', 'identity-confirmation.complete-recovered-totp', 'identity-confirmation.complete-recovered-passkey')) {
                $this->revokeAfterFactorChange($event->user, RevocationReasonEnum::TwoFactorReset);
            }
        });
    }

    /** Fortify dispatches only after it has saved the factor change. */
    private function revokeAfterFactorChange(User $user, RevocationReasonEnum $reason): void
    {
        $actor = request()->user('web');
        if (app(RevokeMcpOAuthAfterAccountChangeAction::class)->execute($user, $reason, actor: $actor instanceof User ? $actor : null)) {
            return;
        }

        $message = __('Two-factor settings changed. Connected app revocation is incomplete.');
        abort_if(request()->expectsJson(), 503, $message);
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);
    }
}
