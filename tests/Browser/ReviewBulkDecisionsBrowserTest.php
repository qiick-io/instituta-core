<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/gap-review-helpers.php';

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

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id]);

    // The type filter shows lessons only.
    visit(route('review.proposals.index', ['type' => 'lesson'], absolute: false))->waitForText('agent-lessons/')->assertDontSee('Opening hours')->assertCount('[data-slot="table-body"] > tr', 3);

    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->waitForText('Opening hours')->assertCount('[data-slot="table-body"] > tr', 4)
        ->click('thead button[role="checkbox"]')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-list-'.$scheme)
        ->click('button:has-text("Approve")')
        ->waitForText('Include the eligibility condition.')
        ->assertSee('Confirm decisions')
        ->assertDontSee('Your agent prepared')
        // Closed, a lesson shows its takeaway only.
        ->assertDontSee('A return reply was drafted.')
        ->click('li:has-text("Include the eligibility condition.") button:has-text("Details")')
        ->assertSee('A return reply was drafted.')
        ->assertSee('Untrusted evidence.')
        ->assertVisible('a[href="'.route('explorer.show', ['item' => $evidence['item_id']], absolute: false).'"]')
        // Everything starts selected, and lessons start as keeping existing checks.
        ->assertSee('4 of 4 selected')
        ->assertVisible('button:has-text("Approve 4")')
        ->click('label:has-text("Select all")')
        ->assertDisabled('button:has-text("Nothing selected")')
        ->click('label:has-text("Select all")')
        ->click('li:has-text("Quote the order number.") button[role="checkbox"]')
        ->assertVisible('button:has-text("Approve 3")')
        // One answer for all lessons, and one lesson that keeps an answer of its own.
        ->click('li:has-text("Name the deadline.") button:has-text("Details")')
        ->click('li:has-text("Name the deadline.") button[role="combobox"]')
        ->click('[role="option"]:has-text("Removes a check or step")')
        ->wait(0.5)
        ->click('li:has-text("Name the deadline.") button[role="combobox"]')
        ->click('[role="option"]:has-text("Keeps existing checks")')
        ->wait(0.5)
        ->click('button[role="combobox"][id$="-lessons-check"]')
        ->click('[role="option"]:has-text("Removes a check or step")')
        ->assertDisabled('button:has-text("Explain the removed check")')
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
