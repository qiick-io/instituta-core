<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PrepareReviewDecisionsAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\ItemStatusEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Scanners\SecretPiiScanner;
use App\Data\AgentLessonQueueFiltersData;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonQueueService;
use App\Services\AgentLessonService;
use App\Services\ProposalQueryService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\LessonEvidenceFixture;

/** One reviewer works through the lessons of every product they own, and drafts stay within their limits (24 December 2026). */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    $this->withoutVite();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'direct']);
    $this->owner = User::factory()->create();
    $this->ownerPrincipal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
    $this->record = LessonEvidenceFixture::create(Source::query()->where('product_id', $this->product->id)->sole(), 'tasks/record.md');

    $this->key = fn (User $user, $principal, RoleEnum $role, array $scopes): string => app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id, role: $role,
        maxVisibility: $role === RoleEnum::Owner ? VisibilityEnum::Restricted : VisibilityEnum::Internal, scopes: $scopes, createdBy: $user,
    )['plain'];
    $this->tool = fn (string $key, string $tool, array $arguments): array => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream'])->assertOk()->json('result');
    $this->lesson = fn (int $number, array $overrides = []): array => [
        'kind' => 'lesson', 'activity_type' => 'coding', 'outcome_kind' => 'mistake', 'product_id' => $this->product->id,
        'situation' => "Changing shared query number {$number} used by several callers.",
        'what_happened' => 'One caller was missed and its check failed.',
        'takeaway' => "List the callers of shared query {$number} before the change.",
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        'evidence' => [$this->record], ...$overrides,
    ];
    // Another product of another client, with a task record of its own.
    $this->sibling = function (): array {
        // Faker has too few words for a hundred product names.
        $slug = Str::uuid7()->toString();
        $company = Company::query()->create([...$this->product->company->only(['organisation_id', 'kind']), 'name' => $slug, 'slug' => $slug]);
        $product = Product::query()->create(['company_id' => $company->id, 'name' => $slug, 'slug' => $slug]);
        app(ProvisionNativeSourceAction::class)->execute($product, $this->owner);

        return ['product_id' => $product->id, 'evidence' => [LessonEvidenceFixture::create(Source::query()->where('product_id', $product->id)->sole(), 'tasks/record.md')]];
    };
    $this->propose = function (array $overrides = [], int $number = 1): string {
        $this->agent ??= ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);
        $result = ($this->tool)($this->agent, 'instituta_propose', ($this->lesson)($number, $overrides));

        return $result['structuredContent']['id'] ?? throw new RuntimeException($result['content'][0]['text']);
    };
    $this->person = fn (RoleEnum $role): User => tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, $this->organisation, $role));
    $this->browse = function (User $person, ScopeTypeEnum $type, string $id): void {
        // A browser request does not carry the agent's credential.
        app('request')->attributes->remove('instituta.api_key');
        $this->actingAs($person)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => $type->value, SessionPerimeterService::SESSION_SCOPE_ID => $id]);
    };
    $this->confirm = function (User $person, string $setId): void {
        ($this->browse)($person, ScopeTypeEnum::Organisation, $this->organisation->id);
        $entryIds = ReviewDecisionEntry::query()->where('review_decision_set_id', $setId)->orderBy('position')->pluck('id')->all();
        $this->post(route('review.decisions.confirm', $setId), [
            'entry_ids' => $entryIds, 'lesson_answers' => array_map(static fn (string $id): array => ['entry_id' => $id, 'is_removing_check' => false, 'note' => null], $entryIds),
        ])->assertSessionHasNoErrors();
    };
});

it('refuses an Instituta API key inside lesson text', function (): void {
    $key = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);

    expect((new SecretPiiScanner)->skipReasonForContent("Use the connection {$key} when the deploy stalls."))->not->toBeNull();
});

it('lists the lesson drafts of every product for a review key of the organisation', function (): void {
    $agent = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);
    expect(($this->tool)($agent, 'instituta_propose', ($this->lesson)(1))['structuredContent']['status'] ?? null)->toBe('open');

    $reviewer = User::factory()->create();
    $reviewerPrincipal = app(GrantOrganisationAccessAction::class)->execute($reviewer, $this->organisation, RoleEnum::Owner);
    $review = ($this->key)($reviewer, $reviewerPrincipal, RoleEnum::Owner, ['brain:read', 'brain-review:read', 'brain-review:write']);

    expect(($this->tool)($review, 'instituta_reviews', [])['structuredContent']['counts']['lessons'])->toBe(1)
        ->and(($this->tool)($review, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'])->toHaveCount(1);
});

it('orders visible cases before paging, and rejects a stale lesson version', function (): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $second = LessonEvidenceFixture::create($source, 'tasks/second.md');
    $third = LessonEvidenceFixture::create($source, 'tasks/third.md');
    $lesson = [
        'activity_type' => 'support', 'signal' => 'user_correction',
        'occurrence_ref' => $this->record['item_id'],
    ];
    $older = ($this->propose)([], 1);
    Proposal::query()->whereKey($older)->update(['created_at' => now()->subDays(3)]);
    $important = ($this->propose)($lesson, 2);
    expect(($this->propose)([...$lesson, 'signal' => 'failed_test', 'occurrence_ref' => $second['item_id'], 'evidence' => [$second]], 2))->toBe($important);
    $lower = ($this->propose)(['activity_type' => 'sales'], 3);
    $reviewer = ($this->person)(RoleEnum::Owner);
    $review = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $list = function (array $filters = []) use ($review): array {
        $result = ($this->tool)($review, 'instituta_reviews', ['type' => 'lesson', ...$filters]);

        return $result['structuredContent'] ?? throw new RuntimeException($result['content'][0]['text'] ?? 'No tool result.');
    };

    $first = $list(['limit' => 1]);
    $ranking = Yaml::parseFile(base_path('evals/datasets/lesson-groups.yaml'))['queue_order'];
    expect($first['lessons'][0])->toMatchArray([
        'proposal_id' => $important, 'case_count' => $ranking[0]['visible_cases'], 'score' => $ranking[0]['expected_score'], 'signals' => $ranking[0]['signals'],
    ])->and($first['lessons'][0]['case_previews'][1]['evidence'][0]['revision_id'])->toBe($second['revision_id']);
    expect(array_column($list(['signal' => 'failed_test'])['lessons'], 'proposal_id'))->toBe([$important]);

    expect(($this->propose)([...$lesson, 'occurrence_ref' => $third['item_id'], 'evidence' => [$third]], 2))->toBe($important);
    $decision = ['proposal_id' => $important, 'decision' => 'approve', 'review_version' => $first['lessons'][0]['review_version']];
    expect(($this->tool)($review, 'instituta_review_prepare', ['decisions' => [$decision]])['content'][0]['text'])->toStartWith('[stale_base]');
    $page = $list(['limit' => 1, 'cursor' => $first['next_cursor']]);
    expect($page['lessons'][0])->toMatchArray(['proposal_id' => $older, 'score' => $ranking[1]['expected_score']])
        ->and($list(['limit' => 1, 'cursor' => $page['next_cursor']])['lessons'][0])->toMatchArray(['proposal_id' => $lower, 'score' => $ranking[2]['expected_score']]);

    ($this->browse)($reviewer, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->get(route('review.proposals.index', ['type' => 'lesson', 'signal' => 'failed_test']))
        ->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->where('proposals.0.id', $important)
            ->where('proposals.0.queue_rank.case_count', 3)->etc());
});

it('keeps a case with inaccessible evidence out of details and score', function (): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $second = LessonEvidenceFixture::create($source, 'tasks/another.md');
    $restricted = LessonEvidenceFixture::create($source, 'tasks/restricted-evidence.md');
    Item::query()->whereKey($restricted['item_id'])->update(['visibility' => VisibilityEnum::Restricted->value]);
    ItemRevision::query()->whereKey($restricted['revision_id'])->update(['visibility' => VisibilityEnum::Restricted->value]);
    $writer = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Owner, ['brain:read', 'brain:write']);
    $lesson = ['activity_type' => 'support', 'signal' => 'user_correction', 'occurrence_ref' => $this->record['item_id']];
    $id = ($this->propose)($lesson);
    $person = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($person, $this->organisation, RoleEnum::Owner);
    $reader = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'review', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'brain-review:write'], createdBy: $person,
    )['plain'];
    $version = ($this->tool)($reader, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'][0]['review_version'];

    $report = ($this->tool)($writer, 'instituta_propose', ($this->lesson)(1, [
        ...$lesson, 'signal' => 'failed_test', 'occurrence_ref' => $second['item_id'], 'evidence' => [$restricted],
    ]));
    expect($report['structuredContent'])->toMatchArray(['id' => $id, 'case_result' => 'added']);

    $listed = ($this->tool)($reader, 'instituta_reviews', ['type' => 'lesson']);
    expect($listed['structuredContent']['lessons'][0])->toMatchArray([
        'proposal_id' => $id, 'case_count' => 1, 'score' => 4, 'review_version' => $version, 'signals' => ['user_correction'],
    ])->and(json_encode($listed))->not->toContain($restricted['item_id'], $second['item_id']);
    $prepared = ($this->tool)($reader, 'instituta_review_prepare', [
        'decisions' => [['proposal_id' => $id, 'decision' => 'approve', 'review_version' => $version]],
    ]);
    expect($prepared['structuredContent']['refused'] ?? $prepared['content'][0]['text'])->toBe([])
        ->and(json_encode($prepared))->not->toContain($restricted['item_id'], $second['item_id']);
});

it('delivers an approved lesson when supplemental evidence is :dataset', function (bool $isArchived): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $second = LessonEvidenceFixture::create($source, 'tasks/another.md');
    $supplement = LessonEvidenceFixture::create($source, 'tasks/supplement.md');
    if (! $isArchived) {
        Item::query()->whereKey($supplement['item_id'])->update(['visibility' => VisibilityEnum::Restricted->value]);
        ItemRevision::query()->whereKey($supplement['revision_id'])->update(['visibility' => VisibilityEnum::Restricted->value]);
    }

    $author = ['signal' => 'user_correction', 'occurrence_ref' => $this->record['item_id']];
    $id = ($this->propose)($author);
    $contributor = ($this->person)(RoleEnum::Owner);
    $contributorKey = ($this->key)($contributor, $contributor->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain:write']);
    $report = ($this->tool)($contributorKey, 'instituta_propose', ($this->lesson)(1, [
        ...$author, 'occurrence_ref' => $second['item_id'], 'evidence' => [$supplement],
    ]));
    expect($report['structuredContent'])->toMatchArray(['id' => $id, 'case_result' => 'added']);

    $reviewer = ($this->person)(RoleEnum::Owner);
    $reviewKey = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $review = ($this->tool)($reviewKey, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'][0];
    expect($review['case_previews'][1]['evidence'][0]['revision_id'])->toBe($supplement['revision_id']);
    $prepared = ($this->tool)($reviewKey, 'instituta_review_prepare', [
        'decisions' => [['proposal_id' => $id, 'decision' => 'approve', 'review_version' => $review['review_version']]],
    ])['structuredContent'];
    ($this->confirm)($reviewer, $prepared['decision_set_id']);
    $lesson = AgentLesson::query()->where('proposal_id', $id)->sole();
    expect($lesson->getRawOriginal('approval_case_digest'))->not->toBeNull();

    $recallKey = app(CreateApiKeyAction::class)->execute(
        principal: $this->ownerPrincipal, name: 'recall', scopeType: ScopeTypeEnum::Product, scopeId: $this->product->id,
        role: RoleEnum::Member, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read'], createdBy: $this->owner,
    )['plain'];
    $recall = fn (): array => ($this->tool)($recallKey, 'instituta_context', [
        'q' => 'Changing shared query number 1 used by several callers', 'product_id' => $this->product->id, 'activity_type' => 'coding',
    ])['structuredContent']['lessons'];
    if ($isArchived) {
        expect(array_column($recall(), 'lesson_id'))->toBe([$lesson->id]);
        Item::query()->whereKey($supplement['item_id'])->update(['status' => ItemStatusEnum::Deprecated->value]);
    }
    $recalled = $recall();
    expect(array_column($recalled, 'lesson_id'))->toBe([$lesson->id])
        ->and(json_encode($recalled))->not->toContain($supplement['item_id']);

    ItemRevision::query()->whereKey($supplement['revision_id'])->update(['withdrawn_at' => now()]);
    expect($recall())->toBe([]);
})->with(['outside the product key visibility' => false, 'archived by its contributor' => true]);

it('caps the case score per operator across keys without hiding their cases', function (): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $author = ['signal' => 'user_correction', 'occurrence_ref' => $this->record['item_id']];
    $id = ($this->propose)($author);
    $sameOperator = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);
    foreach (range(2, 10) as $number) {
        $pin = LessonEvidenceFixture::create($source, "tasks/record-{$number}.md");
        $key = $number % 2 === 0 ? $sameOperator : $this->agent;
        $result = ($this->tool)($key, 'instituta_propose', ($this->lesson)(1, [
            ...$author, 'occurrence_ref' => $pin['item_id'], 'evidence' => [$pin],
        ]));
        expect($result['structuredContent'])->toMatchArray(['id' => $id, 'case_result' => 'added']);
    }

    $reviewer = ($this->person)(RoleEnum::Owner);
    $reviewKey = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $list = fn (): array => ($this->tool)($reviewKey, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'][0];
    $review = $list();
    expect($review)->toMatchArray(['proposal_id' => $id, 'case_count' => 10, 'score' => 12])
        ->and($review['case_previews'][0])->not->toHaveKey('operator_key');

    $anotherOperator = ($this->person)(RoleEnum::Member);
    $otherKey = ($this->key)($anotherOperator, $anotherOperator->principals()->sole(), RoleEnum::Member, ['brain:read', 'brain:write']);
    $pin = LessonEvidenceFixture::create($source, 'tasks/record-11.md');
    $result = ($this->tool)($otherKey, 'instituta_propose', ($this->lesson)(1, [
        ...$author, 'occurrence_ref' => $pin['item_id'], 'evidence' => [$pin],
    ]));
    expect($result['structuredContent'])->toMatchArray(['id' => $id, 'case_result' => 'added'])
        ->and($list())->toMatchArray(['case_count' => 11, 'score' => 16]);
});

it('marks a prepared set stale if a new case arrives before the person confirms', function (): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $another = LessonEvidenceFixture::create($source, 'tasks/second.md');
    $lesson = ['signal' => 'user_correction', 'occurrence_ref' => $this->record['item_id']];
    $id = ($this->propose)($lesson);
    $reviewer = ($this->person)(RoleEnum::Owner);
    $review = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $version = ($this->tool)($review, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'][0]['review_version'];
    $prepared = ($this->tool)($review, 'instituta_review_prepare', [
        'decisions' => [['proposal_id' => $id, 'decision' => 'approve', 'review_version' => $version]],
    ])['structuredContent'];
    expect($prepared['refused'])->toBe([]);
    expect(($this->propose)([...$lesson, 'occurrence_ref' => $another['item_id'], 'evidence' => [$another]]))->toBe($id);

    ($this->confirm)($reviewer, $prepared['decision_set_id']);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open')
        ->and(ReviewDecisionEntry::query()->where('review_decision_set_id', $prepared['decision_set_id'])->sole()->reason)->toBe('changed');
});

it('lets an organisation key that a member created propose a lesson for a product it covers', function (): void {
    $member = User::factory()->create();
    $memberPrincipal = app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);
    $key = ($this->key)($member, $memberPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);

    $result = ($this->tool)($key, 'instituta_propose', ($this->lesson)(1));

    expect($result['structuredContent']['status'] ?? $result['content'][0]['text'])->toBe('open');
});

it('bounds the open lesson drafts one key can send without a signal', function (): void {
    $key = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Member, ['brain:read', 'brain:write']);

    $opened = 0;
    foreach (range(1, AgentLessonService::DEFAULT_OPEN_DRAFT_LIMIT + 5) as $number) {
        $opened += (($this->tool)($key, 'instituta_propose', ($this->lesson)($number))['structuredContent']['status'] ?? null) === 'open' ? 1 : 0;
    }

    expect($opened)->toBeLessThanOrEqual(AgentLessonService::DEFAULT_OPEN_DRAFT_LIMIT);
});

it('shows no more proposals on a review page than one decision set takes', function (): void {
    $pageSize = (new ReflectionClassConstant(ProposalQueryService::class, 'UI_PAGE_SIZE'))->getValue();

    expect($pageSize)->toBeLessThanOrEqual(PrepareReviewDecisionsAction::MAX_ENTRIES);
});

it('approves the lessons of several products with one organisation key and one confirmation', function (): void {
    $ids = [($this->propose)(), ($this->propose)(($this->sibling)()), ($this->propose)(($this->sibling)())];
    $reviewer = ($this->person)(RoleEnum::Owner);
    $review = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);

    $lessons = ($this->tool)($review, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'];
    expect(array_column($lessons, 'proposal_id'))->toBe($ids)
        ->and(array_column($lessons, 'product_id'))->toBe(array_map(static fn (string $id): string => Proposal::query()->findOrFail($id)->product_id, $ids))
        ->and($lessons[0]['product_name'])->toBe($this->product->name)
        ->and(array_column($lessons, 'can_approve'))->toBe([true, true, true]);

    $prepared = ($this->tool)($review, 'instituta_review_prepare', ['decisions' => array_map(static fn (string $id): array => ['proposal_id' => $id, 'decision' => 'approve'], $ids)])['structuredContent'];
    expect($prepared['refused'])->toBe([]);
    ($this->confirm)($reviewer, $prepared['decision_set_id']);

    expect(Proposal::query()->whereKey($ids)->pluck('status')->map->value->all())->toBe(['accepted', 'accepted', 'accepted'])
        ->and(AgentLesson::query()->whereNotNull('approved_at')->distinct()->count('product_id'))->toBe(3)
        ->and(($this->tool)($review, 'instituta_reviews', ['decision_set_id' => $prepared['decision_set_id']])['structuredContent']['decision_set']['entries'])->toHaveCount(3);
});

it('shows a client key the lessons of that client only', function (): void {
    $id = ($this->propose)();
    $foreign = ($this->propose)(($this->sibling)());
    $review = app(CreateApiKeyAction::class)->execute(
        principal: $this->ownerPrincipal, name: 'reviewer', scopeType: ScopeTypeEnum::Company, scopeId: $this->product->company_id, role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'brain-review:write'], createdBy: $this->owner,
    )['plain'];

    expect(array_column(($this->tool)($review, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'], 'proposal_id'))->toBe([$id])
        ->and(($this->tool)($review, 'instituta_review_prepare', ['decisions' => [['proposal_id' => $foreign, 'decision' => 'reject']]])['content'][0]['text'])->toStartWith('[not_found]');
});

it('keeps the issuer rule across products', function (): void {
    ($this->person)(RoleEnum::Owner);
    $id = ($this->propose)();
    $review = ($this->key)($this->owner, $this->ownerPrincipal, RoleEnum::Owner, ['brain:read', 'brain-review:write']);

    $lesson = ($this->tool)($review, 'instituta_reviews', ['type' => 'lesson'])['structuredContent']['lessons'][0];
    expect($lesson['can_approve'])->toBeFalse()->and($lesson['blocked_reason'])->toBe('lesson_issuer')
        ->and(($this->tool)($review, 'instituta_review_prepare', ['decisions' => [['proposal_id' => $id, 'decision' => 'approve']]])['structuredContent']['refused'][0]['reason'])->toBe('lesson_issuer');
});

it('lists, counts and opens lessons in the browser for people who may review their product', function (): void {
    $id = ($this->propose)();
    $other = ($this->propose)(($this->sibling)());
    $owner = ($this->person)(RoleEnum::Owner);

    ($this->browse)($owner, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->get(route('review.proposals.index', ['type' => 'lesson']))->assertInertia(fn (Assert $page) => $page
        ->has('proposals', 2)->where('proposals.0.id', $id)->where('proposals.0.title', 'List the callers of shared query 1 before the change.')
        ->where('proposals.0.product_name', $this->product->name)->where('proposals.1.id', $other)
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('review.open_proposals', 2)));
    $this->get(route('review.proposals.index', ['type' => 'change']))->assertInertia(fn (Assert $page) => $page->has('proposals', 0));
    // The header still selects the organisation.
    $this->get(route('review.proposals.show', $id))->assertInertia(fn (Assert $page) => $page->where('canDecide', true)->where('lesson.product_name', $this->product->name));
    $this->post(route('review.decisions.store'), ['decision' => 'reject', 'proposal_ids' => [$id, $other]])->assertSessionHasNoErrors();
    ($this->confirm)($owner, ReviewDecisionEntry::query()->firstOrFail()->review_decision_set_id);
    expect(Proposal::query()->whereKey([$id, $other])->where('status', 'rejected')->count())->toBe(2);
});

it('opens a product proposal from All companies and lists it with the organisation review', function (): void {
    $source = Source::query()->where('product_id', $this->product->id)->sole();
    $proposal = Proposal::factory()->create([
        'organisation_id' => $this->organisation->id, 'company_id' => $this->product->company_id, 'product_id' => $this->product->id,
        'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $this->product->id, 'source_id' => $source->id,
        'proposed_by_principal_id' => $this->ownerPrincipal->id, 'path' => 'notes/task-record.md', 'stable_key' => 'notes/task-record',
        'title' => 'Task record for review',
    ]);
    $owner = ($this->person)(RoleEnum::Owner);

    ($this->browse)($owner, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->get(route('review.proposals.show', $proposal->id))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('proposal.id', $proposal->id));
    $this->get(route('review.proposals.index', ['type' => 'change']))->assertInertia(fn (Assert $page) => $page
        ->has('proposals', 1)->where('proposals.0.id', $proposal->id)
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('review.open_proposals', 1)));

    $review = ($this->key)($owner, $owner->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:read']);
    expect(($this->tool)($review, 'instituta_reviews', [])['structuredContent']['counts']['proposals'])->toBe(1)
        ->and(array_column(($this->tool)($review, 'instituta_reviews', ['proposal_ids' => [$proposal->id]])['structuredContent']['proposals'], 'proposal_id'))->toBe([$proposal->id]);

    $stranger = ($this->person)(RoleEnum::Member);
    $productId = ($this->sibling)()['product_id'];
    createBrainGrant(['principal_id' => $stranger->principals()->sole()->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $productId], isOwner: true);
    ($this->browse)($stranger, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->get(route('review.proposals.show', $proposal->id))->assertNotFound();
    $this->get(route('review.proposals.index', ['type' => 'change']))->assertInertia(fn (Assert $page) => $page->has('proposals', 0));
});

it('pages through the proposals of the organisation and the lessons of its products in one order', function (): void {
    $expected = [];
    foreach (range(1, 4) as $day) {
        $this->travel(1)->days();
        $expected[] = ($this->propose)(number: $day);
        $this->travel(1)->minutes();
        $expected = [...$expected, ...Proposal::factory()->count(8)->sequence(static fn ($sequence): array => ['path' => "notes/{$day}-{$sequence->index}.md", 'stable_key' => "note-{$day}-{$sequence->index}"])->create([
            'organisation_id' => $this->organisation->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'proposed_by_principal_id' => $this->ownerPrincipal->id,
        ])->pluck('id')->all()];
    }
    ($this->browse)($this->owner, ScopeTypeEnum::Organisation, $this->organisation->id);
    $page = fn (string $url): array => $this->get($url)->assertOk()->viewData('page')['props'];

    $first = $page(route('review.proposals.index'));
    $second = $page($first['pagination']['next']);
    $ids = array_column([...$first['proposals'], ...$second['proposals']], 'id');
    expect($first['proposals'])->toHaveCount(20)->and($second['pagination']['next'])->toBeNull()
        ->and($ids)->toHaveCount(36)->toEqualCanonicalizing($expected)
        ->and(array_column($page($second['pagination']['previous'])['proposals'], 'id'))->toBe(array_column($first['proposals'], 'id'));
});

it('lets the owner of one product review its lessons from the organisation', function (): void {
    $id = ($this->propose)();
    ($this->propose)(($this->sibling)());
    $user = ($this->person)(RoleEnum::Member);
    createBrainGrant(['principal_id' => $user->principals()->sole()->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $this->product->id], isOwner: true);

    ($this->browse)($user, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->get(route('review.proposals.index', ['type' => 'lesson']))->assertInertia(fn (Assert $page) => $page->has('proposals', 1)->where('proposals.0.id', $id));
    $this->post(route('review.decisions.store'), ['decision' => 'approve', 'proposal_ids' => [$id]])->assertSessionHasNoErrors();
    ($this->confirm)($user, ReviewDecisionEntry::query()->sole()->review_decision_set_id);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('accepted');
});

it('hides lessons from members and from owners of another product or organisation', function (Closure $person): void {
    $id = ($this->propose)();
    [$user, $type, $scopeId] = $person();

    ($this->browse)($user, $type, $scopeId);
    $this->get(route('review.proposals.index', ['type' => 'lesson']))->assertInertia(fn (Assert $page) => $page->has('proposals', 0)
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('review.open_proposals', 0)));
    $this->get(route('review.proposals.show', $id))->assertNotFound();
    $this->patch(route('review.proposals.update', $id), ['status' => 'accepted'])->assertNotFound();
    $this->post(route('review.decisions.store'), ['decision' => 'reject', 'proposal_ids' => [$id]])->assertSessionHasErrors();
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open');
})->with([
    'member' => [fn (): array => [(test()->person)(RoleEnum::Member), ScopeTypeEnum::Organisation, test()->organisation->id]],
    'owner of another product' => [function (): array {
        $user = (test()->person)(RoleEnum::Member);
        $productId = (test()->sibling)()['product_id'];
        createBrainGrant(['principal_id' => $user->principals()->sole()->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $productId], isOwner: true);

        return [$user, ScopeTypeEnum::Organisation, test()->organisation->id];
    }],
    'owner of another organisation' => [function (): array {
        $organisation = Organisation::factory()->create();
        $user = tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner));

        return [$user, ScopeTypeEnum::Organisation, $organisation->id];
    }],
]);

it('approves and resumes a lesson on its page only with the second factor', function (): void {
    $id = ($this->propose)();
    $owner = ($this->person)(RoleEnum::Owner);
    ($this->browse)($owner, ScopeTypeEnum::Organisation, $this->organisation->id);
    $hash = fn (): string => $this->get(route('review.proposals.show', $id))->viewData('page')['props']['lesson']['review_hash'];
    $approval = ['status' => 'accepted', 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash()];

    // The page was opened with a recent password confirmation, which does not cover the approval.
    $this->withoutAutomaticIdentityConfirmation();
    $update = route('review.proposals.update', $id);
    $context = $this->patchJson($update, $approval)->assertStatus(423)->json('context');
    expect($context)->not->toBe('recent');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProofWithAuthenticator($context, $owner)['proof']];
    // The proof covers what the person confirmed and nothing else.
    $this->patchJson($update, [...$approval, 'note' => 'Changed afterwards.'], $proof)->assertStatus(423);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open');
    $this->patch($update, $approval, $proof)->assertSessionHasNoErrors();
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('accepted');

    $recall = route('review.proposals.lesson.update', $id);
    $this->withoutAutomaticIdentityConfirmation(false);
    $this->patch($recall, ['is_suspended' => true])->assertSessionHasNoErrors();
    $resume = ['is_suspended' => false, 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash()];
    $this->withoutAutomaticIdentityConfirmation();
    expect($this->patchJson($recall, $resume)->assertStatus(423)->json('context'))->not->toBe('recent')
        ->and(AgentLesson::query()->sole()->suspended_at)->not->toBeNull();
});

it('rejects a lesson with confirmation for that submission', function (): void {
    $id = ($this->propose)();
    $owner = ($this->person)(RoleEnum::Owner);
    ($this->browse)($owner, ScopeTypeEnum::Organisation, $this->organisation->id);
    $this->withoutAutomaticIdentityConfirmation();
    $this->identityProof('recent');
    $update = route('review.proposals.update', $id);
    $rejection = ['status' => 'rejected'];
    $context = $this->patchJson($update, $rejection)->assertStatus(423)->assertJsonPath('purpose', 'review.proposals.update')->json('context');
    expect($context)->not->toBe('recent');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];
    $this->patchJson($update, [...$rejection, 'note' => 'Changed after confirmation.'], $proof)->assertStatus(423);
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('open');
    $this->patch($update, $rejection, $proof)->assertSessionHasNoErrors();
    expect(Proposal::query()->findOrFail($id)->status->value)->toBe('rejected');
});

it('accepts 100 lesson choices and refuses a list of 101', function (): void {
    ($this->propose)();
    $proposal = Proposal::query()->sole();
    $lesson = AgentLesson::query()->sole();
    foreach (range(2, 101) as $number) {
        $id = (string) Str::uuid7();
        $copy = $proposal->replicate()->forceFill(['stable_key' => $id, 'path' => AgentLessonService::path($id)]);
        $copy->save();
        $lesson->replicate()->forceFill(['id' => $id, 'proposal_id' => $copy->id, 'takeaway' => 'Check handoff condition '.$number.'.'])->save();
    }
    $person = ($this->person)(RoleEnum::Owner);
    $review = ($this->key)($person, $person->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $decisions = Proposal::query()->orderBy('id')->pluck('id')->map(static fn (string $id): array => ['proposal_id' => $id, 'decision' => 'approve'])->all();

    $tooMany = ($this->tool)($review, 'instituta_review_prepare', ['decisions' => $decisions]);
    expect($tooMany['content'][0]['text'])->toStartWith('[validation_failed]');
    $response = ($this->tool)($review, 'instituta_review_prepare', ['decisions' => array_slice($decisions, 0, 100)]);
    $prepared = $response['structuredContent'] ?? throw new RuntimeException($response['content'][0]['text'] ?? 'No structured review response.');
    expect($prepared['refused'])->toBe([])
        ->and($prepared['entries'])->toHaveCount(100)
        ->and(ReviewDecisionEntry::query()->where('review_decision_set_id', $prepared['decision_set_id'])->count())->toBe(100)
        ->and(Proposal::query()->where('status', 'open')->count())->toBe(101);
});

it('prepares and confirms lessons of many products without a round of queries for each', function (): void {
    ($this->propose)();
    $lesson = AgentLesson::query()->sole();
    $proposal = Proposal::query()->sole();
    foreach (range(2, 25) as $number) {
        ['product_id' => $productId, 'evidence' => $evidence] = ($this->sibling)();
        $id = Str::uuid7()->toString();
        $place = ['product_id' => $productId, 'source_id' => Source::query()->where('product_id', $productId)->sole()->id];
        $copy = $proposal->replicate()->forceFill([
            ...$place, 'stable_key' => $id, 'path' => 'agent-lessons/'.$id.'.md', 'scope_id' => $productId, 'company_id' => Product::query()->findOrFail($productId)->company_id,
        ]);
        $copy->save();
        $lesson->replicate()->forceFill([...$place, 'id' => $id, 'proposal_id' => $copy->id, 'evidence' => $evidence, 'scope' => ['product_id' => $productId]])->save();
    }
    $reviewer = ($this->person)(RoleEnum::Owner);
    $review = ($this->key)($reviewer, $reviewer->principals()->sole(), RoleEnum::Owner, ['brain:read', 'brain-review:write']);
    $decisions = Proposal::query()->pluck('id')->map(static fn (string $id): array => ['proposal_id' => $id, 'decision' => 'approve'])->all();

    DB::enableQueryLog();
    $prepared = ($this->tool)($review, 'instituta_review_prepare', ['decisions' => $decisions])['structuredContent'];
    // About ten small reads for each lesson. Proving access to each one on its own took over eighty.
    expect(count(DB::getQueryLog()))->toBeLessThan(25 * 20);
    DB::disableQueryLog();

    ($this->confirm)($reviewer, $prepared['decision_set_id']);
    expect(Proposal::query()->where('status', 'accepted')->count())->toBe(25);
});

it('caps the ranked snapshot and reloads only the requested draft IDs', function (): void {
    $queue = app(AgentLessonQueueService::class);
    $limit = AgentLessonQueueService::SNAPSHOT_LIMIT;
    $entries = [];
    foreach (range(1, $limit + 2) as $position) {
        $id = (string) Str::uuid7();
        $entries[$id] = [
            'entry' => (new Proposal)->forceFill(['id' => $id, 'path' => 'lessons/'.$id, 'created_at' => now()->subMinutes($position)]),
            'draft' => null,
            'block' => null,
        ];
    }

    $loads = [];
    $initial = static function () use ($entries): iterable {
        yield from $entries;
    };
    $reload = static function (array $ids) use ($entries, &$loads): array {
        $loads[] = count($ids);

        return array_intersect_key($entries, array_flip($ids));
    };
    $filters = AgentLessonQueueFiltersData::fromInput([]);
    $first = $queue->page('test-queue', $filters, null, 2, $initial, $reload);
    $second = $queue->page('test-queue', $filters, $first['next_cursor'], 2, $initial, $reload);

    expect($first)->toMatchArray(['available' => $limit, 'total' => $limit + 2])
        ->and(array_keys($first['entries']))->toBe(array_slice(array_reverse(array_keys($entries)), 0, 2))
        ->and(array_keys($second['entries']))->toBe(array_slice(array_reverse(array_keys($entries)), 2, 2))
        ->and(max($loads))->toBe(2);
});
