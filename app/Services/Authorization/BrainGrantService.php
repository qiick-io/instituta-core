<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Models\Principal;
use App\Models\User;
use App\Models\UserGroup;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\PerimeterActorData;
use Qiick\Access\Data\ResourceGrantInventoryData;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\ResourceGrantInventoryService;
use Qiick\Access\Resources\ResourceRegistryService;

/** Reads the display contract for stored grants without aggregating record authority. */
final readonly class BrainGrantService
{
    public function __construct(private ResourceGrantInventoryService $inventory) {}

    /** @return Collection<int, BrainGrantData> */
    public function availableFor(Principal $principal): Collection
    {
        $grants = BrainAuthorizationMemoService::remember(
            ['available-grants', $principal->id, $principal->organisation_id, $principal->user_id],
            fn (): Collection => $this->resolveAvailable($principal),
        );

        // Callers may filter or transform their collection in place.
        return clone $grants;
    }

    /** @return Collection<int, BrainGrantData> */
    private function resolveAvailable(Principal $principal): Collection
    {
        $organisationId = $principal->organisation_id;

        if ($organisationId === null) {
            return collect();
        }

        $actor = new PerimeterActorData($principal->id, $organisationId, 'web');

        $grants = $this->inventory->forEffectiveActor($actor, BrainResourceRegistryService::RESOURCE, now('UTC')->toDateTimeImmutable())
            ->filter(static fn (ResourceGrantInventoryData $row): bool => $row->grant->bundleVersion === 1);
        $relationalGrantIds = $grants->filter(static fn (ResourceGrantInventoryData $row): bool => in_array(
            $row->grant->subjectKind, [GrantSubjectEnum::Group, GrantSubjectEnum::Role], true,
        ))->pluck('publicId');

        // The inventory exposes UUIDs. The product uses local group and role keys in its grant DTO.
        // Read only those keys so the inventory remains the source of the selected grants and predicates.
        $localSubjects = $relationalGrantIds->isEmpty() ? collect() : DB::table('resource_grants')->useWritePdo()
            ->where('organisation_id', $organisationId)->whereIn('public_id', $relationalGrantIds)
            ->get(['public_id', 'user_group_id', 'role_id'])->keyBy('public_id');

        return $grants->map(static fn (ResourceGrantInventoryData $row): BrainGrantData => self::displayGrant(
            (string) $row->grant->scope->publicId,
            $row->grant->scope->kind,
            $row->grant->actionKey,
            $row->grant->constraints,
            $row->grant->expiresAt,
            $row->publicId,
            $row->grant->subjectKind,
            match ($row->grant->subjectKind) {
                GrantSubjectEnum::Group => $localSubjects->get($row->publicId)?->user_group_id,
                GrantSubjectEnum::Role => $localSubjects->get($row->publicId)?->role_id,
                default => $row->grant->subject,
            },
        ))->values();
    }

    /** @return Collection<int, BrainGrantData> */
    public function forGroup(UserGroup $group): Collection
    {
        return $this->display($this->active($group->organisation_id)
            ->where('subject_kind', 'group')->where('user_group_id', $group->id));
    }

    /**
     * The live grants these principals and groups hold themselves, in one query.
     *
     * @param  list<string>  $principalIds
     * @param  list<int>  $groupIds
     * @return Collection<int, BrainGrantData>
     */
    public function heldBy(string $organisationId, array $principalIds, array $groupIds): Collection
    {
        return $this->display($this->active($organisationId)->where(static fn (Builder $subjects): Builder => $subjects
            ->whereIn('grants.principal_id', $principalIds)->orWhereIn('grants.user_group_id', $groupIds)));
    }

    /**
     * Every live grant of people, agents and groups. A credential ceiling only narrows its owner's
     * grants, so it is not an audience of its own.
     *
     * @return Collection<int, BrainGrantData>
     */
    public function audienceIn(string $organisationId): Collection
    {
        return $this->display($this->active($organisationId)
            ->whereNotExists(static fn (Builder $ceilings): Builder => $ceilings->selectRaw('1')->from('api_keys')
                ->whereColumn('api_keys.ceiling_principal_id', 'grants.principal_id')));
    }

    /** @return Collection<int, BrainGrantData> */
    public function covering(Principal $principal, ScopeTypeEnum $scopeType, string $scopeId): Collection
    {
        return $this->availableFor($principal)->filter(static fn (BrainGrantData $grant): bool => (
            $grant->scopeType === $scopeType && $grant->scopeId === $scopeId
            || $grant->scopeType === ScopeTypeEnum::Organisation && $grant->role === RoleEnum::Owner
        ))->values();
    }

    /**
     * Prefer a grant whose limits have no strict superset. The covering grants arrive
     * in insertion order, so equally broad or incomparable grants resolve to the oldest.
     *
     * @param  Collection<int, BrainGrantData>  $covering
     */
    public function preferredOwnerGrant(Collection $covering): ?BrainGrantData
    {
        $owners = $covering->filter(static fn (BrainGrantData $grant): bool => $grant->role === RoleEnum::Owner);

        return $owners->first(static fn (BrainGrantData $candidate): bool => ! $owners->contains(
            static fn (BrainGrantData $other): bool => $other->coversLimitsOf($candidate) && ! $candidate->coversLimitsOf($other),
        ));
    }

    public function directScopeGrant(Principal $principal, ScopeTypeEnum $scopeType, string $scopeId): ?BrainGrantData
    {
        return $this->display($this->active($principal->organisation_id)->where('subject_kind', 'principal')
            ->where('principal_id', $principal->id)->where('scope_public_id', $scopeId)
            ->where('scope_kind', WriteBrainGrantAction::scopeKind($scopeType)))
            ->first();
    }

    public function isOwnerEquivalent(Principal $ceiling): bool
    {
        return DB::table('resource_grants')->useWritePdo()->where('principal_id', $ceiling->id)
            ->where('organisation_id', $ceiling->organisation_id)->where('resource_type', ResourceRegistryService::OWNER_EQUIVALENT)
            ->where('effect', 'allow')->whereNull('revoked_at')
            ->where(fn (Builder $window): Builder => $window->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $window): Builder => $window->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
    }

    /**
     * Leaves out people who cannot be owners in the organisation. It only narrows a list before the
     * full check: it ignores validity windows, provenance and the scope of the grant.
     *
     * @param  EloquentBuilder<User>  $users
     */
    public function whereMayOwn(EloquentBuilder $users, string $organisationId): void
    {
        $owners = static fn (): Builder => DB::table('resource_grants')->where('organisation_id', $organisationId)
            ->where('resource_type', BrainResourceRegistryService::RESOURCE)->where('action_key', RoleEnum::Owner->value)
            ->where('effect', 'allow')->whereNull('revoked_at');

        // A grant to a role or an audience can reach anyone, so then nobody is left out.
        if ($owners()->whereNotIn('subject_kind', [GrantSubjectEnum::Principal->value, GrantSubjectEnum::Group->value])->exists()) {
            return;
        }

        $users->where(static fn (EloquentBuilder $people): EloquentBuilder => $people
            ->whereIn('users.id', DB::table('principals')->select('user_id')->where('organisation_id', $organisationId)
                ->whereNotNull('user_id')->whereIn('id', $owners()->whereNotNull('principal_id')->select('principal_id')))
            ->orWhereIn('users.id', DB::table('user_group_user')->select('user_id')
                ->whereIn('user_group_id', $owners()->whereNotNull('user_group_id')->select('user_group_id'))));
    }

    private function active(?string $organisationId): Builder
    {
        return DB::table('resource_grants as grants')->useWritePdo()->where('organisation_id', $organisationId)
            ->where('resource_type', BrainResourceRegistryService::RESOURCE)
            ->where('action_kind', 'bundle')->where('action_version', 1)->where('effect', 'allow')
            ->where('schema_version', 1)->whereNull('revoked_at')
            ->where(fn (Builder $window): Builder => $window->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $window): Builder => $window->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    /** @return Collection<int, BrainGrantData> */
    private function display(Builder $grants): Collection
    {
        return $grants->orderBy('id')->get()->map(static function (object $grant): BrainGrantData {
            $constraints = json_decode((string) $grant->constraints, true, flags: JSON_THROW_ON_ERROR);
            $subjectKind = GrantSubjectEnum::from((string) $grant->subject_kind);

            return self::displayGrant(
                (string) $grant->scope_public_id,
                (string) $grant->scope_kind,
                (string) $grant->action_key,
                $constraints,
                $grant->expires_at === null ? null : new DateTimeImmutable((string) $grant->expires_at),
                (string) $grant->public_id,
                $subjectKind,
                match ($subjectKind) {
                    GrantSubjectEnum::Principal => $grant->principal_id,
                    GrantSubjectEnum::Group => $grant->user_group_id,
                    GrantSubjectEnum::Role => $grant->role_id,
                    GrantSubjectEnum::Audience => $grant->audience,
                },
            );
        });
    }

    /** @param array<string, mixed> $constraints */
    private static function displayGrant(string $scopeId, string $scopeKind, string $action, array $constraints, ?DateTimeImmutable $expiresAt, string $publicId, GrantSubjectEnum $subjectKind, int|string|null $subjectId): BrainGrantData
    {
        $branches = $constraints['access.any-of'] ?? [$constraints];
        $firstBranch = $branches[0];

        return new BrainGrantData(
            $scopeId,
            ScopeTypeEnum::from(strtok($scopeKind, '-') ?: ''),
            RoleEnum::from($action),
            VisibilityEnum::from($firstBranch[BrainResourceRegistryService::VISIBILITY]['level']),
            $firstBranch[BrainResourceRegistryService::AREAS]['values'] ?? [],
            array_column(array_column($branches, BrainResourceRegistryService::PATH_PREFIXES), 'value'),
            $expiresAt,
            $publicId,
            $subjectKind,
            $subjectId,
        );
    }
}
