<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\User;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/gap-review-helpers.php';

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
        ->click('li:has-text("hours.md") button:has-text("Details")')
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
        ->click('li:has-text("later.md") button[role="checkbox"]')
        ->assertNoAccessibilityIssues()
        ->click('button:has-text("Approve 1, reject 1, and dismiss 1")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Your decisions were applied')->assertSee('Left open')->assertNoJavaScriptErrors();
    expect($approved->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($rejected->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($kept->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(Item::query()->where('path', 'hours.md')->exists())->toBeTrue();
})->with(['light', 'dark']);
