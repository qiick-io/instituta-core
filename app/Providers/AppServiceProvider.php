<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\SearchIndexContract;
use App\Enums\EmailTemplateTypeEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Observers\ItemObserver;
use App\Observers\ItemSectionObserver;
use App\Policies\InstitutaConversationPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use App\Policies\SettingPolicy;
use App\Policies\UserGroupPolicy;
use App\Services\ActivityEventLoggerService;
use App\Services\ActivityOrganisationResolverService;
use App\Services\Authorization\AccessSupportService;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use App\Services\EmailTemplateService;
use App\Services\IdempotencyBucketResolverService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\ReviewCountsService;
use App\Services\Search\MysqlKeywordSearchDriver;
use App\Services\Search\PgsqlFullTextSearchDriver;
use App\Services\Search\SqliteFts5SearchDriver;
use App\Services\Search\UnsupportedSearchDriver;
use App\Services\SessionBootstrapService;
use App\Services\SettingsRepositoryService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Qiick\Access\Contracts\ActiveUsersContract;
use Qiick\Access\Contracts\AuthorizationResponderContract;
use Qiick\Access\Contracts\PerimeterActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Contracts\RoleCatalogContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Contracts\TwoFactorPolicyContract;
use Qiick\Access\Contracts\TwoFactorResponderContract;
use Qiick\Access\Laravel\SpatieTeamContext;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\HttpBasics\Contracts\CredentialBucketResolverContract;
use Spatie\Activitylog\Facades\Activity as ActivityFacade;
use Spatie\Permission\Models\Permission;

/**
 * Core application service provider: bindings, activity logging, defaults.
 */
class AppServiceProvider extends ServiceProvider
{
    public const int SOURCE_SYNC_REQUESTS_PER_MINUTE = 10;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(SettingsRepositoryService::class);
        $this->app->singleton(AccessSupportService::class);
        $this->app->bind(TeamContextContract::class, SpatieTeamContext::class);
        $this->app->bind(CredentialBucketResolverContract::class, IdempotencyBucketResolverService::class);
        // The package defaults to the cache store; Instituta defaults to the pruned table.
        config(['http-basics.idempotency.store' => config('instituta.idempotency_store')]);
        $this->app->scoped(BrainPerimeterActorResolverService::class);
        $this->app->alias(BrainPerimeterActorResolverService::class, PerimeterActorResolverContract::class);
        $this->app->scoped(BrainGrantGovernanceService::class);
        $this->app->alias(BrainGrantGovernanceService::class, ResourceGrantGovernanceContract::class);
        $this->app->alias(BrainGrantGovernanceService::class, ResourceRoleDelegationContract::class);
        $this->app->singleton(ResourceRegistryService::class, fn (): ResourceRegistryService => $this->app->make(BrainResourceRegistryService::class)->registry());

        foreach ([ActiveUsersContract::class, AuthorizationResponderContract::class, RoleCatalogContract::class, TwoFactorPolicyContract::class, TwoFactorResponderContract::class] as $contract) {
            $this->app->alias(AccessSupportService::class, $contract);
        }

        $this->app->scoped(InstitutaConversationPolicy::class);
        $this->app->alias(InstitutaConversationPolicy::class, ConversationPolicyContract::class);
        $this->app->scoped(SessionBootstrapService::class);
        $this->app->scoped(DashboardOverviewMetricsService::class);
        $this->app->scoped(ReviewCountsService::class);

        $this->app->bind(SearchIndexContract::class, function (): SearchIndexContract {
            return match (DB::connection()->getDriverName()) {
                'pgsql' => new PgsqlFullTextSearchDriver,
                'sqlite' => new SqliteFts5SearchDriver,
                'mysql' => new MysqlKeywordSearchDriver,
                default => new UnsupportedSearchDriver,
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureAuthorization();
        $this->configureTransactionalEmailTemplates();
        $this->configureRateLimiting();
        $this->configureActivityLogging();
        $this->registerAuthActivityListeners();
        $this->registerTwoFactorActivityListeners();

        Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            $budget = app()->bound('request') ? request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE) : null;

            if ($budget instanceof McpDatabaseBudgetService) {
                $budget->limit($event->connection);
            }
        });

        Item::observe(ItemObserver::class);
        ItemSection::observe(ItemSectionObserver::class);
    }

    /** Register product policies for models without a convention-discovered policy. */
    protected function configureAuthorization(): void
    {
        // Spatie models live outside App\Models; bind policies explicitly (excubia-app).
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);
        Gate::policy(Setting::class, SettingPolicy::class);
        Gate::policy(UserGroup::class, UserGroupPolicy::class);

    }

    protected function configureRateLimiting(): void
    {
        RateLimiter::for('instituta-api', function (Request $request) {
            // Authenticated keys are limited only by AuthenticateApiKeyMiddleware
            // (rate_limit_per_minute on the key, form max 10000). The install
            // INSTITUTA_MCP_RATE_LIMIT applies to unauthenticated / keyless traffic.
            if ($request->attributes->get('instituta.api_key') instanceof ApiKey) {
                return Limit::none();
            }

            $perMinute = max(1, (int) config('instituta.mcp.rate_limit_per_minute', 60));

            return Limit::perMinute($perMinute)->by($request->ip() ?? 'anonymous');
        });

        RateLimiter::for('organisation-invitations', function (Request $request) {
            $id = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous';

            return Limit::perMinute(10)->by((string) $id);
        });

        RateLimiter::for('source-sync', function (Request $request) {
            $id = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous';

            return Limit::perMinute(self::SOURCE_SYNC_REQUESTS_PER_MINUTE)->by((string) $id);
        });
    }

    protected function configureActivityLogging(): void
    {
        ActivityFacade::beforeLogging(function (Activity $activity): void {
            $properties = collect($activity->properties ?? []);
            $organisationId = app(ActivityOrganisationResolverService::class)->resolve(
                $activity->subject,
                $properties->all(),
            );

            if ($organisationId !== null) {
                $activity->organisation_id = $organisationId;
            }

            $activity->properties = $properties->merge([
                'ip' => request()->ip(),
                'user_agent' => request()->userAgent(),
                'organisation_id' => $organisationId ?? $properties->get('organisation_id'),
            ]);
        });
    }

    protected function registerAuthActivityListeners(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('login')
                ->log('User logged in');
        });

        Event::listen(Logout::class, function (Logout $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('logout')
                ->log('User logged out');
        });

        Event::listen(Failed::class, function (Failed $event): void {
            $identifier = $event->credentials['email']
                ?? $event->credentials['username']
                ?? null;

            activity()
                ->causedByAnonymous()
                ->useLog('auth')
                ->event('failed')
                ->withProperties([
                    'identifier' => is_string($identifier) ? $identifier : null,
                ])
                ->log('Failed login attempt');
        });
    }

    protected function registerTwoFactorActivityListeners(): void
    {
        Event::listen(TwoFactorAuthenticationEnabled::class, function (TwoFactorAuthenticationEnabled $event): void {
            app(ActivityEventLoggerService::class)->twoFactorEnabled($event->user);
        });

        Event::listen(TwoFactorAuthenticationDisabled::class, function (TwoFactorAuthenticationDisabled $event): void {
            app(ActivityEventLoggerService::class)->twoFactorDisabled($event->user);
        });
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Model::shouldBeStrict(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): Password => app(SettingsRepositoryService::class)->passwordRule());
    }

    /**
     * Wire verification and password-reset mail through EmailTemplateService so
     * Settings → Mail overrides apply.
     */
    protected function configureTransactionalEmailTemplates(): void
    {
        VerifyEmail::toMailUsing(function (object $notifiable, string $url): MailMessage {
            return $this->transactionalMail(
                EmailTemplateTypeEnum::Verification,
                $notifiable,
                [
                    'url' => $url,
                ],
            );
        });

        ResetPassword::toMailUsing(function (object $notifiable, string $token): MailMessage {
            $email = method_exists($notifiable, 'getEmailForPasswordReset')
                ? $notifiable->getEmailForPasswordReset()
                : (string) data_get($notifiable, 'email', '');

            $url = url(route('password.reset', [
                'token' => $token,
                'email' => $email,
            ], false));

            $expireMinutes = (int) config(
                'auth.passwords.'.config('auth.defaults.passwords').'.expire',
                60,
            );

            return $this->transactionalMail(
                EmailTemplateTypeEnum::Reset,
                $notifiable,
                [
                    'url' => $url,
                    'expire_minutes' => $expireMinutes,
                ],
            );
        });
    }

    /**
     * @param  array<string, string|int>  $extraPlaceholders
     */
    private function transactionalMail(
        EmailTemplateTypeEnum $type,
        object $notifiable,
        array $extraPlaceholders,
    ): MailMessage {
        $settings = app(SettingsRepositoryService::class);
        $locale = $notifiable instanceof User && $notifiable->locale !== ''
            ? $notifiable->locale
            : $settings->defaultLanguage();

        $userName = $notifiable instanceof User
            ? $notifiable->name
            : (string) data_get($notifiable, 'name', '');

        return app(EmailTemplateService::class)->mailMessage(
            $type,
            $locale,
            [
                'app_name' => $settings->appName(),
                'user_name' => $userName,
                ...$extraPlaceholders,
            ],
        );
    }
}
