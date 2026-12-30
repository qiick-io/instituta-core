<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\Queue;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/gap-review-helpers.php';

it('archives selected gaps across pages after one browser identity confirmation', function (string $scheme): void {
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $oldest = openGap('Old report on the second page');
    $oldest->forceFill(['created_at' => now()->subDay()])->save();
    for ($index = 1; $index <= 25; $index++) {
        openGap('Report on the first page '.$index);
    }

    browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner)->withoutAutomaticIdentityConfirmation();
    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $archive = '[data-test="bulk-archive-gaps"]';
    $selectPage = 'thead button[aria-label="Select all"]';
    $page->click('[role="tab"]:has-text("Gaps")')
        ->assertQueryStringHas('kind', 'gap')
        ->click($selectPage)
        ->assertSee('25 selected')
        ->click('button:text-is("Next")')
        ->assertSee($oldest->summary)
        ->assertSee('25 selected')
        ->assertAttribute($selectPage, 'aria-checked', 'false')
        ->click($selectPage)
        ->assertSee('26 selected')
        ->click('[role="tab"]:has-text("All")')
        ->assertQueryStringMissing('kind')
        ->click('[role="tab"]:has-text("Gaps")')
        ->assertQueryStringHas('kind', 'gap')
        ->assertMissing($archive)
        ->fill('input[placeholder="Search gaps…"]', 'Old report')
        ->assertQueryStringHas('search', 'Old report')
        ->assertSee($oldest->summary)
        ->assertMissing($archive)
        ->fill('input[placeholder="Search gaps…"]', '')
        ->assertQueryStringMissing('search')
        ->click($selectPage)
        ->assertSee('25 selected')
        ->click('button:text-is("Next")')
        ->assertSee($oldest->summary)
        ->assertAttribute($selectPage, 'aria-checked', 'false')
        ->click($selectPage)
        ->assertSee('26 selected')
        ->click($archive)
        ->assertDisabled('[role="dialog"] button:text-is("Continue")')
        ->assertScript(<<<'JS'
            async function () {
                const dialogParts = document.querySelectorAll('[data-slot="dialog-content"], [data-slot="dialog-overlay"]');
                await Promise.all([...dialogParts].flatMap(part => part.getAnimations().map(animation => animation.finished)));
                return true;
            }
            JS)
        ->assertNoAccessibilityIssues()
        ->click('[role="dialog"] button[role="combobox"]')
        ->click('[role="option"]:has-text("Obsolete")')
        ->click('[role="dialog"] button:text-is("Continue")')
        ->waitForText('26 of 26 selected');

    expect($oldest->fresh()->status)->toBe(GapReportStatusEnum::Open)
        ->and(ReviewDecisionSet::query()->sole()->entries_count)->toBe(26);
    $code = browserAuthenticatorCode($this->owner);
    $page->click('header button:text-is("Archive 26")');
    confirmBrowserIdentityStrongly($page, $code);
    $page->waitForText('Your decisions were applied')->assertNoJavaScriptErrors();
    expect($oldest->fresh()->resolution)->toBe(['reason' => 'obsolete'])
        ->and(GapReport::query()->where('status', GapReportStatusEnum::Dismissed)->count())->toBe(26);
})->with(['light', 'dark']);

it('keeps focus visible on the narrow review tab strip', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    visit(route('review.proposals.index', absolute: false))->resize(320, 800)
        ->keys('[role="tab"]:has-text("All")', 'End')
        ->keys('[role="tab"]:has-text("Gaps")', 'Enter')
        ->assertQueryStringHas('kind', 'gap')
        ->waitForText('Gaps0')
        ->assertScript(<<<'JS'
            async function () {
                await new Promise(resolve => requestAnimationFrame(resolve));
                const tab = document.activeElement;
                const strip = tab.closest('[data-slot="tabs"]');
                return tab.getAttribute('aria-selected') === 'true' && strip !== null
                    && tab.getBoundingClientRect().right <= strip.getBoundingClientRect().right;
            }
            JS);
});

it('selects lessons and proposals and confirms them once, all selected at first', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($product, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $this->organisation->id));
    $evidence = LessonEvidenceFixture::create($native);
    $this->plain = gapKey(overrides: ['scopeType' => ScopeTypeEnum::Product, 'scopeId' => $product->id]);
    $propose = fn (array $arguments): Proposal => Proposal::query()->findOrFail(gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => $arguments])->json('result.structuredContent.id'));
    $note = $propose(['action' => 'create', 'target' => 'native', 'title' => 'Opening hours', 'path' => 'hours.md', 'body' => "# Hours\n\nOpen until 18:00."]);
    [$lesson, $kept, $left] = array_map(fn (string $takeaway): Proposal => $propose([
        'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 'A return reply was drafted.',
        'what_happened' => 'The draft omitted a condition.', 'takeaway' => $takeaway, 'scope' => ['product_id' => $product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ]), ['Include the eligibility condition.', 'Name the deadline.', 'Quote the order number.']);
    app('request')->attributes->remove('instituta.api_key');

    $reporter = Principal::factory()->for($this->organisation)->create();
    GapReport::query()->create([
        'organisation_id' => $this->organisation->id,
        'company_id' => $product->company_id,
        'product_id' => $product->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Holiday hours are missing',
        'reported_by_principal_id' => $reporter->id,
    ]);

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id]);

    // The type filter shows lessons only.
    visit(route('review.proposals.index', ['type' => 'lesson'], absolute: false))->waitForText('Include the eligibility condition.')->assertDontSee('Opening hours')->assertCount('[data-slot="table-body"] > tr', 3);
    visit(route('review.proposals.index', ['risk' => 'high'], absolute: false))
        ->assertSee('The risk filter hides gaps.')
        ->assertDontSee('Holiday hours are missing');

    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->waitForText('Opening hours')->assertCount('[data-slot="table-body"] > tr', 5)
        ->assertSee('Holiday hours are missing')
        ->assertSeeIn('[role="tab"]:has-text("All")', '5')
        ->assertSeeIn('[role="tab"]:has-text("Proposals")', '1')
        ->assertSeeIn('[role="tab"]:has-text("Lessons")', '3')
        ->assertSeeIn('[role="tab"]:has-text("Gaps")', '1')
        ->click('[role="tab"]:has-text("Proposals")')
        ->assertQueryStringHas('kind', 'proposal')
        ->assertCount('[data-slot="table-body"] > tr', 1)
        ->click('[role="tab"]:has-text("Gaps")')
        ->assertQueryStringHas('kind', 'gap')
        ->assertSee('Holiday hours are missing')
        ->assertCount('[data-slot="table-body"] > tr', 1)
        ->keys('[role="tab"]:has-text("Lessons")', 'Enter')
        ->assertQueryStringHas('kind', 'lesson')
        ->assertAttribute('[role="tab"]:has-text("Lessons")', 'aria-selected', 'true')
        ->assertScript('document.activeElement?.matches(\'[role="tab"][aria-selected="true"]\') === true')
        ->assertSee('Review lesson drafts before agents can recall them.')
        ->assertPresent('input[placeholder="Search lessons…"]')
        ->assertSeeIn('[data-slot="table-header"]', 'Product')
        ->assertDontSeeIn('[data-slot="table-header"]', 'Path')
        ->assertDontSeeIn('[data-slot="table-header"]', 'Action')
        ->assertDontSeeIn('[data-slot="table-header"]', 'Risk')
        ->assertDontSee('Native publishing')
        ->assertCount('[data-slot="filter-bar"]', 1)
        ->assertCount('[data-slot="table-body"] > tr', 3)
        ->assertDontSee('Opening hours')
        ->assertDontSee('Holiday hours are missing')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-lessons-'.$scheme)
        ->back()
        ->assertQueryStringHas('kind', 'gap')
        ->assertAttribute('[role="tab"]:has-text("Gaps")', 'aria-selected', 'true')
        ->click('[role="tab"]:has-text("All")')
        ->assertQueryStringMissing('kind')
        ->fill('input[placeholder="Search review items…"]', 'hours')
        ->assertQueryStringHas('search', 'hours')
        ->click('[role="tab"]:has-text("Proposals")')
        ->assertQueryStringHas('kind', 'proposal')
        ->assertQueryStringHas('search', 'hours')
        ->back()
        ->assertQueryStringMissing('kind')
        ->assertQueryStringHas('search', 'hours')
        ->fill('input[placeholder="Search review items…"]', '')
        ->assertQueryStringMissing('search')
        ->assertCount('[data-slot="table-body"] > tr', 5)
        ->click('thead button[role="checkbox"]')
        ->assertCount('[data-test^="bulk-"][data-slot="button"] > svg', 2)
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-list-'.$scheme)
        ->click('button:has-text("Approve")')
        ->waitForText('Include the eligibility condition.')
        ->assertSee('Confirm decisions')
        ->assertDontSee('Your agent prepared')
        ->assertVisible('[data-slot="card"]:has-text("Decision set"):has-text("Do the lessons you approve remove a check or step?")')
        ->fill('input[placeholder="Search entries…"]', 'eligibility')
        ->assertSee('Include the eligibility condition.')
        ->assertDontSee('Quote the order number.')
        ->assertSee('4 of 4 selected')
        ->fill('input[placeholder="Search entries…"]', '')
        // Closed, a lesson shows its takeaway only.
        ->assertDontSee('A return reply was drafted.')
        ->click('tr:has-text("Include the eligibility condition.") button[aria-label="Details"]')
        ->assertSee('A return reply was drafted.')
        ->assertSee('Untrusted evidence.')
        ->assertVisible('a[href="'.route('explorer.show', ['item' => $evidence['item_id']], absolute: false).'"]')
        // Everything starts selected, but nobody has answered for the lessons yet.
        ->assertSee('4 of 4 selected')
        ->assertDisabled('header button:text-is("Confirm decisions")')
        ->click('thead button[aria-label="Select all"]')
        ->assertSee('0 of 4 selected')
        ->assertDisabled('header button:text-is("Confirm decisions")')
        ->click('thead button[aria-label="Select all"]')
        ->click('tr:has-text("Quote the order number.") button[role="checkbox"]')
        ->assertDisabled('header button:text-is("Confirm decisions")')
        // One answer for all lessons, and one lesson that keeps an answer of its own.
        ->click('tr:has-text("Name the deadline.") button[aria-label="Details"]')
        ->click('tr:has-text("Name the deadline.") + tr button[role="combobox"]')
        ->click('[role="option"]:has-text("Removes a check or step")')
        ->wait(0.5)
        ->click('tr:has-text("Name the deadline.") + tr button[role="combobox"]')
        ->click('[role="option"]:has-text("Keeps existing checks")')
        ->wait(0.5)
        ->click('button[role="combobox"][id$="-lessons-check"]')
        ->click('[role="option"]:has-text("Removes a check or step")')
        // The shared field stays in the summary, with confirmation disabled until it is complete.
        ->assertDisabled('header button:text-is("Confirm decisions")')
        ->assertVisible('textarea[id$="-lessons-note"]')
        ->fill('textarea[id$="-lessons-note"]', 'The form checks it now.')
        // The list of the select closes with an animation.
        ->wait(0.5)
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-confirm-'.$scheme)
        ->click('button:has-text("Approve 3")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Your decisions were applied')->assertNoJavaScriptErrors();
    expect($note->fresh()->status)->toBe(ProposalStatusEnum::Accepted)->and($lesson->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($kept->fresh()->status)->toBe(ProposalStatusEnum::Accepted)->and($left->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(AgentLesson::query()->where('proposal_id', $lesson->id)->value('approval_reason'))->toBe('The form checks it now.')
        ->and(AgentLesson::query()->where('proposal_id', $kept->id)->value('approval_reason'))->toBeNull();
})->with(['light', 'dark']);

it('opens a lesson the agent marked and leaves it out of the shared answer', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($product, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $this->organisation->id));
    $evidence = LessonEvidenceFixture::create($native);
    $this->plain = gapKey(overrides: ['scopeType' => ScopeTypeEnum::Product, 'scopeId' => $product->id]);
    [$marked, $plain] = array_map(fn (string $takeaway): string => gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 'A return reply was drafted.',
        'what_happened' => 'The draft omitted a condition.', 'takeaway' => $takeaway, 'scope' => ['product_id' => $product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ]])->json('result.structuredContent.id'), ['Skip the second check.', 'Name the deadline.']);
    $prepared = gapTool('instituta_review_prepare', ['decisions' => [
        ['proposal_id' => $marked, 'decision' => 'approve', 'removes_check' => true], ['proposal_id' => $plain, 'decision' => 'approve'],
    ]]);
    app('request')->attributes->remove('instituta.api_key');

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner);
    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $noteField = 'tr:has-text("Skip the second check.") + tr textarea';
    Queue::fake([ProcessReviewDecisionsJob::class]);

    $page->assertSee('Your agent says it removes a check')
        ->assertVisible('[data-slot="card"]:has-text("Prepared with the key"):has-text("I did not ask for this")')
        ->assertVisible('tr:has-text("Skip the second check."):has-text("untick it to leave it open") button:has-text("Explain the removed check")')
        ->assertSee('Untrusted evidence.')
        ->assertVisible($noteField)
        ->assertMissing('tr:has-text("Name the deadline.") + tr button[role="combobox"]')
        ->assertDisabled('header button:text-is("Confirm decisions")')
        ->click('[data-slot="filter-bar"] button:has-text("Filters")')
        ->click('[role="option"]:has-text("Needs its own answer")')
        ->assertDontSee('Name the deadline.')
        ->assertSee('2 of 2 selected')
        ->click('button:text-is("Clear all")')
        ->assertSee('Name the deadline.')
        ->click('button[role="combobox"][id$="-lessons-check"]')
        ->click('[role="option"]:has-text("Keeps existing checks")')
        ->wait(0.5)
        ->assertDisabled('header button:text-is("Confirm decisions")')
        ->assertMissing('header:has-text("Skip the second check.")')
        ->assertMissing('header [title="Skip the second check."]')
        ->assertMissing('header button:has-text("Explain the removed check")')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-marked-lesson-'.$scheme)
        // The shared answer does not cover the marked lesson, also when its details are closed.
        ->click('tr:has-text("Skip the second check.") button[aria-label="Hide details"]')
        ->assertMissing($noteField)
        ->click('tr:has-text("Skip the second check.") button:has-text("Explain the removed check")')
        ->assertVisible($noteField.':focus')
        ->fill($noteField, 'The form checks it now.')
        ->click('button:has-text("Approve 2")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('0 of 2 entries processed');
    Queue::assertPushed(ProcessReviewDecisionsJob::class);
    (new ProcessReviewDecisionsJob($prepared['decision_set_id']))->handle(app(ConfirmReviewDecisionsAction::class));
    $page->waitForText('Your decisions were applied')->assertNoJavaScriptErrors();
    expect(AgentLesson::query()->where('proposal_id', $marked)->value('approval_reason'))->toBe('The form checks it now.')
        ->and(AgentLesson::query()->where('proposal_id', $plain)->value('approval_reason'))->toBeNull();
})->with(['light', 'dark']);

it('names a selected lesson that cannot be decided in the list and links to its page', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $product = Product::factory()->for(Company::factory()->for($this->organisation))->create(['name' => 'Return desk']);
    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($product, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $this->organisation->id));
    $this->plain = gapKey(overrides: ['scopeType' => ScopeTypeEnum::Product, 'scopeId' => $product->id]);
    $propose = function (string $record, string $takeaway) use ($native, $product): array {
        $evidence = LessonEvidenceFixture::create($native, $record);
        gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
            'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 'A return reply was drafted.',
            'what_happened' => 'The draft omitted a condition.', 'takeaway' => $takeaway, 'scope' => ['product_id' => $product->id],
            'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'), 'signal' => 'user_correction', 'occurrence_ref' => $evidence['item_id'],
        ]])->assertJsonPath('result.structuredContent.status', 'open');

        return $evidence;
    };
    $propose('task-records/kept.md', 'Include the eligibility condition.');
    $deleted = $propose('task-records/deleted.md', 'Name the deadline.');
    Item::query()->whereKey($deleted['item_id'])->sole()->delete();
    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs($this->owner)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id]);

    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->waitForText('Decide on its page')
        ->click('thead button[role="checkbox"]')
        ->click('button:has-text("Approve")')
        ->waitForText('1 selected entry is not in this list')
        ->assertSee('Include the eligibility condition.')
        ->assertSee('Lesson for Return desk from')
        ->assertSee('You can only reject it on its own page.')
        ->assertDontSee('Name the deadline.')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-left-out-'.$scheme)
        ->click('Open and decide it');
    confirmBrowserIdentity($page);
    $page->waitForText('the lesson can only be rejected')
        ->assertVisible('button:has-text("Reject")');

    // Alone it makes no list, and the page says so.
    $alone = visit(route('review.proposals.index', absolute: false));
    $alone = $scheme === 'dark' ? $alone->inDarkMode() : $alone->inLightMode();
    $alone->waitForText('Decide on its page')
        ->click('tr:has-text("Decide on its page") button[role="checkbox"]')
        ->click('button:has-text("Approve")')
        ->waitForText('No list was created. The selected entry cannot be decided here')
        ->assertVisible('a:has-text("Open and decide it")')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-no-list-'.$scheme)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
