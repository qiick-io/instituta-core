<?php

declare(strict_types=1);

use App\Actions\DecideGapReportAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\UpdateProposalStatusAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Data\UpdateProposalStatusData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Authorization\BrainGrantService;
use App\Services\BrainRequestScopeService;
use App\Services\GapReportQueryService;
use App\Services\ReviewCountsService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Cached and deferred share values must match a fresh authorization read for every
 * principal, role and organisation (#494). Keys never span users or organisations.
 */
it('returns the same review counts with and without the share cache for different users, roles and organisations', function (): void {
    Cache::flush();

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
        [$alphaOwner, $alpha, ['open_proposals' => 3, 'open_gaps' => 1]],
        [$alphaMember, $alpha, ['open_proposals' => 3, 'open_gaps' => 0]],
        [$betaOwner, $beta, ['open_proposals' => 1, 'open_gaps' => 1]],
    ] as [$user, $organisation, $expected]) {
        $principal = $user->principals()->where('organisation_id', $organisation->id)->firstOrFail();
        $grant = $grants->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
        expect($grant)->not->toBeNull();
        $perimeter = $scopes->fromGrant($principal, $grant);

        $this->actingAs($user);

        expect($perimeter->scopeId)->toBe($organisation->id)
            ->and($reviews->counts($perimeter, withoutCache: true))->toBe($expected)
            ->and($reviews->counts($perimeter))->toBe($expected)
            ->and($reviews->counts($perimeter))->toBe($expected);
    }
});

it('keeps visible scopes identical for cached and uncached reads across organisations', function (): void {
    Cache::flush();

    $alpha = Organisation::factory()->create(['name' => 'Alpha Org']);
    $beta = Organisation::factory()->create(['name' => 'Beta Org']);
    $alphaOwner = User::factory()->create();
    $betaOwner = User::factory()->create();

    app(GrantOrganisationAccessAction::class)->execute($alphaOwner, $alpha, RoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($betaOwner, $beta, RoleEnum::Owner);

    $sessions = app(SessionPerimeterService::class);

    $alphaPrincipal = $alphaOwner->principals()->where('organisation_id', $alpha->id)->firstOrFail();
    $betaPrincipal = $betaOwner->principals()->where('organisation_id', $beta->id)->firstOrFail();

    $alphaFresh = $sessions->visibleScopes($alphaPrincipal, withoutCache: true);
    $betaFresh = $sessions->visibleScopes($betaPrincipal, withoutCache: true);

    expect($sessions->visibleScopes($alphaPrincipal))->toBe($alphaFresh)
        ->and($sessions->visibleScopes($alphaPrincipal))->toBe($alphaFresh)
        ->and($sessions->visibleScopes($betaPrincipal))->toBe($betaFresh)
        ->and(collect($alphaFresh)->pluck('scope_id')->all())->not->toContain($beta->id)
        ->and(collect($betaFresh)->pluck('scope_id')->all())->not->toContain($alpha->id);
});

it('invalidates review counts after accept, reject and gap dismiss', function (): void {
    Cache::flush();
    Queue::fake();

    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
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
    $reviews = app(ReviewCountsService::class);

    $this->actingAs($owner);

    expect($reviews->counts($perimeter))->toMatchArray([
        'open_proposals' => 1,
        'open_gaps' => 1,
    ]);

    app(UpdateProposalStatusAction::class)->execute(
        $perimeter,
        null,
        $proposal,
        new UpdateProposalStatusData(ProposalStatusEnum::Accepted, null),
        'web',
        $owner,
    );

    expect($reviews->counts($perimeter))->toMatchArray([
        'open_proposals' => 0,
        'open_gaps' => 1,
    ]);

    app(DecideGapReportAction::class)->execute($gap, $owner);

    expect($reviews->counts($perimeter))->toMatchArray([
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
