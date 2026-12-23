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
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\PerimeterSubjectsService;
use Qiick\Access\Resources\ResourceRegistryService;

/** Reads the display contract for stored grants without aggregating record authority. */
final readonly class BrainGrantService
{
    public function __construct(private PerimeterSubjectsService $subjects) {}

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

        $grants = $this->active($organisationId);
        $instant = now('UTC')->format('Y-m-d H:i:s');

        if ($this->subjects->chain(DB::connection(), $principal->id, $organisationId, $instant) === []) {
            return collect();
        }

        $actor = new PerimeterActorData($principal->id, $organisationId, 'web');
        $this->subjects->apply($grants, $actor, $principal->id, $principal->user_id, $instant, 'grants');
        $this->subjects->provenance($grants, $principal->id, $organisationId, 'grants');

        return $this->display($grants);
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
            $branches = $constraints['access.any-of'] ?? [$constraints];
            $firstBranch = $branches[0];
            $paths = array_column(array_column($branches, BrainResourceRegistryService::PATH_PREFIXES), 'value');
            $subjectKind = GrantSubjectEnum::from((string) $grant->subject_kind);

            return new BrainGrantData(
                (string) $grant->scope_public_id,
                ScopeTypeEnum::from(strtok((string) $grant->scope_kind, '-') ?: ''),
                RoleEnum::from((string) $grant->action_key),
                VisibilityEnum::from($firstBranch[BrainResourceRegistryService::VISIBILITY]['level']),
                $firstBranch[BrainResourceRegistryService::AREAS]['values'] ?? [],
                $paths,
                $grant->expires_at === null ? null : new DateTimeImmutable((string) $grant->expires_at),
                (string) $grant->public_id,
                $subjectKind,
                $grant->{$subjectKind->column()},
            );
        });
    }
}
