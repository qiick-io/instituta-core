<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\PrepareGapReviewDecisionsJob;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/gap-review-helpers.php';

it('guides a password-only owner to Security when a decision requires a second factor', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->plain = gapKey();
    $gap = openGap('Opening hours are missing');
    $prepared = gapTool('instituta_review_prepare', [
        'decisions' => [['gap_id' => $gap->id, 'decision' => 'dismiss']],
    ]);
    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs($this->owner);

    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('button:has-text("Dismiss 1")')
        ->waitForText('This action needs a passkey, or a password and an authenticator code.')
        ->assertVisible('[role="alertdialog"] a[href$="/settings/passkeys/recover"]')
        ->click('Set up passkey or 2FA');
    confirmBrowserIdentity($page, isDialog: false)->assertPathIs('/settings/security');

    expect($gap->fresh()->status)->toBe(GapReportStatusEnum::Open);
})->with(['light', 'dark']);

it('lets the owner stop a list while gap decisions are being checked', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    Queue::fake([PrepareGapReviewDecisionsJob::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->plain = gapKey();
    $decisions = collect(range(1, 21))->map(fn (int $number): array => [
        'gap_id' => openGap('Reply '.$number)->id,
        'decision' => 'answer_only',
        'gap_details' => ['answer' => 'A reply.'],
    ])->all();
    $prepared = gapTool('instituta_review_prepare', ['decisions' => $decisions]);
    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs($this->owner);

    $pending = visit(parse_url($prepared['review_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSee('Checking decisions')
        ->assertMissing('table')
        ->click('I did not ask for this')
        ->waitForText('You stopped this list and nothing was applied.')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

/** The full path of #784: the agent prepares over MCP, the person confirms once in the browser. */
it('confirms what the agent prepared with one second factor', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $this->plain = gapKey();
    [$approved, $rejected, $kept] = array_map(fn (string $path): Proposal => Proposal::factory()->for($this->organisation)->for($native)->create([
        'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'path' => $path, 'area' => 'inbox', 'action' => ProposalActionEnum::Create,
        'title' => 'Harmless', 'body' => "# Opening hours\n\nOpen until 18:00. See https://hours.example.test", 'proposed_by_principal_id' => $this->principal->id,
        'client_kind' => 'web', 'frontmatter_changes' => null,
    ]), ['hours.md', 'old.md', 'later.md']);
    $gap = openGap('Opening hours are missing', ['kind' => GapReportKindEnum::Missing]);
    $prepared = gapMcp('tools/call', ['name' => 'instituta_review_prepare', 'arguments' => ['decisions' => [
        ['proposal_id' => $approved->id, 'decision' => 'approve', 'note' => 'You asked for this one'],
        ['proposal_id' => $rejected->id, 'decision' => 'reject'],
        ['gap_id' => $gap->id, 'decision' => 'dismiss'],
        ['proposal_id' => $kept->id, 'decision' => 'approve'],
    ]]])->json('result.structuredContent');
    app('request')->attributes->remove('instituta.api_key');

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner);
    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Approve 2, reject 1, and dismiss 1')
        ->assertSee('Creates “hours.md”.')
        ->assertSee('4 of 4 selected')
        // The line says what happens. The text and the agent's note open under it.
        ->assertDontSee('Note prepared by the agent')
        ->click('tr:has-text("hours.md") button[aria-label="Details"]')
        ->assertSee('Medium risk')
        ->assertSee('https://hours.example.test')
        ->assertSee('Note prepared by the agent')
        // The proposed title is changed text, never the name of the entry.
        ->assertSee('title: Harmless')
        ->assertSee('Open until 18:00')
        // Each file's changes open and close with the shared accordion (#835).
        ->screenshot(true, 'review-decisions-'.$scheme)
        ->click('button[aria-expanded="true"]:has-text("Changes in hours.md")')
        ->click('button[aria-expanded="false"]:has-text("Changes in hours.md")')
        ->assertSee('Open until 18:00')
        ->assertMissing('a[href*="hours.example.test"]')
        ->click('tr:has-text("later.md") button[role="checkbox"]')
        ->assertNoAccessibilityIssues()
        ->click('button:has-text("Approve 1, reject 1, and dismiss 1")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Your decisions were applied')->assertSee('Left open')->assertNoJavaScriptErrors();
    expect($approved->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($rejected->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($kept->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(Item::query()->where('path', 'hours.md')->exists())->toBeTrue();
})->with(['light', 'dark']);

it('opens medium-risk approvals in a longer list prepared by an agent', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $this->plain = gapKey();
    $decisions = array_map(fn (int $number): array => [
        'proposal_id' => Proposal::factory()->for($this->organisation)->for($native)->create([
            'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id,
            'path' => 'workshop-'.$number.'.md', 'area' => 'inbox', 'action' => ProposalActionEnum::Create,
            'title' => 'Workshop hours', 'body' => "# Workshop hours\n\nOpen until 18:00.",
            'proposed_by_principal_id' => $this->principal->id, 'client_kind' => 'web', 'frontmatter_changes' => null,
        ])->id,
        'decision' => 'approve',
    ], range(1, 6));
    $prepared = gapMcp('tools/call', ['name' => 'instituta_review_prepare', 'arguments' => ['decisions' => $decisions]])
        ->assertJsonPath('result.structuredContent.state', 'waiting')->json('result.structuredContent');
    app('request')->attributes->remove('instituta.api_key');

    $this->actingAs($this->owner);
    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())
        ->assertSee('6 of 6 selected')->assertSee('Medium risk')->assertSee('Open until 18:00.')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('can select 94 gap dismissals and confirm them with one second factor', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->plain = gapKey();
    $decisions = array_map(fn (int $number): array => [
        'gap_id' => openGap('Gap sample '.$number)->id, 'decision' => 'dismiss',
    ], range(1, 94));
    $prepared = gapMcp('tools/call', ['name' => 'instituta_review_prepare', 'arguments' => ['decisions' => $decisions]])
        ->assertJsonPath('result.structuredContent.state', 'waiting')->json('result.structuredContent');
    app('request')->attributes->remove('instituta.api_key');

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner);
    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('94 of 94 selected')
        ->click('thead button[aria-label="Select all"]')->assertSee('0 of 94 selected')
        ->click('thead button[aria-label="Select all"]')->assertSee('94 of 94 selected')
        ->assertSee('Gap sample 94')->click('button:has-text("Dismiss 94")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Your decisions were applied')->assertNoJavaScriptErrors();
    expect(GapReport::query()->where('status', GapReportStatusEnum::Dismissed)->count())->toBe(94);
})->with(['light', 'dark']);

it('stops a list the person did not ask for on a phone', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->owner = User::factory()->create(['locale' => 'en']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $this->plain = gapKey();
    $proposal = Proposal::factory()->for($this->organisation)->for($native)->create([
        'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'path' => 'a-long-path-for-a-narrow-screen/opening-hours.md', 'area' => 'inbox',
        'action' => ProposalActionEnum::Create, 'title' => 'Hours', 'body' => "# Opening hours\n\n".str_repeat('Open until 18:00 every day. ', 12),
        'proposed_by_principal_id' => $this->principal->id, 'client_kind' => 'web', 'frontmatter_changes' => null,
    ]);
    $prepared = gapMcp('tools/call', ['name' => 'instituta_review_prepare', 'arguments' => ['decisions' => [['proposal_id' => $proposal->id, 'decision' => 'approve']]]])->json('result.structuredContent');
    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs($this->owner);

    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    ($scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode())->resize(320, 800)
        ->assertSee('Reference '.$prepared['reference'])
        ->assertSee('Open until 18:00')
        ->assertVisible('button:has-text("Approve 1")')
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'review-decisions-phone-'.$scheme)
        ->click('button:has-text("I did not ask for this")')
        ->waitForText('You stopped this list and nothing was applied.')
        ->assertVisible('a[href="'.route('api-keys.index', absolute: false).'"]:has-text("Open API keys")')
        ->assertMissing('button:has-text("Approve 1")')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
    expect($proposal->fresh()->status)->toBe(ProposalStatusEnum::Open);
})->with(['light', 'dark']);

it('keeps selected lesson decisions across pages of the filtered queue', function (): void {
    $organisation = Organisation::factory()->create();
    $person = User::factory()->create(['locale' => 'en']);
    $principal = app(GrantOrganisationAccessAction::class)->execute($person, $organisation, RoleEnum::Owner);
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $person);
    $pin = LessonEvidenceFixture::create($source, 'tasks/handoff.md');

    foreach (range(1, 21) as $number) {
        $lessonId = (string) Str::uuid7();
        $proposal = Proposal::factory()->for($organisation)->for($source)->create([
            'product_id' => $product->id, 'company_id' => $product->company_id,
            'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id,
            'stable_key' => $lessonId, 'path' => AgentLessonService::path($lessonId),
            'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open,
            'title' => AgentLessonService::TITLE, 'body' => AgentLessonService::SHELL,
            'proposed_by_principal_id' => $principal->id, 'client_kind' => 'web', 'frontmatter_changes' => null,
        ]);
        (new AgentLesson)->forceFill([
            'id' => $lessonId, 'proposal_id' => $proposal->id, 'source_id' => $source->id,
            'organisation_id' => $organisation->id, 'product_id' => $product->id, 'scope' => ['product_id' => $product->id],
            'activity_type' => 'support', 'outcome_kind' => 'success', 'evidence' => [$pin], 'expires_at' => now()->addDay(),
            'situation' => 'Handing over a customer reply.', 'what_happened' => 'The handoff included the answer and its source.',
            'takeaway' => 'Link the source for handoff '.$number.'.',
        ])->save();
    }

    $this->actingAs($person);
    $page = visit(route('review.proposals.index', ['type' => 'lesson', 'activity_type' => 'support'], absolute: false));
    $page->waitForText('Link the source for handoff 1.')
        ->click('tr:has-text("Link the source for handoff 1.") button[role="checkbox"]')
        ->click('button:has-text("Next")')
        ->waitForText('Link the source for handoff 21.')
        ->click('tr:has-text("Link the source for handoff 21.") button[role="checkbox"]')
        ->click('button:has-text("Reject")')
        ->waitForText('2 of 2 selected')
        ->assertSee('Link the source for handoff 1.')
        ->assertSee('Link the source for handoff 21.')
        ->assertNoJavaScriptErrors();

    expect(Proposal::query()->where('status', ProposalStatusEnum::Open)->count())->toBe(21);
});
