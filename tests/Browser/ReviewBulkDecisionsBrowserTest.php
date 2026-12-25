<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\Item;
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

it('selects lessons and proposals, reads each lesson and confirms once', function (string $scheme): void {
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
    $lesson = $propose([
        'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 'A return reply was drafted.',
        'what_happened' => 'The draft omitted a condition.', 'takeaway' => 'Include the eligibility condition.', 'scope' => ['product_id' => $product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ]);
    app('request')->attributes->remove('instituta.api_key');

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner)->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id]);

    // The type filter shows lessons only.
    visit(route('review.proposals.index', ['type' => 'lesson'], absolute: false))->waitForText('agent-lessons/')->assertDontSee('Opening hours')->assertCount('[data-slot="table-body"] > tr', 1);

    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->waitForText('Opening hours')->assertCount('[data-slot="table-body"] > tr', 2)
        ->click('thead button[role="checkbox"]')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-list-'.$scheme)
        ->click('button:has-text("Approve")')
        ->waitForText('Include the eligibility condition.')
        ->assertSee('Confirm decisions')
        ->assertDontSee('Your agent prepared')
        ->assertVisible('a[href="'.route('explorer.show', ['item' => $evidence['item_id']], absolute: false).'"]')
        // The lesson starts unticked, and a ticked one needs its answer.
        ->assertVisible('button:has-text("Approve 1")')
        ->click('li:has-text("Include the eligibility condition.") button[role="checkbox"]')
        ->assertDisabled('button:has-text("Answer for each lesson")')
        ->click('li:has-text("Include the eligibility condition.") button[role="combobox"]')
        ->click('[role="option"]:has-text("Removes a check or step")')
        ->assertDisabled('button:has-text("Answer for each lesson")')
        ->fill('li:has-text("Include the eligibility condition.") textarea', 'The form checks it now.')
        // The list of the select closes with an animation.
        ->wait(0.5)
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-bulk-confirm-'.$scheme)
        ->click('button:has-text("Approve 2")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Your decisions were applied')->assertNoJavaScriptErrors();
    expect($note->fresh()->status)->toBe(ProposalStatusEnum::Accepted)->and($lesson->fresh()->status)->toBe(ProposalStatusEnum::Accepted);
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
