<?php

declare(strict_types=1);

namespace App\Providers;

use App\Console\QueueResumeCommand;
use App\Console\ResilientQueueWorkCommand;
use App\Contracts\SearchIndexContract;
use App\Database\ReadRecoveringMySqlConnection;
use App\Enums\EmailTemplateTypeEnum;
use App\Http\Client\OutboundHttpFactory;
use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\PinOutboundHttpMiddleware;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Principal;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Observers\ItemObserver;
use App\Observers\ItemRevisionObserver;
use App\Observers\ItemSectionObserver;
use App\Policies\InstitutaConversationPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\RolePolicy;
use App\Policies\SettingPolicy;
use App\Policies\UserGroupPolicy;
use App\Services\ActivityEventLoggerService;
use App\Services\ActivityRetentionService;
use App\Services\ApiKeyAuthorizerService;
use App\Services\ApiKeyRepositoryService;
use App\Services\AuditActorResolverService;
use App\Services\Authorization\AccessSupportService;
use App\Services\Authorization\BrainAuthorizationMemoService;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use App\Services\EmailTemplateService;
use App\Services\Mcp\McpDatabaseBudgetService;
use App\Services\MysqlKeywordIndexService;
use App\Services\ReviewCountsService;
use App\Services\Search\MysqlKeywordSearchDriver;
use App\Services\Search\PgsqlFullTextSearchDriver;
use App\Services\Search\SqliteFts5SearchDriver;
use App\Services\Search\UnsupportedSearchDriver;
use App\Services\SessionBootstrapService;
use App\Services\SettingsRepositoryService;
use App\Services\SignInIdentifierService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Queue\Console\ResumeCommand;
use Illuminate\Queue\Console\WorkCommand;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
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
use Qiick\Access\Events\InstanceSuperAdminBootstrappedEvent;
use Qiick\Access\Laravel\SpatieTeamContext;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\Access\Resources\ResourceRegistryService;
use Qiick\AiConversations\Contracts\ConversationPolicyContract;
use Qiick\ApiKeys\ApiKeyAuthenticationService;
use Qiick\ApiKeys\Contracts\ApiKeyRepositoryContract;
use Qiick\ApiKeys\Contracts\KeyAuthorizerContract;
use Qiick\ApiKeys\Contracts\ScopeVocabularyContract;
use Qiick\Audit\Contracts\AuditActorResolverContract;
use Qiick\Settings\Contracts\SettingsChangeRecorderContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Data\SettingChangeData;
use Qiick\Settings\ScopeRegistry;
use Spatie\Activitylog\Facades\Activity as ActivityFacade;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\Response;

/**
 * Core application service provider: bindings, activity logging, defaults.
 */
class AppServiceProvider extends ServiceProvider
{
    public const int SOURCE_SYNC_REQUESTS_PER_MINUTE = 10;

    public const int SOURCE_ACCESS_CHECKS_PER_MINUTE = 10;

    private const int GRAPH_BATCH_REQUESTS_PER_SECOND_PER_SESSION = 5;

    private const int GRAPH_BATCH_REQUESTS_PER_SECOND_PER_USER = 8;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        Connection::resolverFor('mysql', static fn ($pdo, $database, $prefix, $config) => new ReadRecoveringMySqlConnection($pdo, $database, $prefix, $config));
        $this->app->singleton(HttpFactory::class, OutboundHttpFactory::class);
        $this->app->extend(ResumeCommand::class, fn (): ResumeCommand => new QueueResumeCommand);
        $this->app->extend(WorkCommand::class, fn (): WorkCommand => new ResilientQueueWorkCommand(
            $this->app->make('queue.worker'), $this->app->make('cache.store'),
        ));
        $this->app->scoped(SettingsRepositoryService::class);
        $this->app->tag(SettingsRepositoryService::class, SettingsSchemaContract::class);
        // Scoped like the settings it holds.
        $this->app->scoped(AccessSupportService::class);
        $this->app->bind(AuditActorResolverContract::class, AuditActorResolverService::class);
        $this->app->bind(TeamContextContract::class, SpatieTeamContext::class);
        $this->app->scoped(BrainPerimeterActorResolverService::class);
        $this->app->alias(BrainPerimeterActorResolverService::class, PerimeterActorResolverContract::class);
        $this->app->scoped(BrainGrantGovernanceService::class);
        $this->app->alias(BrainGrantGovernanceService::class, ResourceGrantGovernanceContract::class);
        $this->app->alias(BrainGrantGovernanceService::class, ResourceRoleDelegationContract::class);
        $this->app->singleton(ResourceRegistryService::class, fn (): ResourceRegistryService => $this->app->make(BrainResourceRegistryService::class)->registry());

        $this->app->bind(ApiKeyRepositoryContract::class, ApiKeyRepositoryService::class);
        $this->app->scoped(ApiKeyAuthorizerService::class);
        $this->app->alias(ApiKeyAuthorizerService::class, KeyAuthorizerContract::class);
        $this->app->alias(ApiKeyAuthorizerService::class, ScopeVocabularyContract::class);
        // Zero turns the default limit off.
        $this->app->when(ApiKeyAuthenticationService::class)->needs('$defaultRateLimitPerMinute')
            ->give(static fn (): int => max(0, (int) config('api.default_rate_limit_per_minute', 60)));

        foreach ([ActiveUsersContract::class, AuthorizationResponderContract::class, RoleCatalogContract::class, TwoFactorPolicyContract::class, TwoFactorResponderContract::class] as $contract) {
            $this->app->alias(AccessSupportService::class, $contract);
        }

        $this->app->scoped(InstitutaConversationPolicy::class);
        $this->app->alias(InstitutaConversationPolicy::class, ConversationPolicyContract::class);
        $this->app->scoped(SessionBootstrapService::class);
        $this->app->scoped(DashboardOverviewMetricsService::class);
        $this->app->scoped(ReviewCountsService::class);
        $this->app->scoped(MysqlKeywordIndexService::class);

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
        // Pause polling costs two cache reads per worker loop on the database store. Off for every
        // process, so queue:pause and queue:resume refuse instead of claiming a pause no worker reads.
        Worker::$pausable = false;
        $this->app->make(ScopeRegistry::class)->register('company');
        $this->app->make(ScopeRegistry::class)->register('product');
        $this->configureDefaults();
        // The SSR renderer is chosen by server configuration or the local Vite hot file.
        Inertia::configureSsrRequestUsing(static fn (PendingRequest $request): PendingRequest => $request
            ->withOptions([PinOutboundHttpMiddleware::SSR_REQUEST_OPTION => true]));
        // Inertia keeps shared props on a singleton: a long-lived worker would show one visitor's props to the next.
        Event::listen(RequestHandled::class, static fn () => Inertia::flushShared());
        $this->configureAuthorization();
        $this->configureTransactionalEmailTemplates();
        $this->configureRateLimiting();
        $this->configureActivityLogging();
        Event::listen(InstanceSuperAdminBootstrappedEvent::class, static function (InstanceSuperAdminBootstrappedEvent $event): void {
            activity('access')
                ->event('group-membership')
                ->withProperties(['public_id' => $event->groupPublicId, 'user_public_id' => $event->userPublicId])
                ->log('Instance super-admin bootstrapped');
        });
        $this->registerAuthActivityListeners();
        $this->registerTwoFactorActivityListeners();

        Event::listen(QueryExecuted::class, static function (QueryExecuted $event): void {
            // Observe writes before commit too, including package writes made through the query builder.
            if (preg_match('/\A\s*(?:insert|update|delete|replace|truncate)\b/i', $event->sql) === 1 && app()->bound('request')) {
                BrainAuthorizationMemoService::advance(request());
            }
        });
        Event::listen([TransactionBeginning::class, TransactionCommitted::class, TransactionRolledBack::class], static function (): void {
            if (app()->bound('request')) {
                BrainAuthorizationMemoService::advance(request());
            }
        });

        Event::listen(ConnectionEstablished::class, static function (ConnectionEstablished $event): void {
            $budget = app()->bound('request') ? request()->attributes->get(McpDatabaseBudgetService::REQUEST_ATTRIBUTE) : null;

            if ($budget instanceof McpDatabaseBudgetService) {
                $budget->limit($event->connection);
            }
        });

        Item::observe(ItemObserver::class);
        ItemSection::observe(ItemSectionObserver::class);
        ItemRevision::observe(ItemRevisionObserver::class);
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
        RateLimiter::for('graph-batch', static function (Request $request): array {
            $userId = (string) $request->user()?->getAuthIdentifier();

            // The session budget covers the browser's sequential cadence. The user budget caps traffic across sessions.
            return [
                Limit::perSecond(self::GRAPH_BATCH_REQUESTS_PER_SECOND_PER_SESSION)->by('session:'.$request->session()->getId()),
                Limit::perSecond(self::GRAPH_BATCH_REQUESTS_PER_SECOND_PER_USER)->by('user:'.$userId),
            ];
        });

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

        // The identity confirmation challenge of a check that carries a token is not an attempt.
        RateLimiter::for('source-access-check', static fn (Request $request): Limit => Limit::perMinute(self::SOURCE_ACCESS_CHECKS_PER_MINUTE)
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous'))
            ->after(static fn (Response $response): bool => $response->getStatusCode() !== Response::HTTP_LOCKED));

        RateLimiter::for('source-sync', function (Request $request) {
            $id = $request->user()?->getAuthIdentifier() ?? $request->ip() ?? 'anonymous';

            // The identity confirmation challenge is not an attempt: only the request that reaches the action counts.
            return Limit::perMinute(self::SOURCE_SYNC_REQUESTS_PER_MINUTE)->by((string) $id)
                ->after(static fn (Response $response): bool => $response->getStatusCode() !== Response::HTTP_LOCKED);
        });
    }

    protected function configureActivityLogging(): void
    {
        ActivityFacade::beforeLogging(function (Activity $activity): void {
            app(ActivityEventLoggerService::class)->addOrganisation($activity);
        });

        // laravel-audit would log every setting with its value, including the never-ingest tokens and
        // the setup link. The settings pages log the changed keys instead.
        $this->app->bind(SettingsChangeRecorderContract::class, static fn (): SettingsChangeRecorderContract => new class implements SettingsChangeRecorderContract
        {
            public function record(SettingChangeData $change): void {}
        });

        // A purge by hand deletes activity with the policy of Settings → General.
        Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
            // Scheduled or by hand: a seal rewrites the whole unsealed backlog.
            if ($event->command === 'audit:seal') {
                app(ActivityRetentionService::class)->assertRoomForSeal();
            }

            if (in_array($event->command, ActivityRetentionService::PURGE_COMMANDS, true)) {
                app(ActivityRetentionService::class)->applyPolicy();
            }
        });
    }

    protected function registerAuthActivityListeners(): void
    {
        // The access package creates a member's principal through its own model, with the full name.
        AccessPrincipal::creating(static function (AccessPrincipal $principal): void {
            $principal->name = mb_substr($principal->name, 0, Principal::NAME_MAX_LENGTH);
        });

        Event::listen(Login::class, function (Login $event): void {
            if (! $event->user instanceof User) {
                return;
            }

            if ($event->guard === 'web' && app(Request::class)->hasSession()) {
                app(Request::class)->session()->put(EnsureActiveBrowserSessionMiddleware::VERSION, $event->user->browser_session_version);
            }

            // Without model events: a sign-in is not a change of the account.
            User::query()->whereKey($event->user->id)->toBase()
                ->update(['last_login_at' => now(), 'last_login_ip' => app(Request::class)->ip()]);

            activity()
                ->causedBy($event->user)
                ->useLog('auth')
                ->event('login')
                ->log('User logged in');
        });

        Event::listen(Logout::class, function (Logout $event): void {
            // An erased account must not get a new entry with its IP address.
            if (! $event->user instanceof User || $event->user->trashed()) {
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
                    // Never the typed value: people also type passwords and other people's addresses here.
                    'identifier_hash' => is_string($identifier) ? app(SignInIdentifierService::class)->hash($identifier) : null,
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
