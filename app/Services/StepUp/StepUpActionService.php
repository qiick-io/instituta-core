<?php

declare(strict_types=1);

namespace App\Services\StepUp;

use App\Brain\Enums\TrustLevelEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Company;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\Role;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Models\UserGroup;
use App\Rules\RecordIdRule;
use App\Services\AgentLessonService;
use App\Services\BrowserSessionService;
use App\Services\LessonReviewScopeService;
use App\Services\NativePublishingPolicyService;
use App\Services\ProposalQueryService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passkeys\Passkey;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\Access\Data\StepUpActionData;
use Qiick\Access\Enums\StepUpRequirementEnum as Requirement;
use Qiick\Access\StepUp\StepUpService;

/** Resolves assurance from named routes and binds each proof to the original action and draft. */
final class StepUpActionService
{
    /**
     * Pages and reads that reuse one confirmation for five minutes.
     *
     * @var list<string>
     */
    public const array RECENT = [
        'security.edit', 'profile.export', 'sessions.index', 'passkey.registration-options', 'clients.export.download',
    ];

    public const array RECENT_LESSONS = [
        'review.proposals.show', 'review.proposals.update', 'review.proposals.lesson.update',
        'review.proposals.lesson.end',
    ];

    /**
     * Writes and secret reads that consume a single-use proof bound to the submitted request.
     *
     * @var list<string>
     */
    public const array PROTECTED = [
        'profile.update', 'profile.destroy', 'user-password.update', 'sessions.destroy', 'sessions.destroy-others',
        'passkey.store', 'passkey.destroy', 'two-factor.enable', 'two-factor.confirm', 'two-factor.disable',
        'two-factor.qr-code', 'two-factor.secret-key', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
        'api-keys.store', 'api-keys.rotate', 'api-keys.destroy',
        'users.store', 'users.update', 'users.destroy', 'users.password-reset', 'users.sessions.destroy',
        'invitations.store', 'invitations.update',
        'groups.store', 'groups.update', 'groups.destroy', 'groups.restore', 'groups.force-delete', 'groups.bulk-actions',
        'roles.store', 'roles.update', 'roles.destroy', 'permissions.sync',
        'passport.authorizations.approve', 'mcp-oauth.admin.grants.destroy', 'mcp-oauth.connected-apps.destroy',
        'instance.integrations.mcp-oauth.update', 'instance.security.update',
        'sources.store', 'sources.move', 'repositories.trust.update', 'repositories.personal-data.update',
        'review.proposals.source-policy.update', 'review.proposals.publishing.update', 'review.decisions.confirm',
        // Only to approve a lesson. The rest of these routes reuses a recent confirmation or needs none.
        'review.proposals.update', 'review.proposals.lesson.update',
        'integrations.git-credentials.store', 'integrations.git-credentials.update', 'integrations.git-credentials.destroy',
        'repositories.store', 'repositories.update', 'repositories.destroy', 'sources.reconnect', 'sources.check-access',
        'clients.export.store', 'clients.export.erase', 'instance.mail.update', 'phones.store',
    ];

    public const string REUSABLE = 'recent';

    private const string CONTEXT = 'identity_confirmation.context.';

    public function __construct(
        private readonly StepUpAuthorizationService $authorization,
        private readonly SessionPerimeterService $sessions,
        private readonly NativePublishingPolicyService $publishing,
        private readonly SourceOnboardingConfirmationService $onboarding,
        private readonly BrowserSessionService $browserSessions,
        private readonly ProposalQueryService $proposals,
        private readonly LessonReviewScopeService $lessonScope,
    ) {}

    public function resolve(Request $request, User $user, ?string $reference): ?StepUpActionData
    {
        if ($reference === self::REUSABLE) {
            return $this->recent();
        }

        if ($reference !== null) {
            return $this->remembered($request, $user, $reference);
        }

        $name = $request->route()?->getName();
        if (in_array($name, [...self::RECENT, ...self::RECENT_LESSONS], true) && ! $this->approvesLesson($request)) {
            return $this->recent();
        }

        if (! in_array($name, self::PROTECTED, true) || ! $this->hasLiveBrowserSession($request, $user)
            || ! $this->requiresProof($request, $user) || ! $this->authorization->allowsRequest($request, $user)) {
            return null;
        }

        $parameters = [];
        foreach ($request->route()->parameters() as $key => $value) {
            $parameters[$key] = $value instanceof Model ? $this->boundState($value) : $value;
        }

        return new StepUpActionData(
            purpose: $name,
            fingerprint: hash_hmac('sha256', serialize([
                $user->id, $request->method(), $parameters,
                $this->normalise($request->except(['_token', '_method', 'typed_name', ...array_keys($request->allFiles())])),
                $this->policyRequestDigest($request),
                $this->submittedAccess($request),
            ]), Crypt::getKey()),
            requirement: $this->requirement($name, $request, $user),
            requiresSingleUse: true,
            typedName: match ($name) {
                'profile.destroy' => $user->name,
                'clients.export.erase' => $request->route('company') instanceof Company ? $request->route('company')->name : null,
                default => null,
            },
        );
    }

    /** A proof is needed only for the part of a route that is sensitive. */
    public function requiresProof(Request $request, User $user): bool
    {
        $source = $request->route('source');

        return match ($request->route()?->getName()) {
            'profile.update' => is_string($request->input('email')) && User::normaliseEmail($request->input('email')) !== $user->email,
            // The check that saved a credential already confirmed binding it. Trust and personal data are never covered.
            'sources.store' => $this->raisesTrust($request, null) || $request->boolean('allows_personal_data')
                || ($this->rebindsCredential($request, null) && ! $this->onboarding->coversBinding($request, $user)),
            // An access check that carries a token saves it as a Git credential once the token works.
            'sources.check-access' => $request->filled('secret') && ! $this->onboarding->coversCheck($request, $user),
            // Other source edits stay unprompted: only the credential a source reads with is confirmed.
            'repositories.store' => $this->rebindsCredential($request, null),
            'repositories.update', 'sources.reconnect' => $source instanceof Source && $this->rebindsCredential($request, $source),
            'repositories.trust.update' => $source instanceof Source && $this->raisesTrust($request, $source),
            'repositories.personal-data.update' => $request->boolean('allows_personal_data'),
            'review.proposals.publishing.update' => $this->removesFourEyes($request),
            // Nothing is left to confirm once a set was applied or expired: the page shows its result.
            'review.decisions.confirm' => ! $request->route('decisionSet') instanceof ReviewDecisionSet || $request->route('decisionSet')->isWaiting(),
            'review.proposals.update', 'review.proposals.lesson.update' => $this->approvesLesson($request),
            // Without a pending or confirmed enrollment there is no secret to protect: Fortify answers empty.
            'two-factor.qr-code', 'two-factor.secret-key' => $user->two_factor_secret !== null,
            default => true,
        };
    }

    /** Whether the request lets agents receive a lesson: its approval, or the renewed approval that resumes it. */
    public function approvesLesson(Request $request): bool
    {
        $name = $request->route()?->getName();
        if ($name === 'review.proposals.lesson.update') {
            return ! $request->boolean('is_suspended');
        }

        return $name === 'review.proposals.update' && $request->input('status') === ProposalStatusEnum::Accepted->value
            && $this->nativeLesson($request)?->action === ProposalActionEnum::Create;
    }

    /** The lesson proposal of the route, when the person can open it. */
    public function nativeLesson(Request $request): ?Proposal
    {
        $session = $this->sessions->optionalPerimeter($request);
        $id = (string) $request->route('proposal');
        $proposal = $session === null ? null : $this->proposals->findInPerimeter($this->lessonScope->forPage($session, $id), $id);

        return $proposal !== null && AgentLessonService::isReservedPath($proposal->path)
            && $proposal->source()->useWritePdo()->where('provider', SourceProviderEnum::Native)->exists() ? $proposal : null;
    }

    /**
     * The shared database cache keeps the draft reference available across sessions and replicas.
     * Encrypt the context because it can hold a name. The package issues and consumes the proof
     * separately once the person verifies in the browser applying the change.
     */
    public function remember(Request $request, User $user, StepUpActionData $action): string
    {
        $reference = bin2hex(random_bytes(24));
        Cache::store('database')->put($this->contextKey($user, $reference), Crypt::encrypt([
            'purpose' => $action->purpose,
            'fingerprint' => $action->fingerprint,
            'requirement' => $action->requirement->name,
            'typed_name' => $action->typedName,
            'expires' => now()->getTimestamp() + StepUpService::FRESHNESS,
            'pending' => $this->pendingConsentDigest($request),
        ]), StepUpService::FRESHNESS);

        return $reference;
    }

    /** A different browser of the same account can start its own verification. */
    private function contextKey(User $user, string $reference): string
    {
        return self::CONTEXT.hash_hmac('sha256', $user->id.'|'.$reference, Crypt::getKey());
    }

    /** The browser's opaque reference resolves to the action the server challenged, while it is still allowed. */
    private function remembered(Request $request, User $user, string $reference): ?StepUpActionData
    {
        if (preg_match('/\A[0-9a-f]{48}\z/D', $reference) !== 1) {
            return null;
        }

        $stored = Cache::store('database')->get($this->contextKey($user, $reference));
        $entry = is_string($stored) ? Crypt::decrypt($stored) : null;
        if (! is_array($entry) || $entry['expires'] <= now()->getTimestamp()
            || ! $this->authorization->allowsPurpose($entry['purpose'], $user)
            || ($entry['purpose'] === 'passport.authorizations.approve' && $entry['pending'] !== $this->pendingConsentDigest($request))) {
            return null;
        }

        $requirement = array_column(Requirement::cases(), null, 'name')[$entry['requirement']] ?? null;

        return $requirement === null ? null : new StepUpActionData(
            purpose: $entry['purpose'],
            fingerprint: $entry['fingerprint'],
            requirement: $requirement,
            requiresSingleUse: true,
            typedName: $entry['typed_name'],
        );
    }

    private function requirement(string $name, Request $request, User $user): Requirement
    {
        return match ($name) {
            'profile.update', 'profile.destroy', 'user-password.update',
            'sources.move', 'repositories.personal-data.update', 'repositories.destroy',
            'clients.export.erase', 'clients.export.store' => Requirement::StrongOrPasswordOnly,
            // Apply the local password-only exception from knowledge #178 to consent.
            'passport.authorizations.approve' => Requirement::StrongOrPasswordOnly,
            // Rules to follow need a passkey, or the password with an authenticator code. Other trust
            // and personal-data decisions keep working for local password-only accounts.
            'sources.store', 'repositories.trust.update', 'review.proposals.source-policy.update' => $this->promotesToAuthoritative($request)
                ? Requirement::Strong
                : Requirement::StrongOrPasswordOnly,
            'users.update' => $this->userUpdateRequirement($request, $user),
            'passkey.store' => $request->boolean('replace_lost_passkey') ? Requirement::ReplacePasskey : Requirement::FirstFactor,
            'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.secret-key' => Requirement::FirstFactor,
            'passkey.destroy', 'two-factor.disable', 'two-factor.recovery-codes', 'two-factor.regenerate-recovery-codes',
            // A registered phone learns when something waits, so a password alone cannot add one.
            'phones.store',
            // One confirmation can publish many changes, so a password alone is never enough.
            'mcp-oauth.admin.grants.destroy', 'users.sessions.destroy', 'review.decisions.confirm',
            // The same for a lesson approved on its own page, or the set could be avoided one by one.
            'review.proposals.update', 'review.proposals.lesson.update' => Requirement::Strong,
            default => Requirement::Recent,
        };
    }

    /** Changing another account's sign-in details, or one's own account, is as sensitive as the profile routes. */
    private function userUpdateRequirement(Request $request, User $actor): Requirement
    {
        $target = $request->route('user');
        $email = $request->input('email');
        $changesCredentials = $request->filled('password')
            || ($target instanceof User && is_string($email) && User::normaliseEmail($email) !== $target->email);

        return ($target instanceof User && $target->is($actor)) || $changesCredentials
            ? Requirement::StrongOrPasswordOnly
            : Requirement::Recent;
    }

    /**
     * A person's own choice arrives in the form. A delegated request is read from the stored row,
     * so the submitted form cannot lower the assurance an agent's request needs.
     */
    private function promotesToAuthoritative(Request $request): bool
    {
        if ($request->input('trust_level') === TrustLevelEnum::Authoritative->value) {
            return true;
        }

        return Str::isUuid($request->input('policy_request_id'))
            && SourcePolicyRequest::query()->useWritePdo()->whereKey($request->input('policy_request_id'))
                ->where('trust_level', TrustLevelEnum::Authoritative->value)->exists();
    }

    /** Only the change that drops the second reviewer needs a proof: other rule edits stay unprompted. */
    private function removesFourEyes(Request $request): bool
    {
        $perimeter = $this->sessions->optionalPerimeter($request);
        $mode = $request->input('mode');

        return $perimeter !== null && $this->publishing->removesFourEyes($perimeter, is_string($mode) ? $mode : null, $request->boolean('four_eyes'));
    }

    /**
     * The stored state a proof stays bound to. A passkey updates its own counter and last use when
     * it confirms, so it is bound by identity. A role is bound with the permissions it grants.
     *
     * @return array<array-key, mixed>
     */
    private function boundState(Model $model): array
    {
        if ($model instanceof Passkey) {
            return [$model->getKey(), $model->getRawOriginal('user_id'), $model->getRawOriginal('credential_id')];
        }

        // What a group or a role grants is bound once for the whole request, by submittedAccess().
        return $model instanceof UserGroup ? [$model->getKey()] : $model->getRawOriginal();
    }

    /**
     * A locking read of this browser's session row. While the proof is consumed, a revocation of
     * the browser waits for the confirmed action, or the action finds the row gone and is refused.
     */
    public function hasLiveBrowserSession(Request $request, User $user): bool
    {
        // Only rows the database handler really writes can be read: other stores have none to lock.
        return ! $request->session()->getHandler() instanceof DatabaseSessionHandler
            || ! $this->browserSessions->isManageable() || DB::connection(config('session.connection'))
                ->table((string) config('session.table'))->where('id', $request->session()->getId())
                ->where('user_id', $user->id)->lockForUpdate()->exists();
    }

    /**
     * The groups and roles a request acts on, from its route and its form: a group or role of the
     * route, the roles a form names (`roles`) or gives a group (`role_ids`), the groups it seats a
     * person in (`group_ids`) or handles in bulk (`ids`).
     *
     * @return list<mixed>
     */
    private function submittedAccess(Request $request): array
    {
        $bound = collect($request->route()?->parameters() ?? []);
        $organisationId = getPermissionsTeamId();
        $target = $request->route('user');
        $groupPublicIds = array_values(array_filter(
            $request->array($request->routeIs('groups.bulk-actions') ? 'ids' : 'group_ids'),
            Str::isUuid(...),
        ));

        return $this->accessBinding(
            groupIds: $bound->whereInstanceOf(UserGroup::class)->map->getKey()->all(),
            roleIds: [
                ...$bound->whereInstanceOf(Role::class)->map->getKey()->all(),
                ...array_values(array_filter(array_map(RecordIdRule::parse(...), $request->array('role_ids')))),
            ],
            roleNames: array_values(array_filter((array) $request->input('roles', []), is_string(...))),
            organisationId: is_string($organisationId) ? $organisationId : null,
            // Replacing a person's seats also removes the ones the form leaves out, also when it submits none.
            seatsOf: $request->has('group_ids') && $target instanceof User ? $target : null,
            groupPublicIds: $groupPublicIds,
        );
    }

    /**
     * What the named groups and roles are and grant at this moment, read once per request under
     * locks in one fixed order, the one Role::lockDefinitions() and the group writers follow, so
     * no two of them hold these rows crosswise: the lock every group, membership and role writer
     * takes first, the group rows (also when trashed), the union of the roles those groups hold
     * and the roles the request names, the rows that give roles to groups, the roles' permissions,
     * the groups' Brain grants, and the members with the start and expiry that decide who has access.
     *
     * Submitted group UUIDs and current seats are resolved after the writers' lock, so the write
     * in the same transaction uses exactly the groups and seats that were confirmed.
     *
     * @param  array<array-key, mixed>  $groupIds
     * @param  array<array-key, mixed>  $roleIds
     * @param  list<string>  $roleNames
     * @param  list<string>  $groupPublicIds
     * @return list<mixed>
     */
    public function accessBinding(
        array $groupIds,
        array $roleIds = [],
        array $roleNames = [],
        ?string $organisationId = null,
        ?User $seatsOf = null,
        array $groupPublicIds = [],
    ): array {
        if ($groupIds === [] && $groupPublicIds === [] && $roleIds === [] && $roleNames === [] && $seatsOf === null) {
            return [];
        }

        // Also for a request that names only roles: the write that follows takes this lock too, and
        // taking it after the role rows would cross a group change that holds it and wants those rows.
        // The challenge is issued outside a transaction, where a lock would be released at once.
        if (DB::transactionLevel() > 0) {
            AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false);
        }

        if ($seatsOf !== null) {
            $groupIds = [...$groupIds, ...DB::table('user_group_user')->where('user_id', $seatsOf->id)->pluck('user_group_id')->all()];
        }

        // This lookup binds the proof. Per-entry form validation enforces organisation scope.
        $groups = UserGroup::withTrashed()
            ->where(fn ($query) => $query->whereIn('id', $groupIds)->orWhereIn('public_id', $groupPublicIds))
            ->orderBy('id')->lockForUpdate()->get();
        $groupIds = $groups->modelKeys();
        // Roles before the rows that give them to groups, as a role deletion takes them: it locks the
        // role and the database then removes those rows. Group roles only change under the lock above.
        $heldRoleIds = DB::table('user_group_role')->whereIn('user_group_id', $groupIds)->pluck('role_id')->all();
        $roles = Role::query()
            ->where(fn ($wanted) => $wanted->whereIn('id', [...$roleIds, ...$heldRoleIds])
                ->orWhere(fn ($named) => $named->where('guard_name', 'web')->whereIn('name', $roleNames)
                    ->where(fn ($definitions) => $definitions->whereNull('organisation_id')->orWhere('organisation_id', $organisationId))))
            ->orderBy('id')->lockForUpdate()->get();
        $held = DB::table('user_group_role')->whereIn('user_group_id', $groupIds)->orderBy('user_group_id')->orderBy('role_id')
            ->lockForUpdate()->get(['user_group_id', 'role_id']);

        return [
            $groups->map(static fn (UserGroup $group): array => $group->only(['id', 'organisation_id', 'is_instance', 'deleted_at']))->all(),
            $held->map(static fn (object $row): array => [(int) $row->user_group_id, (int) $row->role_id])->all(),
            $roles->map(fn (Role $role): array => [(int) $role->id, $role->name, $role->organisation_id, $this->permissionIds($role)])->all(),
            // A changed grant is revoked and written anew, so the live IDs are the grants.
            DB::table('resource_grants')->whereIn('user_group_id', $groupIds)->whereNull('revoked_at')->orderBy('id')->lockForUpdate()->pluck('id')->all(),
            DB::table('user_group_user')->whereIn('user_group_id', $groupIds)->orderBy('user_group_id')->orderBy('user_id')->lockForUpdate()
                ->get(['user_group_id', 'user_id', 'starts_at', 'expires_at'])->map(static fn (object $seat): array => (array) $seat)->all(),
        ];
    }

    /** @return list<int> */
    private function permissionIds(Role $role): array
    {
        // A locking read returns the committed state, also inside a transaction with an older snapshot.
        return array_values(DB::table('role_has_permissions')->where('role_id', $role->id)->orderBy('permission_id')
            ->lockForUpdate()->pluck('permission_id')->map(static fn (mixed $id): int => (int) $id)->all());
    }

    /** Attaching, swapping or detaching the Git credential a source reads with. */
    private function rebindsCredential(Request $request, ?Source $source): bool
    {
        return $this->onboarding->submittedCredentialId($request) !== $source?->connection_id;
    }

    private function raisesTrust(Request $request, ?Source $source): bool
    {
        $requested = TrustLevelEnum::tryFrom((string) $request->input('trust_level'));
        $current = $source === null ? TrustLevelEnum::Untrusted : $source->maximum_trust_level;

        return $requested !== null && $current->cappedBy($requested) !== $requested;
    }

    private function recent(): StepUpActionData
    {
        return new StepUpActionData(self::REUSABLE, self::REUSABLE, Requirement::Recent);
    }

    /**
     * Binds a proof to the delegated source policy request as it was stored when the person reviewed
     * it: a replaced or already answered request no longer matches.
     */
    private function policyRequestDigest(Request $request): ?string
    {
        if (! Str::isUuid($request->input('policy_request_id'))) {
            return null;
        }

        $pending = SourcePolicyRequest::query()->useWritePdo()->find($request->input('policy_request_id'));

        return $pending === null ? null : hash_hmac('sha256', json_encode($pending->getRawOriginal(), JSON_THROW_ON_ERROR), Crypt::getKey());
    }

    /** A confirmation started for one pending OAuth consent is refused once another consent replaced it. */
    private function pendingConsentDigest(Request $request): ?string
    {
        $token = $request->session()->get('authToken');

        return is_string($token) ? hash_hmac('sha256', $token, Crypt::getKey()) : null;
    }

    private function normalise(mixed $value): mixed
    {
        if (is_array($value)) {
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($this->normalise(...), $value);
        }

        return $value;
    }
}
