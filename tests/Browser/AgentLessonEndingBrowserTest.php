<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('counts a draft as a repeat and closes the lesson with a rule', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $account);
    app(SettingsContract::class)->set([
        AgentLessonService::CAPTURE_ENABLED => true, AgentLessonSignalEnum::ReopenedTicket->settingKey() => true,
    ], ScopeRef::of('product', $product->id, $organisation->id));
    $token = app(CreateApiKeyAction::class)->execute(
        $principal, 'Lesson drafts', ScopeTypeEnum::Product, $product->id, RoleEnum::Owner, VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    )['plain'];
    $evidence = LessonEvidenceFixture::create($source);
    $cases = array_map(fn (string $name): string => LessonEvidenceFixture::create($source, "task-records/{$name}.md")['item_id'], ['one', 'two', 'three', 'better']);
    $rules = Source::factory()->for($organisation)->create([
        'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null,
        'trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative,
    ]);
    $rule = Item::factory()->for($rules)->create([
        'organisation_id' => $organisation->id, 'company_id' => null, 'product_id' => null, 'type' => 'rule', 'severity' => 'must', 'area' => 'rules',
        'status' => 'active', 'trust_level' => TrustLevelEnum::Authoritative, 'visibility' => VisibilityEnum::Internal, 'title' => 'State return eligibility',
    ]);
    $propose = fn (string $takeaway, array $signal): string => $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_propose', 'arguments' => [
            'evidence' => [$evidence], 'kind' => 'lesson', 'activity_type' => 'support', 'outcome_kind' => 'mistake',
            'situation' => 'A return reply used an old help article.', 'what_happened' => 'The draft omitted the eligibility condition.',
            'takeaway' => $takeaway, 'scope' => ['product_id' => $product->id],
            'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'), ...$signal,
        ]],
    ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$token])
        ->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    $this->actingAs($account)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $this->identityProof('recent');
    $published = $propose('Check eligibility in the current article.', []);
    $hash = $this->get(route('review.proposals.show', $published))->viewData('page')['props']['lesson']['review_hash'];
    $this->patch(route('review.proposals.update', $published), ['status' => 'accepted', 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash])
        ->assertSessionHasNoErrors();
    $lesson = AgentLesson::query()->where('proposal_id', $published)->sole();
    DB::table('agent_lesson_outcomes')->insert(array_map(fn (string $case): array => [
        'lesson_id' => $lesson->id, 'task_item_id' => $case, 'outcome' => 'repeated', 'delivery' => 'not_delivered', 'recorded_on' => now('UTC')->toDateString(),
    ], array_slice($cases, 0, 2)));
    DB::table('agent_lesson_outcomes')->insert([
        'lesson_id' => $lesson->id, 'task_item_id' => $cases[3], 'outcome' => 'helped', 'delivery' => 'delivered_before', 'recorded_on' => now('UTC')->toDateString(),
    ]);
    $draft = $propose('Quote the eligibility condition.', ['signal' => 'reopened_ticket', 'occurrence_ref' => $cases[2]]);

    // The approval above gave the account an authenticator, which ended the earlier confirmation.
    $this->identityProof('recent');
    $pending = visit(route('review.proposals.show', $draft, absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSee('Published lessons about a similar situation')
        ->assertNoAccessibilityIssues()
        ->click('Reject and count as a repeat');
    confirmBrowserIdentity(chooseBrowserPassword($page));
    $page->waitForText('Rejected')
        ->navigate(route('review.proposals.index', absolute: false))
        ->waitForText('Lessons ready to end')
        ->assertSee('helped 1 time')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-ready-'.$scheme)
        ->click('Promote to a rule')
        // The drawer opens with that ending, and the better result an agent reported is filled in.
        ->waitForText('Separate cases you checked (at least 3)')
        ->assertValue('#lesson_improvement', $cases[3])
        ->assertSee('An agent reported this one.')
        ->navigate(route('review.proposals.show', $published, absolute: false))
        ->assertNotPresent('#lesson_ending')
        ->press('Close this lesson')
        ->assertVisible('[data-slot="drawer-content"]')
        ->assertDisabled('[data-slot="drawer-footer"] button[type="submit"]')
        ->click('#lesson_ending')
        ->click('[role="option"]:has-text("A rule replaces it")')
        ->assertSee('Separate cases you checked (at least 3)');
    foreach (array_slice($cases, 0, 3) as $case) {
        $page->click('#lesson_case_'.$case);
    }
    $page->type('#lesson_reference', $rule->id)->type('#lesson_improvement', $cases[3])->click('#lesson_verified');

    // Escape with a draft asks first, and the draft survives.
    $page->keys('#lesson_verified', 'Escape')
        ->press('Keep editing')
        // The fading dialog is still in the page: axe would measure its half-transparent text.
        ->assertNotPresent('[role="alertdialog"]')
        ->assertAttribute('#lesson_verified', 'aria-checked', 'true')
        ->assertScript("document.querySelector('[data-slot=drawer-content]').scrollLeft === 0")
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-ending-'.$scheme)
        ->click('Close lesson');
    confirmBrowserIdentity(chooseBrowserPassword($page));
    $page->waitForText('A rule replaced this lesson.')
        ->assertSee('State return eligibility')
        ->assertDontSee('Suspend lesson recall')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors();
    $this->assertDatabaseHas('agent_lesson_endings', ['lesson_id' => $lesson->id, 'ending' => 'promoted_to_rule', 'reference_item_id' => $rule->id]);
})->with(['light', 'dark']);
