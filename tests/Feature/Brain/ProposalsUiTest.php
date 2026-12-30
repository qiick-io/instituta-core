<?php

declare(strict_types=1);

use App\Actions\MaterialiseProposalAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalRiskEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\MaterialiseProposalJob;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @return array{user: User, org: Organisation, principal: Principal}
 */
function proposalsUiSeed(RoleEnum $role = RoleEnum::Owner): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Proposals Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => $role,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return compact('user', 'org', 'principal');
}

/** @return array{ids: list<string>, previous: string|null, next: string|null} */
function proposalPage(string $url): array
{
    $props = test()->get($url)->assertOk()->viewData('page')['props'];

    return ['ids' => array_column($props['proposals'], 'id'), ...$props['pagination']];
}

it('lists open proposals in the session perimeter', function (): void {
    $seed = proposalsUiSeed();
    Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'title' => 'Open proposal',
        'status' => ProposalStatusEnum::Open,
    ]);
    Proposal::factory()->accepted()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'title' => 'Already accepted',
    ]);

    $this->actingAs($seed['user'])
        ->get(route('review.proposals.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/proposals')
            ->where('hasPerimeter', true)
            ->where('canDecide', true)
            ->has('proposals', 1)
            ->where('proposals.0.title', 'Open proposal')
            ->missing('proposals.0.body'));
});

it('paginates visible proposals and searches beyond the first page', function (): void {
    $seed = proposalsUiSeed();
    $attributes = [
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'status' => ProposalStatusEnum::Open,
    ];
    Proposal::factory()->create($attributes + ['title' => 'Original proposal', 'created_at' => now()->subSecond()]);
    Proposal::factory()->count(25)->create($attributes);

    $this->actingAs($seed['user'])->get(route('review.proposals.index'))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 20)->where('pagination.next', fn (?string $url): bool => $url !== null));
    $this->get(proposalPage(route('review.proposals.index'))['next'])
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 6)->where('proposals.5.title', 'Original proposal')->where('pagination.next', null));
    $this->get(route('review.proposals.index', ['search' => 'Original']))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->where('proposals.0.title', 'Original proposal'));
});

it('shows proposal body on the detail page for owners', function (): void {
    $seed = proposalsUiSeed();
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'title' => 'Detail me',
        'body' => "# Secret for humans only\n",
    ]);

    $this->actingAs($seed['user'])
        ->get(route('review.proposals.show', $proposal->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('brain/proposals/show')
            ->where('canDecide', true)
            ->where('proposal.title', 'Detail me')
            ->where('proposal.body', "# Secret for humans only\n"));
});

it('lets an owner accept a proposal and queues materialisation', function (): void {
    Queue::fake();
    $seed = proposalsUiSeed();
    $source = Source::factory()->for($seed['org'])->create([
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'path' => null,
    ]);
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'source_id' => $source->id,
    ]);

    $this->actingAs($seed['user'])
        ->patch(route('review.proposals.update', $proposal->id), [
            'status' => 'accepted',
        ])
        ->assertRedirect(route('review.proposals.show', $proposal->id));

    expect($proposal->fresh()->status)->toBe(ProposalStatusEnum::Accepted);
    Queue::assertPushed(MaterialiseProposalJob::class);

    Process::fake();
    Queue::pushed(MaterialiseProposalJob::class)->sole()->handle(app(MaterialiseProposalAction::class));

    $materialised = $proposal->refresh();
    expect($materialised->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview)
        ->and($materialised->source_id)->toBe($source->id);
});

it('retains a failed approval and lets a reviewer retry its bound source after a worker failure', function (): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $seed = proposalsUiSeed(RoleEnum::Member);
    $source = Source::factory()->for($seed['org'])->create([
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'path' => null,
    ]);
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'source_id' => $source->id,
    ]);
    Process::fake();

    $this->actingAs($seed['user'])
        ->patch(route('review.proposals.update', $proposal->id), ['status' => 'accepted'])
        ->assertRedirect(route('review.proposals.show', $proposal->id));
    Queue::pushed(MaterialiseProposalJob::class)->sole()->failed(new RuntimeException('Worker stopped'));

    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Accepted);
    $this->get(route('review.proposals.show', $proposal->id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('retryAttempt', 0)
            ->where('proposal.materialisation_status', 'failed')
            ->where('proposal.materialisation_error', 'Instituta could not apply this proposal. Check the repository, then retry.'));

    expect(Activity::query()->where('event', 'proposal.materialisation_failed')->where('subject_id', $proposal->id)->count())->toBe(1);
    Process::assertNothingRan();

    $this->post(route('review.proposals.retry', $proposal->id), ['attempt' => 0])
        ->assertRedirect(route('review.proposals.show', $proposal->id));
    Queue::pushed(MaterialiseProposalJob::class, fn (MaterialiseProposalJob $job): bool => $job->materialisationAttempt === 1)
        ->sole()->handle(app(MaterialiseProposalAction::class));

    expect($proposal->refresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($proposal->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview)
        ->and($proposal->materialisation_error)->toBeNull()
        ->and($proposal->source_id)->toBe($source->id);
    expect(Activity::query()->where('event', 'proposal.materialisation_retried')
        ->where('subject_id', $proposal->id)->where('causer_id', $seed['user']->id)->count())->toBe(1);

    $this->get(route('review.proposals.show', $proposal->id))
        ->assertInertia(fn (Assert $page) => $page->where('retryAttempt', null));
});

it('queues and audits one retry per failed attempt even if the retry has already failed', function (): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $seed = proposalsUiSeed();
    $source = Source::factory()->github()->for($seed['org'])->create();
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $seed['org']->id,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
        'source_id' => $source->id,
    ]);
    $retryUrl = route('review.proposals.retry', $proposal->id);
    $proposalUrl = route('review.proposals.show', $proposal->id);

    $this->actingAs($seed['user'])->post($retryUrl, ['attempt' => 0])->assertRedirect($proposalUrl);

    $previousJob = new MaterialiseProposalJob($proposal->id);
    $previousJob->handle(app(MaterialiseProposalAction::class));
    $previousJob->failed(new RuntimeException('An earlier attempt failed'));
    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Pending);

    Queue::pushed(MaterialiseProposalJob::class)->sole()->handle(app(MaterialiseProposalAction::class));
    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);

    $this->post($retryUrl, ['attempt' => 0])->assertRedirect($proposalUrl);
    $this->get($proposalUrl)->assertInertia(fn (Assert $page) => $page->where('retryAttempt', 1));

    Queue::assertPushedTimes(MaterialiseProposalJob::class, 1);
    expect(Activity::query()->where('event', 'proposal.materialisation_retried')->where('subject_id', $proposal->id)->count())->toBe(1);
});

it('restores a retryable failure if the queue cannot accept the new attempt', function (): void {
    Exceptions::fake();
    config(['queue.default' => 'unavailable']);
    $seed = proposalsUiSeed();
    $source = Source::factory()->for($seed['org'])->create();
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $seed['org']->id,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
        'source_id' => $source->id,
    ]);

    $this->actingAs($seed['user'])->post(route('review.proposals.retry', $proposal->id), ['attempt' => 0])
        ->assertRedirect(route('review.proposals.show', $proposal->id));

    expect($proposal->refresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed)
        ->and($proposal->materialisation_attempt)->toBe(1)
        ->and($proposal->materialisation_error)->toStartWith('Instituta could not apply this proposal.');
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('hides retry from guests and rejects direct retry requests', function (): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $seed = proposalsUiSeed(RoleEnum::Guest);
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $seed['org']->id,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
    ]);

    $this->actingAs($seed['user'])->get(route('review.proposals.show', $proposal->id))
        ->assertInertia(fn (Assert $page) => $page->where('retryAttempt', null));
    $this->post(route('review.proposals.retry', $proposal->id), ['attempt' => 0])->assertForbidden();

    Queue::assertNotPushed(MaterialiseProposalJob::class);
});

it('does not expose retry for a proposal outside the reviewer perimeter', function (): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $seed = proposalsUiSeed();
    $proposal = Proposal::factory()->accepted()->create([
        'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
    ]);

    $this->actingAs($seed['user'])->post(route('review.proposals.retry', $proposal->id), ['attempt' => 0])
        ->assertNotFound();

    Queue::assertNotPushed(MaterialiseProposalJob::class);
});

it('retries a failed product proposal from All companies', function (): void {
    Queue::fake([MaterialiseProposalJob::class]);
    $seed = proposalsUiSeed();
    $product = Product::factory()->for(Company::factory()->for($seed['org']))->create();
    $source = Source::factory()->github()->for($seed['org'])->for($product->company)->for($product)->create();
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $seed['org']->id, 'company_id' => $product->company_id, 'product_id' => $product->id,
        'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id, 'source_id' => $source->id,
        'proposed_by_principal_id' => $seed['principal']->id, 'materialisation_status' => ProposalMaterialisationStatusEnum::Failed,
    ]);

    $this->actingAs($seed['user'])->get(route('review.proposals.show', $proposal))
        ->assertInertia(fn (Assert $page) => $page->where('retryAttempt', 0));
    $this->post(route('review.proposals.retry', $proposal), ['attempt' => 0])
        ->assertRedirect(route('review.proposals.show', $proposal));

    expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Pending)
        ->and($proposal->fresh()->materialisation_attempt)->toBe(1);
    Queue::assertPushedTimes(MaterialiseProposalJob::class, 1);
});

it('finds product proposals when applying a risk filter in All companies', function (): void {
    $seed = proposalsUiSeed();
    $product = Product::factory()->for(Company::factory()->for($seed['org']))->create();
    $source = Source::factory()->github()->for($seed['org'])->for($product->company)->for($product)->create();
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id, 'company_id' => $product->company_id, 'product_id' => $product->id,
        'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id, 'source_id' => $source->id,
        'proposed_by_principal_id' => $seed['principal']->id, 'action' => ProposalActionEnum::Delete,
    ]);

    $this->actingAs($seed['user'])->get(route('review.proposals.index', ['risk' => ProposalRiskEnum::High->value]))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->where('proposals.0.id', $proposal->id));
    $this->get(route('review.proposals.index', ['risk' => ProposalRiskEnum::Low->value]))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 0));
});

it('refuses guests from accepting proposals', function (): void {
    Queue::fake();
    $seed = proposalsUiSeed(RoleEnum::Guest);
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
    ]);

    $this->actingAs($seed['user'])
        ->from(route('review.proposals.show', $proposal->id))
        ->patch(route('review.proposals.update', $proposal->id), [
            'status' => 'accepted',
        ])
        ->assertRedirect(route('review.proposals.show', $proposal->id))
        ->assertSessionHasErrors('status');

    expect($proposal->fresh()->status)->toBe(ProposalStatusEnum::Open);
    Queue::assertNothingPushed();
});

it('requires authentication for proposals', function (): void {
    $this->get(route('review.proposals.index'))->assertRedirect();
});

it('keeps proposals beyond the original 100-entry limit reachable', function (): void {
    $seed = proposalsUiSeed();
    Proposal::factory()->count(105)->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'status' => ProposalStatusEnum::Open,
    ]);

    $this->actingAs($seed['user']);
    $first = proposalPage(route('review.proposals.index'));
    $pages = [$first];
    while (($next = end($pages)['next']) !== null && count($pages) < 10) {
        $pages[] = proposalPage($next);
    }
    $ids = array_merge(...array_column($pages, 'ids'));

    expect(array_map(count(...), array_column($pages, 'ids')))->toBe([20, 20, 20, 20, 20, 5])
        ->and(array_unique($ids))->toHaveCount(105);

    // Back to the first page over the same rows, although all of them were created in one second.
    $page = end($pages);
    foreach (array_reverse(array_slice($pages, 0, 5)) as $expected) {
        $page = proposalPage($page['previous']);
        expect($page['ids'])->toBe($expected['ids']);
    }
    expect($page['previous'])->toBeNull();
});

it('opens the first page for a damaged position and for a page whose entries are all decided', function (): void {
    $seed = proposalsUiSeed();
    Proposal::factory()->count(26)->create([
        'organisation_id' => $seed['org']->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $this->actingAs($seed['user']);
    $first = proposalPage(route('review.proposals.index'));
    $last = proposalPage($first['next']);
    $encode = static fn (array $position): string => (new Cursor($position))->encode();

    foreach (['x', $encode([]), $encode(['created_at' => 'soon', 'id' => $first['ids'][0]]), $encode(['created_at' => [1], 'id' => ['x']]), ['x']] as $cursor) {
        expect(proposalPage(route('review.proposals.index', ['cursor' => $cursor]))['ids'])->toBe($first['ids']);
    }

    Proposal::query()->whereKey($last['ids'])->update(['status' => ProposalStatusEnum::Rejected]);
    expect(proposalPage($first['next'])['ids'])->toBe($first['ids']);
});
