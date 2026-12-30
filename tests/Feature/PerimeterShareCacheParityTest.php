<?php

declare(strict_types=1);

use App\Actions\DecideGapReportAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\UpdateProposalStatusAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\BrainGrantData;
use App\Data\UpdateProposalStatusData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\BrainRequestScopeService;
use App\Services\GapReportQueryService;
use App\Services\ReviewCountsService;
use App\Services\SessionPerimeterService;
use Carbon\CarbonImmutable;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Resources\WriteResourceGrantAction;

/**
 * Deferred share values stay authorisation-correct for every principal, role and organisation
 * (#494). Revocation (seat, grant, role) takes effect on the very next request — no cross-request
 * cache may keep a revoked count or scope label.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * Feature tests reuse one application instance across HTTP calls; flush scoped request memos
 * so the next get() mirrors a fresh process (php-fpm / Octane).
 */
function forgetRequestMemos(): void
{
    app()->forgetScopedInstances();
}

it('returns the same review counts for different users, roles and organisations', function (): void {
    $alpha = Organisation::factory()->create();
    $beta = Organisation::factory()->create();

    $alphaOwner = User::factory()->create();
    $alphaMember = User::factory()->create();
    $betaOwner = User::factory()->create();

    app(GrantOrganisationAccessAction::class)->execute($alphaOwner, $alpha, RoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($alphaMember, $alpha, RoleEnum::Member);
    app(GrantOrganisationAccessAction::class)->execute($betaOwner, $beta, RoleEnum::Owner);

    $alphaReporter = Principal::factory()->create(['organisation_id' => $alpha->id]);
    $betaReporter = Principal::factory()->create(['organisation_id' => $beta->id]);

    Proposal::factory()->count(3)->create([
        'organisation_id' => $alpha->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $alpha->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    Proposal::factory()->count(1)->create([
        'organisation_id' => $beta->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $beta->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    GapReport::query()->create([
        'organisation_id' => $alpha->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $alpha->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Alpha gap',
        'related' => [],
        'reported_by_principal_id' => $alphaReporter->id,
    ]);
    GapReport::query()->create([
        'organisation_id' => $beta->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $beta->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Beta gap',
        'related' => [],
        'reported_by_principal_id' => $betaReporter->id,
    ]);

    $reviews = app(ReviewCountsService::class);
    $grants = app(BrainGrantService::class);
    $scopes = app(BrainRequestScopeService::class);

    foreach ([
        [$alphaOwner, $alpha, ['open_proposals' => 3, 'open_lessons' => 0, 'open_gaps' => 1]],
        [$alphaMember, $alpha, ['open_proposals' => 3, 'open_lessons' => 0, 'open_gaps' => 0]],
        [$betaOwner, $beta, ['open_proposals' => 1, 'open_lessons' => 0, 'open_gaps' => 1]],
    ] as [$user, $organisation, $expected]) {
        $principal = $user->principals()->where('organisation_id', $organisation->id)->firstOrFail();
        $grant = $grants->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
        expect($grant)->not->toBeNull();
        $perimeter = $scopes->fromGrant($principal, $grant);

        $this->actingAs($user);

        expect($perimeter->scopeId)->toBe($organisation->id)
            ->and($reviews->counts($perimeter))->toBe($expected);
    }
});

it('keeps visible scopes isolated across organisations', function (): void {
    $alpha = Organisation::factory()->create(['name' => 'Alpha Org']);
    $beta = Organisation::factory()->create(['name' => 'Beta Org']);
    $alphaOwner = User::factory()->create();
    $betaOwner = User::factory()->create();

    app(GrantOrganisationAccessAction::class)->execute($alphaOwner, $alpha, RoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($betaOwner, $beta, RoleEnum::Owner);

    $sessions = app(SessionPerimeterService::class);

    $alphaPrincipal = $alphaOwner->principals()->where('organisation_id', $alpha->id)->firstOrFail();
    $betaPrincipal = $betaOwner->principals()->where('organisation_id', $beta->id)->firstOrFail();

    $alphaScopes = $sessions->visibleScopes($alphaPrincipal);
    $betaScopes = $sessions->visibleScopes($betaPrincipal);

    expect(collect($alphaScopes)->pluck('scope_id')->all())->not->toContain($beta->id)
        ->and(collect($betaScopes)->pluck('scope_id')->all())->not->toContain($alpha->id)
        ->and(collect($alphaScopes)->pluck('scope_id')->all())->toContain($alpha->id)
        ->and(collect($betaScopes)->pluck('scope_id')->all())->toContain($beta->id);
});

it('reflects accept, reject and gap dismiss on the next count', function (): void {
    Queue::fake();

    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'source_id' => Source::factory()->for($organisation)->create()->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $reporter = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $gap = GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Dismiss me',
        'related' => [],
        'reported_by_principal_id' => $reporter->id,
    ]);

    $principal = $owner->principals()->where('organisation_id', $organisation->id)->firstOrFail();
    $grant = app(BrainGrantService::class)->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);

    $this->actingAs($owner);

    expect(app(ReviewCountsService::class)->counts($perimeter))->toMatchArray([
        'open_proposals' => 1,
        'open_gaps' => 1,
    ]);

    app(UpdateProposalStatusAction::class)->execute(
        $perimeter,
        $proposal,
        new UpdateProposalStatusData(ProposalStatusEnum::Accepted, null),
        $owner,
    );

    forgetRequestMemos();

    expect(app(ReviewCountsService::class)->counts($perimeter))->toMatchArray([
        'open_proposals' => 0,
        'open_gaps' => 1,
    ]);

    app(DecideGapReportAction::class)->execute($gap, $owner);
    forgetRequestMemos();

    expect(app(ReviewCountsService::class)->counts($perimeter))->toMatchArray([
        'open_proposals' => 0,
        'open_gaps' => 0,
    ]);
});

it('counts open gaps with SQL without loading every report, matching visibleIn', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $reporter = Principal::factory()->create(['organisation_id' => $organisation->id]);

    GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Empty related',
        'related' => [],
        'reported_by_principal_id' => $reporter->id,
    ]);
    GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Dismissed,
        'summary' => 'Closed',
        'related' => [],
        'reported_by_principal_id' => $reporter->id,
    ]);

    $principal = $owner->principals()->where('organisation_id', $organisation->id)->firstOrFail();
    $grant = app(BrainGrantService::class)->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    $gaps = app(GapReportQueryService::class);

    $this->actingAs($owner);

    expect($gaps->openCount($perimeter))
        ->toBe($gaps->visibleIn($perimeter, GapReport::query()->where('status', GapReportStatusEnum::Open))->count())
        ->toBe(1);
});

it('defers the review badge on the first paint and resolves the same counts on reload', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);

    Proposal::factory()->count(2)->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    $this->actingAs($owner)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->missing('review')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 2)
                ->where('review.open_gaps', 0)));
});

it('drops a removed group seat from scopes and the deferred badge on the next request', function (): void {
    $organisation = Organisation::factory()->create();
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($admin, $organisation, RoleEnum::Owner);

    $member = User::factory()->create();

    $this->actingAs($admin)->post(route('groups.store'), [
        'name' => 'Readers',
        'user_ids' => [$member->public_id],
        'brain_scope' => 'organisation:'.$organisation->id,
        'brain_role' => 'member',
    ])->assertSessionHasNoErrors();

    Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', fn ($scopes): bool => collect($scopes)->contains(
                fn (array $scope): bool => $scope['scope_id'] === $organisation->id,
            ))
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 1)));

    $group = UserGroup::query()->where('name', 'Readers')->sole();
    $this->actingAs($admin)->put(route('groups.update', $group), [
        'name' => 'Readers',
        'user_ids' => [],
    ])->assertRedirect();

    expect($group->fresh()->users()->count())->toBe(0);

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', [])
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 0)
                ->where('review.open_gaps', 0)));

    // SyncUserGroupsAction is the other membership path (user form); same next-request effect.
    $this->actingAs($admin)->put(route('groups.update', $group), [
        'name' => 'Readers',
        'user_ids' => [$member->public_id],
    ])->assertRedirect();

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 1)));

    $this->actingAs($admin)->put(route('users.update', $member), [
        'first_name' => $member->first_name,
        'last_name' => $member->last_name,
        'email' => $member->email,
        'roles' => [AppRoleEnum::Reader->value],
        'is_active' => true,
        'group_ids' => [],
    ])->assertRedirect(route('users.index'))->assertSessionHasNoErrors();
    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', [])
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 0)));
});

it('drops a revoked or expired grant from scopes and the deferred badge on the next request', function (): void {
    $organisation = Organisation::factory()->create();
    $member = User::factory()->create();

    $principal = app(GrantOrganisationAccessAction::class)->execute($member, $organisation, RoleEnum::Member);

    Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', fn ($scopes): bool => collect($scopes)->contains(
                fn (array $scope): bool => $scope['scope_id'] === $organisation->id,
            ))
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 1)));

    $grant = app(BrainGrantService::class)->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
    expect($grant?->publicId)->not->toBeNull();

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
        ->revoke($grant->publicId, $organisation->id, 'fixture-revoked'));

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', [])
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 0)));

    $restored = app(GrantOrganisationAccessAction::class)->execute($member, $organisation, RoleEnum::Member);
    $liveGrant = app(BrainGrantService::class)->directScopeGrant($restored, ScopeTypeEnum::Organisation, $organisation->id);
    expect($liveGrant)->not->toBeNull();

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal,
        $restored->id,
        $organisation->id,
        new BrainGrantData(
            $organisation->id,
            ScopeTypeEnum::Organisation,
            RoleEnum::Member,
            $liveGrant->visibility,
            expiresAt: CarbonImmutable::now('UTC')->subMinute(),
            publicId: $liveGrant->publicId,
        ),
        isProvisioning: true,
    ));

    forgetRequestMemos();

    $this->actingAs($member)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.scopes', [])
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 0)));
});

it('hides owner-only open gaps after a role demotion on the next request', function (): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $reporter = Principal::factory()->create(['organisation_id' => $organisation->id]);

    GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Owner gap',
        'related' => [],
        'reported_by_principal_id' => $reporter->id,
    ]);
    Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    forgetRequestMemos();

    $this->actingAs($user)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 1)
                ->where('review.open_gaps', 1)));

    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Member);

    forgetRequestMemos();

    $this->actingAs($user)
        ->withSession([])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 1)
                ->where('review.open_gaps', 0)));
});
