<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Actions\ApplyMcpSettingsChangeAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Data\McpReviewActorData;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\RoleEnum;
use App\Exceptions\ContractException;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\ReviewDecisionSet;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\AgentLessonSettingsService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\Authorization\RoleGrantService;
use App\Services\BrainHealthService;
use App\Services\BrainMapService;
use App\Services\InstanceHealthService;
use App\Services\ReviewDecisionSetService;
use App\Services\SettingsRepositoryService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Qiick\Access\Enums\GrantSubjectEnum;
use Spatie\Permission\Models\Permission;

/**
 * The read-only views of `instituta_admin` (#789). Each view needs what its page in the web UI needs,
 * judged on the person behind the credential, and lists only the credential's organisation. Fields are
 * allowlisted: secrets, email and IP addresses, file paths of settings and activity details stay out.
 */
final readonly class McpAdminReadService
{
    public const int DEFAULT_LIMIT = 25;

    public const int MAX_LIMIT = 50;

    public const int DEFAULT_ACTIVITY_DAYS = 7;

    public const int MAX_ACTIVITY_DAYS = 90;

    /** shortcut: products of one page of companies in one answer, page through them when a company nears this many. */
    private const int MAX_PRODUCTS = 1000;

    private const int MAX_ROLES = 100;

    /**
     * Events about clients, products, access and settings. Any other event can concern content above a
     * credential's visibility limit, whatever record it is attached to: a refused proposal names an API
     * key. A credential with a limit reads these only, so a new event stays hidden until it is listed.
     */
    private const array STRUCTURAL_EVENTS = [
        'client.created', 'client.updated', 'product.created', 'product.updated', 'area.created', 'area.updated',
        'export.completed', 'offboarding.exported', 'offboarding.erased',
        'organisation_invitation_created', 'organisation_invitation_resent', 'organisation_invitation_revoked', 'organisation_invitation_accepted',
        'groups_synced', 'members_synced', 'roles_synced', 'permissions_synced', 'brain_access_synced',
        'principal.deactivated', 'principal.expired', 'admin.changes_confirmed',
        'settings.updated', 'settings_updated', 'two_factor.enabled', 'two_factor.disabled', 'two_factor.replaced', 'login', 'logout',
    ];

    /** Names that every model can log. They are structural only on the records below. */
    private const array RECORD_EVENTS = ['created', 'updated', 'deleted', 'restored', 'rotated', 'revoked'];

    private const array STRUCTURAL_RECORDS = [
        Organisation::class, Company::class, Product::class, User::class, UserGroup::class, Role::class, Principal::class, ApiKey::class,
        OrganisationInvitation::class,
    ];

    /** Event, log, tool and outcome names are codes. Anything else in those fields is not returned. */
    private const string CODE_PATTERN = '/\A[A-Za-z0-9_.:-]{1,64}\z/';

    /** Settings returned with their value, and the page that shows each. */
    private const array READABLE_SETTINGS = [
        'app_name' => 'instance.edit',
        'description' => 'instance.edit',
        'project_color' => 'instance.edit',
        'project_color_dark' => 'instance.edit',
        'activity_retention_days' => 'instance.edit',
        SettingsRepositoryService::ACTIVITY_KEEP_LATEST => 'instance.edit',
        SettingsRepositoryService::ACTIVITY_MAX_ROWS => 'instance.edit',
        SettingsRepositoryService::PUSH_ENABLED => 'instance.edit',
        'default_language' => 'instance.localization.edit',
        'default_appearance' => 'appearance.edit',
        'theme_preset' => 'appearance.edit',
        'sidebar_modules' => 'instance.sidebar.edit',
        'login_max_attempts' => 'instance.security.edit',
        'login_lockout_threshold' => 'instance.security.edit',
        'login_lockout_minutes' => 'instance.security.edit',
        'password_reject_compromised' => 'instance.security.edit',
        'two_factor_required' => 'instance.security.edit',
        SettingsRepositoryService::MCP_OAUTH_ALLOWED => 'instance.integrations.edit',
        SettingsRepositoryService::MCP_CIMD_ALLOWED => 'instance.integrations.edit',
        SettingsRepositoryService::AI_ASSISTANT_ENABLED => 'ai-settings.models.edit',
    ];

    /** Settings whose value could name a file, an address or a confidential word: only whether they are set. */
    private const array WITHHELD_SETTINGS = [
        'report_bug_url' => 'instance.edit',
        'project_logo' => 'appearance.edit',
        'project_logo_dark' => 'appearance.edit',
        'public_favicon' => 'appearance.edit',
        'email_templates' => 'instance.mail.edit',
        SettingsRepositoryService::INGEST_DENYLIST => 'instance.security.edit',
    ];

    public function __construct(
        private McpReviewAccessService $access,
        private EffectivePermissionResolverService $permissions,
        private BrainPerimeterQueryService $perimeters,
    ) {}

    /**
     * @return array{structure: array<string, mixed>, next_cursor: string|null}
     *
     * @throws ContractException
     */
    public function structure(McpReviewActorData $actor, int $limit, ?string $cursor): array
    {
        [$companies, $products, $nextCursor, $hasMoreProducts] = $this->access->asPerson($actor, function (PerimeterData $perimeter) use ($limit, $cursor): array {
            // Naming the records of the page keeps MySQL from proving access to every record of the brain.
            $companyIds = $this->ids(Company::query()->where('organisation_id', $perimeter->scopeId)
                ->when($cursor !== null, static fn (Builder $query) => $query->where('id', '>', $cursor))
                ->orderBy('id')->limit($limit + 1));
            $pageIds = array_slice($companyIds, 0, $limit);
            $companies = $this->perimeters->restrict(Company::query(), $perimeter, recordIds: $pageIds)
                ->orderBy('id')->get(['id', 'name', 'slug', 'kind']);
            $productIds = $this->ids(Product::query()->whereIn('company_id', $pageIds)
                ->orderBy('company_id')->orderBy('id')->limit(self::MAX_PRODUCTS + 1));
            $products = $this->perimeters->restrict(Product::query(), $perimeter, recordIds: array_slice($productIds, 0, self::MAX_PRODUCTS))
                ->orderBy('name')->orderBy('id')->get(['id', 'company_id', 'name', 'slug']);

            return [$companies, $products, count($companyIds) > $limit ? $pageIds[$limit - 1] : null, count($productIds) > self::MAX_PRODUCTS];
        });
        $productsByCompany = $products->groupBy('company_id');

        return [
            'structure' => [
                'companies' => array_values($companies->map(static fn (Company $company): array => [
                    'id' => $company->id,
                    'name' => $company->name,
                    'slug' => $company->slug,
                    'kind' => $company->kind->value,
                    'products' => array_values($productsByCompany->get($company->id, collect())
                        ->map(static fn (Product $product): array => ['id' => $product->id, 'name' => $product->name, 'slug' => $product->slug])->all()),
                ])->all()),
                'has_more_products' => $hasMoreProducts,
                // Areas belong to the organisation, so only the first page carries them.
                'areas' => $cursor !== null ? [] : array_map(static fn (array $area): array => [
                    'key' => $area['area'],
                    'name' => $area['name'] ?? Str::headline($area['area']),
                    'item_count' => $area['count'],
                ], $this->readNarrowest($actor, static fn (PerimeterData $perimeter): array => app(BrainMapService::class)->areas($perimeter, isForOwner: true))),
            ],
            'next_cursor' => $nextCursor,
        ];
    }

    /**
     * @return array{members: array<string, mixed>, next_cursor: string|null}
     *
     * @throws ContractException
     */
    public function members(McpReviewActorData $actor, int $limit, ?string $cursor, bool $shouldIncludeRoles): array
    {
        $this->requirePermission($actor, PermissionEnum::CanShowUsers);

        if ($shouldIncludeRoles) {
            $this->requirePermission($actor, PermissionEnum::CanShowRoles);
        }

        $organisationId = $actor->personPerimeter->scopeId;
        $visible = static fn (): Builder => User::query()->visibleTo($actor->person);
        $afterId = $cursor === null ? null : ($visible()->where('public_id', $cursor)->value('id') ?? throw $this->invalidCursor());
        $people = $visible()
            ->when($afterId !== null, static fn (Builder $query) => $query->where('id', '>', $afterId))
            ->with([
                'roles:id,name',
                'groups' => static fn ($groups) => $groups->visibleTo($actor->person)->with('roles:id,name'),
                'principals' => static fn (HasMany $principals) => $principals->active()
                    ->where('organisation_id', $organisationId)->where('type', Principal::HUMAN_TYPE),
            ])
            ->orderBy('id')->limit($limit + 1)->get(['id', 'public_id', 'first_name', 'last_name', 'is_active']);
        $page = $people->take($limit);
        $grants = app(BrainGrantService::class)->heldBy(
            $organisationId,
            array_values($page->flatMap->principals->map(static fn (Principal $principal): string => $principal->id)->all()),
            array_values($page->flatMap->groups->map(static fn (UserGroup $group): int => (int) $group->id)->unique()->all()),
        );
        $invitations = $cursor !== null ? collect() : OrganisationInvitation::query()->where('organisation_id', $organisationId)
            ->whereNull('accepted_at')->where('expires_at', '>', now())->orderByDesc('id')->limit(self::MAX_LIMIT + 1)
            ->get(['id', 'public_id', 'organisation_id', 'company_id', 'product_id', 'roles', 'expires_at']);

        return [
            'members' => [
                'people' => array_values($page->map(fn (User $person): array => [
                    'id' => $person->public_id,
                    'name' => $person->name,
                    'is_active' => $person->is_active,
                    'roles' => array_values($person->roles->concat($person->groups->flatMap->roles)->pluck('name')->unique()->sort()->all()),
                    'brain_access' => $person->is_active ? $this->brainAccess($person, $grants) : [],
                ])->all()),
                'open_invitations' => array_values($invitations->take(self::MAX_LIMIT)->map(static fn (OrganisationInvitation $invitation): array => [
                    'id' => $invitation->public_id,
                    'roles' => $invitation->roles,
                    'scope_type' => match (true) {
                        $invitation->product_id !== null => ScopeTypeEnum::Product->value,
                        $invitation->company_id !== null => ScopeTypeEnum::Company->value,
                        default => ScopeTypeEnum::Organisation->value,
                    },
                    'scope_id' => $invitation->product_id ?? $invitation->company_id ?? $invitation->organisation_id,
                    'expires_at' => $invitation->expires_at->toIso8601String(),
                ])->all()),
                'has_more_invitations' => $invitations->count() > self::MAX_LIMIT,
                ...($shouldIncludeRoles ? ['roles' => $this->roles($actor->person)] : []),
            ],
            'next_cursor' => $people->count() > $limit ? $people->get($limit - 1)?->public_id : null,
        ];
    }

    /**
     * Instance settings without a product, the lesson switches of one product with it.
     *
     * @return array{settings: list<array<string, mixed>>, next_cursor: null}
     *
     * @throws ContractException
     */
    public function settings(McpReviewActorData $actor, ?ScopeTypeEnum $scopeType = null, ?string $scopeId = null): array
    {
        if ($scopeType !== null && $scopeId !== null) {
            return ['settings' => $this->lessonSettings($actor, $scopeType, $scopeId), 'next_cursor' => null];
        }

        if (! $this->permissions->isOwnerSuperAdmin($actor->person)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Instance settings need a super-admin. Send product_id, client_id or organisation_id to read lesson settings.');
        }

        $settings = app(SettingsRepositoryService::class);
        $stored = $settings->all();
        // What the application applies where a stored value can be out of range.
        $values = [
            ...$stored,
            ...$settings->activityRetention(),
            'project_color' => $settings->projectColor(),
            'project_color_dark' => $settings->projectColorDark(),
            'default_language' => $settings->defaultLanguage(),
            'default_appearance' => $settings->defaultAppearance(),
            'theme_preset' => $settings->themePreset(),
            'sidebar_modules' => array_column(array_filter($settings->sidebarModules(), static fn (array $module): bool => $module['enabled']), 'id'),
            'login_max_attempts' => $settings->loginMaxAttempts(),
            'login_lockout_threshold' => $settings->loginLockoutThreshold(),
            'login_lockout_minutes' => $settings->loginLockoutMinutes(),
        ];
        $rows = [];

        foreach (self::READABLE_SETTINGS as $key => $page) {
            $rows[] = $this->setting($key, SettingsRepositoryService::SCOPE_INSTANCE, $values[$key], self::isSet($values[$key]), null, route($page));
        }

        foreach (self::WITHHELD_SETTINGS as $key => $page) {
            $rows[] = $this->setting($key, SettingsRepositoryService::SCOPE_INSTANCE, null, self::isSet($stored[$key]), is_array($stored[$key]) ? count($stored[$key]) : null, route($page));
        }

        return ['settings' => $rows, 'next_cursor' => null];
    }

    /**
     * @return array{health: array<string, mixed>, next_cursor: string|null}
     *
     * @throws ContractException
     */
    public function health(McpReviewActorData $actor, int $limit, ?string $cursor): array
    {
        $offset = 0;
        if ($cursor !== null) {
            try {
                $position = json_decode(Crypt::decryptString($cursor), true);
            } catch (DecryptException) {
                throw $this->invalidCursor();
            }

            if (! is_array($position) || ($position[0] ?? null) !== 'health' || ($position[1] ?? null) !== $actor->key->id
                || ! is_int($position[2] ?? null) || $position[2] < 1) {
                throw $this->invalidCursor();
            }

            $offset = $position[2];
        }

        $report = $this->readNarrowest($actor, static fn (PerimeterData $perimeter): array => app(BrainHealthService::class)->check($perimeter, $limit, $offset));

        return [
            'health' => [
                'error_count' => $report['error_count'],
                'warning_count' => $report['warning_count'],
                'skipped_file_count' => $report['skipped_file_count'],
                'counts' => [...array_fill_keys([
                    BrainHealthService::CODE_READER_ISSUE, BrainHealthService::CODE_SKIPPED_FILE, BrainHealthService::CODE_BROKEN_LINK,
                    BrainHealthService::CODE_MISSING_SUPERSEDED_BY, BrainHealthService::CODE_DUPLICATE_RESOLUTION_KEY, BrainHealthService::CODE_REVIEW_OVERDUE,
                ], 0), ...$report['counts']],
                // Messages quote file content, and a skipped file can be named after what made it unsafe.
                'issues' => array_map(static fn (array $issue): array => [
                    'code' => $issue['code'],
                    'severity' => $issue['severity'],
                    'item_id' => $issue['item'],
                    'path' => $issue['item'] === null ? null : $issue['path'],
                    'suggested_fix' => $issue['suggested_fix'],
                ], $report['issues']),
                'instance' => $this->permissions->isOwnerSuperAdmin($actor->person) ? $this->instanceStatus() : null,
            ],
            'next_cursor' => $offset + $limit < $report['error_count'] + $report['warning_count']
                ? Crypt::encryptString(json_encode(['health', $actor->key->id, $offset + $limit], JSON_THROW_ON_ERROR))
                : null,
        ];
    }

    /**
     * @return array{activity: array<string, mixed>, next_cursor: string|null}
     *
     * @throws ContractException
     */
    public function activity(McpReviewActorData $actor, int $limit, ?string $cursor, ?string $logName, ?string $event, ?CarbonImmutable $since): array
    {
        // The Activity page asks the same: an owner who can manage everything in the organisation.
        if (! $this->access->asPerson($actor, fn (PerimeterData $perimeter): bool => $this->perimeters->allowsUnrestrictedScope($perimeter, BrainResourceRegistryService::MANAGE))) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The activity log needs an owner without visibility limits.');
        }

        $organisationId = $actor->personPerimeter->scopeId;
        $since ??= CarbonImmutable::now('UTC')->subDays(self::DEFAULT_ACTIVITY_DAYS);
        // The credential's own limit, from its live grants. A connected app never reads above Internal.
        $isPartial = ! $this->perimeters->allowsUnrestrictedScope($actor->keyPerimeter, BrainResourceRegistryService::READ);
        $entries = static fn (): Builder => Activity::query()->forOrganisation($organisationId)
            ->when($isPartial, static fn (Builder $query) => $query->where(static fn (Builder $structural) => $structural
                ->whereIn('event', self::STRUCTURAL_EVENTS)
                ->orWhere(static fn (Builder $records) => $records->whereIn('event', self::RECORD_EVENTS)->whereIn('subject_type', self::structuralRecordTypes()))));
        $last = $cursor === null ? null : $entries()->where('public_id', $cursor)->toBase()->first(['id', 'created_at']);

        if ($cursor !== null && $last === null) {
            throw $this->invalidCursor();
        }

        // Ordered by the (organisation_id, created_at) index, so the period bounds every read. Only the
        // two codes leave the JSON column, never the rest of it.
        $rows = $entries()
            ->where('created_at', '>=', $since->utc())
            ->when($logName !== null, static fn (Builder $query) => $query->where('log_name', $logName))
            ->when($event !== null, static fn (Builder $query) => $query->where('event', $event))
            ->when($last, static fn (Builder $query, \stdClass $last) => $query->where('created_at', '<=', $last->created_at)
                ->where(static fn (Builder $older) => $older->where('created_at', '<', $last->created_at)->orWhere('id', '<', $last->id)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1)
            ->toBase()->get(['public_id', 'log_name', 'event', 'causer_type', 'causer_id', 'subject_type', 'subject_id', 'created_at',
                'properties->tool as tool', 'properties->outcome as outcome']);
        $page = $rows->take($limit);
        $userType = (new User)->getMorphClass();
        $userIds = User::withTrashed()->whereIn('id', [
            ...$page->where('causer_type', $userType)->pluck('causer_id')->all(),
            ...$page->where('subject_type', $userType)->pluck('subject_id')->all(),
        ])->pluck('public_id', 'id');
        $publicId = static fn (?string $type, int|string|null $id): ?string => match (true) {
            $id === null => null,
            $type === $userType => $userIds[$id] ?? null,
            default => Str::isUuid((string) $id) ? (string) $id : null,
        };
        $type = static fn (?string $class): ?string => $class === null ? null : Str::snake(class_basename($class));

        return [
            'activity' => [
                'since' => $since->utc()->toIso8601String(),
                'is_partial' => $isPartial,
                'entries' => array_values($page->map(static fn (\stdClass $entry): array => [
                    'id' => $entry->public_id,
                    'at' => CarbonImmutable::parse($entry->created_at, 'UTC')->toIso8601String(),
                    'log' => self::code($entry->log_name),
                    'event' => self::code($entry->event),
                    'actor_type' => $type($entry->causer_type),
                    'actor_id' => $publicId($entry->causer_type, $entry->causer_id),
                    'subject_type' => $type($entry->subject_type),
                    'subject_id' => $publicId($entry->subject_type, $entry->subject_id),
                    'tool' => self::code($entry->tool),
                    'outcome' => self::code($entry->outcome),
                ])->all()),
            ],
            'next_cursor' => $rows->count() > $limit ? $rows->get($limit - 1)?->public_id : null,
        ];
    }

    /**
     * What became of a set that instituta_admin_prepare made. Only the key that prepared it reads it back.
     *
     * @return array{decision_set: array<string, mixed>, next_cursor: null}
     *
     * @throws ContractException
     */
    public function decisionSet(McpReviewActorData $actor, string $setId): array
    {
        $set = ReviewDecisionSet::query()->useWritePdo()->where('api_key_id', $actor->key->id)->where('user_id', $actor->person->id)
            ->where('purpose', ReviewDecisionPurposeEnum::Admin)->find(Str::lower($setId))
            ?? throw new ContractException(ContractErrorCodeEnum::NotFound, 'No decision set with this ID was prepared with this key.');

        return ['decision_set' => app(ReviewDecisionSetService::class)->changeResult($set), 'next_cursor' => null];
    }

    /**
     * Pages for what these tools never do: the person opens them.
     *
     * @return array<string, string>
     */
    public function links(): array
    {
        return [
            'clients' => route('clients.index'),
            'sources' => route('repositories.index'),
            'users' => route('users.index'),
            'invitations' => route('invitations.index'),
            'roles' => route('roles.index'),
            'settings' => route('instance.edit'),
            'api_keys' => route('api-keys.index'),
            'activity' => route('activity.index'),
        ];
    }

    /**
     * Reads as whichever of the credential and its creator sees less. Both cover the whole
     * organisation, so only the visibility limit can differ.
     *
     * @template TResult
     *
     * @param  Closure(PerimeterData): TResult  $read
     * @return TResult
     */
    public function readNarrowest(McpReviewActorData $actor, Closure $read): mixed
    {
        $personLevel = $actor->personPerimeter->maxVisibility;
        $keyLevel = $actor->keyPerimeter->maxVisibility;

        return $keyLevel === $personLevel || in_array($keyLevel, $personLevel->widerLevels(), true)
            ? $read($actor->keyPerimeter)
            // An agent reads here, so personal data stays out as it does for the credential.
            : $this->access->asPerson($actor, static fn (PerimeterData $perimeter): mixed => $read($perimeter->forAgent()));
    }

    /**
     * @param  Collection<int, BrainGrantData>  $grants
     * @return list<array{role: string, scope_type: string, scope_id: string, max_visibility: string, is_limited: bool, is_from_group: bool}>
     */
    private function brainAccess(User $person, Collection $grants): array
    {
        // Group grants reach a person only through their seat in the organisation.
        if ($person->principals->isEmpty()) {
            return [];
        }

        return array_values($grants
            ->filter(static fn (BrainGrantData $grant): bool => ($grant->subjectKind === GrantSubjectEnum::Principal ? $person->principals : $person->groups)
                ->contains(static fn (Model $holder): bool => (string) $holder->getKey() === (string) $grant->subjectId))
            ->map(static fn (BrainGrantData $grant): array => [
                'role' => $grant->role->value,
                'scope_type' => $grant->scopeType->value,
                'scope_id' => $grant->scopeId,
                'max_visibility' => $grant->visibility->value,
                'is_limited' => $grant->areas !== [] || $grant->pathPrefixes !== [],
                'is_from_group' => $grant->subjectKind !== GrantSubjectEnum::Principal,
            ])->all());
    }

    /** @return list<array{name: string, is_built_in: bool, is_assignable: bool, permissions: list<string>}> */
    private function roles(User $person): array
    {
        $assignable = $this->permissions->isOwnerSuperAdmin($person) ? null : app(RoleGrantService::class)->grantableRoles($person)->modelKeys();

        return array_values(Role::query()->visibleTo($person)->with('permissions:id,name')->orderBy('name')->orderBy('id')->limit(self::MAX_ROLES)->get()
            ->map(static fn (Role $role): array => [
                'name' => $role->name,
                'is_built_in' => RoleEnum::tryFrom($role->name) !== null,
                'is_assignable' => $role->name !== RoleEnum::SuperAdmin->value && ($assignable === null || in_array($role->id, $assignable, true)),
                'permissions' => array_values($role->permissions->map(static fn (Permission $permission): string => $permission->name)->sort()->all()),
            ])->all());
    }

    /**
     * The lesson settings of a product, or the defaults of a client or the organisation.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ContractException
     */
    private function lessonSettings(McpReviewActorData $actor, ScopeTypeEnum $scopeType, string $scopeId): array
    {
        $lessons = app(AgentLessonSettingsService::class);
        $scope = $this->access->asPerson($actor, fn (PerimeterData $perimeter): Organisation|Company|Product|null => match ($scopeType) {
            ScopeTypeEnum::Organisation => Organisation::query()->whereKey($perimeter->scopeId)->whereKey($scopeId)->first(),
            ScopeTypeEnum::Company => $this->perimeters->restrict(Company::query(), $perimeter)->whereKey($scopeId)->first(),
            ScopeTypeEnum::Product => $this->perimeters->restrict(Product::query(), $perimeter)->whereKey($scopeId)->first(),
        });

        if ($scope === null) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'No client or product with this ID. List them with view structure.');
        }

        $page = route('agent-lessons.edit', $scopeId);
        $overrides = $lessons->overridesBelow($scope)->countBy('key');

        return array_values(array_map(fn (array $setting): array => [
            ...$this->setting($setting['key'], $scopeType === ScopeTypeEnum::Company ? 'client' : $scopeType->value, $setting['value'], true, null, $page),
            'is_inherited' => $setting['is_inherited'],
            'override_count' => $overrides[$setting['key']] ?? 0,
        ], $lessons->resolve($scope)));
    }

    /** @return array{key: string, scope: string, value: mixed, is_set: bool, entry_count: int|null, change_via: string, page_url: string} */
    private function setting(string $key, string $scope, mixed $value, bool $isSet, ?int $entryCount, string $pageUrl): array
    {
        return [
            'key' => $key,
            'scope' => $scope,
            'value' => $value,
            'is_set' => $isSet,
            'entry_count' => $entryCount,
            // The person's own rights and, for retention, the direction still decide.
            'change_via' => in_array($key, ApplyMcpSettingsChangeAction::keys(), true) ? 'mcp' : 'web',
            'page_url' => $pageUrl,
        ];
    }

    private static function isSet(mixed $value): bool
    {
        return ! in_array($value, [null, '', []], true);
    }

    /** @return array<string, mixed>|null */
    private function instanceStatus(): ?array
    {
        $snapshot = app(InstanceHealthService::class)->snapshot();

        return $snapshot === null ? null : [
            'status' => $snapshot['status'],
            'queue' => ['status' => $snapshot['queue']['status'], 'pending' => $snapshot['queue']['pending'], 'failed' => $snapshot['queue']['failed']],
            'scheduler' => ['status' => $snapshot['scheduler']['status'], 'last_run_at' => $snapshot['scheduler']['lastRunAt']],
            'database' => ['status' => $snapshot['database']['status']],
            'cache' => ['status' => $snapshot['cache']['status']],
            'disk' => ['status' => $snapshot['disk']['status'], 'used_percent' => $snapshot['disk']['usedPercent']],
        ];
    }

    /** @throws ContractException */
    private function requirePermission(McpReviewActorData $actor, PermissionEnum $permission): void
    {
        if (! $this->permissions->isWithinOwnerCeiling($actor->person, $permission)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key needs the permission '.$permission->value.'.');
        }
    }

    /**
     * @param  Builder<covariant Model>  $candidates
     * @return list<string>
     */
    private function ids(Builder $candidates): array
    {
        return array_values($candidates->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    private function invalidCursor(): ContractException
    {
        return new ContractException(ContractErrorCodeEnum::ValidationFailed, 'Invalid value for cursor. Send next_cursor of the previous page with the same view.');
    }

    /** @return list<string> */
    private static function structuralRecordTypes(): array
    {
        return array_map(static fn (string $model): string => (new $model)->getMorphClass(), self::STRUCTURAL_RECORDS);
    }

    private static function code(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::CODE_PATTERN, $value) === 1 ? $value : null;
    }
}
