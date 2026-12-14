<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\McpSourceActorData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Enums\SourceProviderEnum;
use App\Exceptions\ContractException;
use App\Models\ApiKey;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\ActivityEventLoggerService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\CredentialLockService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SourceTrustService;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * Authorises and reads MCP source management. A call needs the key's sources scope, and every
 * decision also runs as the person who created the key, with their current grants and permissions,
 * so the key never does more than that person could do in the web UI today.
 */
final readonly class McpSourceManagementService
{
    private const array VISIBILITY_RANK = ['public' => 0, 'internal' => 1, 'restricted' => 2];

    private const int RATE_LIMIT_DECAY_SECONDS = 60;

    private const int RATE_LIMIT_LOCK_SECONDS = 5;

    private const int RATE_LIMIT_LOCK_WAIT_SECONDS = 3;

    public function __construct(
        private BrainRequestScopeService $scopes,
        private BrainPerimeterQueryService $perimeters,
        private BrainPerimeterActorResolverService $resolver,
    ) {}

    /**
     * Resolves the key and its creator for one call. Nothing is cached between calls.
     *
     * @throws ContractException
     */
    public function actor(ApiKey $key, PerimeterData $keyPerimeter, ApiKeyScopeEnum $scope): McpSourceActorData
    {
        // Connected apps (OAuth grants) never manage sources, whatever their stored scopes say.
        if (! $key->hasScope($scope) || $key->oauth_client_id !== null || $key->credential_kind !== CredentialKindEnum::ApiKey->value) {
            throw new ContractException(ContractErrorCodeEnum::AbilityMissing, 'Scope '.$scope->value.' on an API key is required.');
        }

        $person = $key->created_by === null ? null : User::query()->useWritePdo()->find($key->created_by);
        $principal = $person === null || ! $person->is_active ? null : $person->principals()->useWritePdo()->active()
            ->where('type', Principal::HUMAN_TYPE)->where('organisation_id', $key->organisation_id)->first();
        $personPerimeter = $principal === null ? null : $this->scopes->forScope($principal, $keyPerimeter->scopeType, $keyPerimeter->scopeId);

        if ($person === null || $personPerimeter === null) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key no longer has access to this scope.');
        }

        $canManage = $keyPerimeter->role === RoleEnum::Owner && $personPerimeter->role === RoleEnum::Owner;

        if ($scope === ApiKeyScopeEnum::SourcesWrite && ! $canManage) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Managing sources needs the owner role on the key and on the person who created it.');
        }

        // A sync or a setting applies to every file of a source, so a key or person limited to some
        // areas or folders could reach content outside their grant.
        if ($scope === ApiKeyScopeEnum::SourcesWrite && ! ($this->isWholeScope($keyPerimeter) && $this->isWholeScope($personPerimeter))) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'Managing sources needs access to the whole scope, without area or folder limits, on the key and on the person who created it.');
        }

        return new McpSourceActorData($key, $keyPerimeter, $person, $personPerimeter, $canManage);
    }

    /**
     * Runs a policy check or write as the key's creator, so perimeter queries use their grants.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function asPerson(McpSourceActorData $actor, Closure $callback): mixed
    {
        return $this->resolver->forRecipient($actor->person, $callback);
    }

    public function allows(McpSourceActorData $actor, string $ability, mixed $arguments): bool
    {
        return $this->asPerson($actor, static fn (): bool => Gate::forUser($actor->person)->allows($ability, $arguments));
    }

    /**
     * A source inside the key's perimeter that the key's creator may manage. Call it inside the write
     * transaction: the row stays locked, so the checked source is the one that changes.
     *
     * @throws ContractException
     */
    public function manageableSource(McpSourceActorData $actor, mixed $sourceId, bool $allowsNativePolicy = false): Source
    {
        $this->lockActorCredential($actor);
        // Resolved in the key's organisation and perimeter first, so no other tenant's row is ever locked.
        $candidate = is_string($sourceId) && Str::isUuid($sourceId)
            ? $this->perimeters->restrict(Source::query()->useWritePdo(), $actor->keyPerimeter)
                ->where('organisation_id', $actor->key->organisation_id)->whereKey($sourceId)->first()
            : null;
        // Then the base row, by a locking read: the perimeter read above can come from InnoDB's snapshot,
        // which predates the lock waits, so it may show a source erased or moved meanwhile.
        $source = $candidate === null ? null
            : Source::query()->useWritePdo()->where('organisation_id', $actor->key->organisation_id)->whereKey($candidate->id)->lockForUpdate()->first();

        if ($source === null || ! $this->hasSameEligibility($candidate, $source)) {
            throw new ContractException(ContractErrorCodeEnum::NotFound, 'No source with this source_id in the key\'s perimeter. List them with instituta_sources.');
        }

        if (! ($allowsNativePolicy && $source->provider === SourceProviderEnum::Native) && ! $this->allows($actor, 'update', $source)) {
            throw new ContractException(ContractErrorCodeEnum::Forbidden, 'The person who created this key cannot manage this source.');
        }

        return $source;
    }

    /**
     * The columns the source perimeter reads (BrainPerimeterViewsService: organisation, company, product,
     * folder, visibility) are unchanged between the perimeter read and the locked row. Anything else
     * means the source moved while this call waited: refused, never authorised on the older state.
     */
    private function hasSameEligibility(Source $candidate, Source $locked): bool
    {
        foreach (['organisation_id', 'company_id', 'product_id', 'path', 'default_visibility'] as $column) {
            if ($candidate->getRawOriginal($column) !== $locked->getRawOriginal($column)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The key's owner chain, the key, then the organisation row, before the source: the order client
     * offboarding takes them in (CredentialLockService), so neither waits on the other in a cycle. The
     * policy request insert references the key and the organisation, whose foreign key checks would
     * otherwise lock them after the source. Judged on the locked rows: a key revoked or an owner
     * deactivated meanwhile writes nothing.
     *
     * @throws ContractException
     */
    private function lockActorCredential(McpSourceActorData $actor): void
    {
        $locks = app(CredentialLockService::class);
        $locked = $locks->lock($locks->ownerChain($actor->key->owner_principal_id), [$actor->key->id]);
        $key = $locked['keys']->get($actor->key->id);

        if ($key === null || $key->revoked_at !== null || $key->expires_at?->isPast() || ! $locks->isChainActive($key->owner_principal_id, $locked['principals'])) {
            throw new ContractException(ContractErrorCodeEnum::Unauthenticated, 'API key has been revoked.');
        }

        Organisation::query()->useWritePdo()->whereKey($key->organisation_id)->sharedLock()->first();
    }

    /** @throws ContractException */
    public function hitWriteLimit(McpSourceActorData $actor): void
    {
        $key = 'mcp-source-write:'.$actor->key->id;

        try {
            // The check and the hit run under one shared lock, so no cache store can interleave
            // concurrent reservations or reset a window another call already counted in.
            $isAdmitted = Cache::lock($key.':reservation', self::RATE_LIMIT_LOCK_SECONDS)->block(self::RATE_LIMIT_LOCK_WAIT_SECONDS, static function () use ($key): bool {
                if (RateLimiter::tooManyAttempts($key, AppServiceProvider::SOURCE_SYNC_REQUESTS_PER_MINUTE)) {
                    return false;
                }

                RateLimiter::hit($key, self::RATE_LIMIT_DECAY_SECONDS);

                return true;
            });
        } catch (LockTimeoutException) {
            $isAdmitted = false;
        }

        if (! $isAdmitted) {
            throw new ContractException(ContractErrorCodeEnum::RateLimited, 'Too many source changes. Retry in '.max(1, RateLimiter::availableIn($key)).' seconds.');
        }
    }

    /**
     * Whether a pending request's key could still ask for it now: usable, with sources:write, in
     * the source's organisation, with a creator who still has the owner role on the whole scope, and
     * with the source still inside the key's perimeter and visibility limit and manageable by the creator.
     */
    public function requesterStillAuthorised(?ApiKey $key, Source $source): bool
    {
        if ($key === null || $key->revoked_at !== null || ($key->expires_at !== null && $key->expires_at->isPast()) || $key->organisation_id !== $source->organisation_id) {
            return false;
        }

        try {
            $actor = $this->actor($key, $this->scopes->fromApiKey($key), ApiKeyScopeEnum::SourcesWrite);
        } catch (ContractException|InvalidArgumentException) {
            return false;
        }

        // The same source checks as a new request, evaluated for the requesting key, not the caller.
        $isInKeyPerimeter = $this->resolver->forConsoleCredential($key, fn (): bool => $this->perimeters
            ->restrict(Source::query()->useWritePdo(), $actor->keyPerimeter)->whereKey($source->id)->exists());

        if ($source->provider === SourceProviderEnum::Native) {
            return $isInKeyPerimeter && $actor->personPerimeter->scopeType === $source->scope_type
                && $actor->personPerimeter->scopeId === $source->scopeId();
        }

        return $isInKeyPerimeter
            && $this->mayGrantVisibility($actor, $source->default_visibility)
            && $this->allows($actor, 'update', $source);
    }

    private function isWholeScope(PerimeterData $perimeter): bool
    {
        return $perimeter->areas === [] && $perimeter->pathPrefixes === [];
    }

    /** Whether both the key and its creator may see entries with this visibility. */
    public function mayGrantVisibility(McpSourceActorData $actor, VisibilityEnum $visibility): bool
    {
        $rank = self::VISIBILITY_RANK[$visibility->value];

        return $rank <= self::VISIBILITY_RANK[$actor->keyPerimeter->maxVisibility->value]
            && $rank <= self::VISIBILITY_RANK[$actor->personPerimeter->maxVisibility->value];
    }

    /**
     * An allowlisted status view of the sources in the key's perimeter: ids, enums, hosts, times and
     * counts. Names, locations, raw reports and messages stay in the web UI, because a person may
     * have typed a secret into any free-text field.
     *
     * @return list<array<string, mixed>>
     */
    public function sources(McpSourceActorData $actor, ?string $sourceId = null): array
    {
        $trust = app(SourceTrustService::class);
        // Counts cover the whole source, so a key limited to some areas, folders or visibility does not get them (#334).
        $canReadReports = $this->perimeters->allowsUnrestrictedScope($actor->keyPerimeter, BrainResourceRegistryService::READ);
        $sources = $this->perimeters->restrict(Source::query()->useWritePdo(), $actor->keyPerimeter)
            ->when($sourceId !== null, static fn (Builder $query) => $query->whereKey($sourceId))
            ->orderBy('name')->orderBy('id')->get();
        $requests = SourcePolicyRequest::query()->with('apiKey.principal')->whereIn('source_id', $sources->modelKeys())->get()->groupBy('source_id');

        return array_values($sources->map(fn (Source $source): array => [
            'id' => $source->id,
            'provider' => $source->provider->value,
            'host' => $source->remote_url === null ? null : parse_url($source->remote_url, PHP_URL_HOST),
            'adapter' => $source->adapter->value,
            'default_visibility' => $source->default_visibility->value,
            'sync_interval_minutes' => $source->sync_interval_minutes,
            'connection_id' => $source->git_credential_id,
            'sync_status' => $source->sync_status->value,
            'last_synced_at' => $source->last_synced_at?->toIso8601String(),
            'last_sync' => $this->reportStatus($source->last_sync_report, $canReadReports),
            ...$trust->state($source),
            'allows_personal_data' => $source->personal_data_consent_id !== null,
            'pending_requests' => $requests->get($source->id, collect())
                ->filter(static fn (SourcePolicyRequest $request): bool => $request->isEligibleFor($source))
                ->map(static fn (SourcePolicyRequest $request): array => [
                    'id' => $request->id,
                    'kind' => $request->kind,
                    'trust_level' => $request->trust_level?->value,
                    'allows_personal_data' => $request->allows_personal_data,
                    'requested_at' => $request->created_at?->toIso8601String(),
                ])->values()->all(),
            'manage_url' => $this->links($source->id)['source'],
        ])->all());
    }

    /**
     * Only a reason code, plus counts for a key that reads the whole scope: report messages and skipped
     * paths can quote file names and values.
     *
     * @param  array<string, mixed>|null  $report
     * @return array{reason: string|null, items_upserted: int|null, sections_upserted: int|null, issue_count: int|null, skipped_count: int|null}|null
     */
    private function reportStatus(?array $report, bool $canReadCounts): ?array
    {
        if ($report === null) {
            return null;
        }

        $reason = $report['reason'] ?? null;
        $count = static fn (string $key): ?int => $canReadCounts && is_int($report[$key] ?? null) ? $report[$key] : null;
        $size = static fn (string $key): ?int => $canReadCounts && is_array($report[$key] ?? null) ? count($report[$key]) : null;

        return [
            'reason' => is_string($reason) && preg_match('/\A[a-z_]{1,64}\z/', $reason) === 1 ? $reason : null,
            'items_upserted' => $count('items_upserted'),
            'sections_upserted' => $count('sections_upserted'),
            'issue_count' => $size('issues'),
            'skipped_count' => $size('skipped'),
        ];
    }

    /**
     * Usable connections for new sources by id and host, without names, secrets or hints. Only for
     * people who may add sources.
     *
     * @return list<array{id: string, host: string, kind: string, is_read_only: bool, expires_at: string}>
     */
    public function connections(McpSourceActorData $actor): array
    {
        [$organisationId] = app(PerimeterScopeColumnsService::class)->columnsFor($actor->keyPerimeter);

        if (! $actor->canManage || $organisationId === null) {
            return [];
        }

        return array_values(GitCredential::query()->active()->where('organisation_id', $organisationId)->orderBy('name')->get()
            ->map(static fn (GitCredential $credential): array => [
                'id' => $credential->id,
                'host' => $credential->host,
                'kind' => $credential->kind->value,
                'is_read_only' => $credential->is_read_only,
                'expires_at' => $credential->expires_at->toIso8601String(),
            ])->all());
    }

    /**
     * Pages a person opens for what MCP never does: new connections, secrets and confirmations.
     *
     * @return array{add_source: string, connections: string, source: string|null}
     */
    public function links(?string $sourceId = null): array
    {
        return [
            'add_source' => route('repositories.index', ['new' => 1]),
            'connections' => route('repositories.index', ['tab' => 'connections']),
            'source' => $sourceId === null ? null : route('repositories.index', ['edit' => $sourceId]),
        ];
    }

    /**
     * Audits an MCP source write with the key and the person it acts for. Never logs arguments.
     *
     * @param  array<string, mixed>  $properties
     */
    public function log(McpSourceActorData $actor, string $event, Source $source, array $properties = []): void
    {
        app(ActivityEventLoggerService::class)->log('sources', $event, $event, $source, $actor->person, [
            'organisation_id' => $source->organisation_id,
            'source_id' => $source->id,
            'api_key_id' => $actor->key->id,
            'channel' => 'mcp',
            ...$properties,
        ]);
    }
}
