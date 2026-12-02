<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\User;
use App\Services\Mcp\McpOAuthConsentService;
use App\Services\Mcp\McpOAuthCredentialService;
use App\Services\Mcp\McpOAuthGrantService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\ServiceProvider;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;
use Qiick\McpOAuth\Contracts\ApiKeyAuthenticatorContract;
use Qiick\McpOAuth\Contracts\ConsentProviderContract;
use Qiick\McpOAuth\Contracts\GrantAuthorizerContract;
use Qiick\McpOAuth\Contracts\GrantCeilingContract;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Contracts\McpCredentialBinderContract;
use Qiick\McpOAuth\Contracts\OAuthUserResolverContract;

/**
 * Connects the fleet MCP OAuth server to Instituta's application services.
 */
final class InstitutaMcpOAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ConsentProviderContract::class, McpOAuthConsentService::class);
        $this->app->scoped(McpOAuthGrantService::class);
        $this->app->alias(McpOAuthGrantService::class, GrantCeilingContract::class);
        $this->app->alias(McpOAuthGrantService::class, GrantStoreContract::class);

        foreach ([ApiKeyAuthenticatorContract::class, GrantAuthorizerContract::class, McpCredentialBinderContract::class] as $contract) {
            $this->app->bind($contract, McpOAuthCredentialService::class);
        }

        $this->app->singleton(AdminSwitchContract::class, fn (): AdminSwitchContract => new class implements AdminSwitchContract
        {
            public function enabled(): bool
            {
                return config('instituta.mcp.oauth_allowed') === true;
            }
        });
        $this->app->bind(OAuthUserResolverContract::class, fn (): OAuthUserResolverContract => new class implements OAuthUserResolverContract
        {
            public function find(string $identifier): ?Authenticatable
            {
                return User::query()->useWritePdo()->where('is_active', true)->find($identifier);
            }

            public function identifier(Authenticatable $user): string
            {
                return (string) $user->getAuthIdentifier();
            }
        });
    }
}
