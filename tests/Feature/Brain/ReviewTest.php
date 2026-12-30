<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\ProposalQueryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * Review gathers what waits for a person (#255): open proposals and, for owners, open gaps.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create();
    $reporter = Principal::factory()->create(['organisation_id' => $this->organisation->id]);

    foreach ([ProposalStatusEnum::Open, ProposalStatusEnum::Open, ProposalStatusEnum::Accepted] as $status) {
        Proposal::factory()->create([
            'organisation_id' => $this->organisation->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'status' => $status,
        ]);
    }

    foreach ([GapReportStatusEnum::Open, GapReportStatusEnum::Dismissed] as $status) {
        GapReport::query()->create([
            'organisation_id' => $this->organisation->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'kind' => GapReportKindEnum::Missing,
            'status' => $status,
            'summary' => 'A gap',
            'reported_by_principal_id' => $reporter->id,
        ]);
    }

    // Another organisation's open items never count.
    Proposal::factory()->create(['status' => ProposalStatusEnum::Open]);
});

function reviewer(Organisation $organisation, RoleEnum $role): User
{
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

    return $user;
}

it('counts open proposals and, for owners, open gaps', function (): void {
    $this->actingAs(reviewer($this->organisation, RoleEnum::Owner))
        ->withSession([])
        ->get(route('review.proposals.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 2)
                ->where('review.open_gaps', 1)));

    $this->actingAs(reviewer($this->organisation, RoleEnum::Member))
        ->withSession([])
        ->get(route('review.proposals.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('review.open_proposals', 2)
                ->where('review.open_gaps', 0)));
});

it('opens review on the proposals', function (): void {
    $this->actingAs(reviewer($this->organisation, RoleEnum::Owner))
        ->get('/review')
        ->assertRedirect('/review/proposals');
});

it('filters the shared list by kind and reads all open counts in one aggregate', function (): void {
    $lesson = Proposal::factory()->create([
        'organisation_id' => $this->organisation->id,
        'scope_id' => $this->organisation->id,
        'path' => AgentLessonService::PATH_PREFIX.'draft.md',
    ]);
    Proposal::factory()->create([
        'organisation_id' => $this->organisation->id,
        'scope_id' => $this->organisation->id,
        'path' => AgentLessonService::PATH_PREFIX.'duplicate.md',
        'canonical_proposal_id' => $lesson->id,
    ]);

    $this->actingAs(reviewer($this->organisation, RoleEnum::Owner));
    $review = $this->get(route('review.proposals.index'));

    DB::enableQueryLog();
    try {
        $review->assertInertia(fn (Assert $page) => $page
            ->where('reviewKind', 'all')->has('proposals', 3)->has('gaps', 1)
            ->reloadOnly('review', fn (Assert $counts) => $counts
                ->where('review.open_proposals', 3)
                ->where('review.open_lessons', 1)
                ->where('review.open_gaps', 1)));

        $aggregates = array_filter(DB::getQueryLog(), static function (array $query): bool {
            $sql = str_replace(['"', '`'], '', $query['query']);

            return str_contains($sql, 'count(*)') && (str_contains($sql, 'from proposals') || str_contains($sql, 'from gap_reports'));
        });
        expect($aggregates)->toHaveCount(1);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $this->get(route('review.proposals.index', ['kind' => 'proposal']))
        ->assertInertia(fn (Assert $page) => $page->where('reviewKind', 'proposal')->has('proposals', 2)->has('gaps', 0));
    $this->get(route('review.proposals.index', ['kind' => 'gap', 'status' => 'dismissed']))
        ->assertInertia(fn (Assert $page) => $page->where('reviewKind', 'gap')->has('proposals', 0)->where('gaps.0.status', 'dismissed'));
    $this->get(route('review.proposals.index', ['kind' => 'lesson', 'risk' => 'low']))
        ->assertInertia(fn (Assert $page) => $page->where('reviewKind', 'lesson')
            ->where('nativePublishing', null)->where('nativePolicyRequests', [])->where('riskFilter', null));

    $this->actingAs(reviewer($this->organisation, RoleEnum::Member));
    $this->get(route('review.proposals.index', ['kind' => 'gap']))
        ->assertInertia(fn (Assert $page) => $page->where('isOwner', false)->has('gaps', 0));
});

it('counts only batches whose documents are all visible to the reviewer', function (bool $isProductBatch): void {
    $owner = reviewer($this->organisation, RoleEnum::Owner);
    $company = $isProductBatch ? Company::factory()->for($this->organisation)->create() : null;
    $product = $company === null ? null : Product::factory()->for($company)->create();
    $native = app(ProvisionNativeSourceAction::class)->execute($product ?? $this->organisation, $owner);
    $limitedReviewer = Principal::factory()->person()->for($this->organisation)->create();
    createBrainGrant(['principal_id' => $limitedReviewer->id, 'areas' => ['rules']]);
    if ($product !== null) {
        createBrainGrant([
            'principal_id' => $limitedReviewer->id,
            'scope_type' => ScopeTypeEnum::Product,
            'scope_id' => $product->id,
            'areas' => ['rules'],
        ]);
    }

    foreach (['rules', 'private'] as $memberArea) {
        $batchId = (string) Str::uuid();
        DB::table('proposal_batches')->insert([
            'id' => $batchId,
            'organisation_id' => $this->organisation->id,
            'source_id' => $native->id,
            'request_id' => (string) Str::uuid(),
            'status' => ProposalStatusEnum::Open->value,
            'expires_at' => now()->addDay(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $batch = Proposal::factory()->state([
            'organisation_id' => $this->organisation->id,
            'company_id' => $company?->id,
            'product_id' => $product?->id,
            'scope_type' => $native->scope_type,
            'scope_id' => $product?->id ?? $this->organisation->id,
            'source_id' => $native->id,
            'batch_id' => $batchId,
        ]);
        $batch->create(['id' => $batchId, 'path' => 'rules/'.$batchId.'.md']);
        $batch->create(['area' => $memberArea, 'path' => $memberArea.'/child-'.$batchId.'.md']);
    }

    $url = route('review.proposals.index', ['kind' => 'proposal']);
    $this->actingAs($limitedReviewer->user)->get($url)->assertInertia(fn (Assert $page) => $page
        ->has('proposals', 3)->reloadOnly('review', fn (Assert $counts) => $counts->where('review.open_proposals', 3)));
    $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $page) => $page
        ->has('proposals', 4)->reloadOnly('review', fn (Assert $counts) => $counts->where('review.open_proposals', 4)));
})->with(['organisation batch' => false, 'product batch' => true]);

it('pages across proposals and gaps using one cursor in both directions', function (): void {
    $openGap = GapReport::query()->where('status', GapReportStatusEnum::Open)->sole();
    $openGap->forceFill(['created_at' => now()->subDay()])->save();
    $olderProposal = Proposal::query()->where('organisation_id', $this->organisation->id)->where('status', ProposalStatusEnum::Open)->firstOrFail();
    $olderProposal->forceFill(['created_at' => now()->subDays(2)])->save();
    $rowsToFillFirstPage = ProposalQueryService::UI_PAGE_SIZE - 1;
    GapReport::query()->insert(array_map(fn (int $index): array => [
        ...$openGap->getAttributes(),
        'id' => (string) Str::uuid(),
        'summary' => 'Gap '.$index,
        'created_at' => now()->addSeconds($index),
    ], range(1, $rowsToFillFirstPage)));

    $this->actingAs(reviewer($this->organisation, RoleEnum::Owner));
    $first = $this->get(route('review.proposals.index'));
    $first->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->has('gaps', $rowsToFillFirstPage));
    $second = $this->get($first->inertiaProps('pagination.next'));
    $second->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->has('gaps', 1)
        ->where('proposals.0.id', $olderProposal->id)->where('gaps.0.id', $openGap->id));
    $this->get($second->inertiaProps('pagination.previous'))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->has('gaps', $rowsToFillFirstPage));
});
