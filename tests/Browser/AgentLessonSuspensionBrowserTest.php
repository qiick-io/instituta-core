<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('allows a reviewer to suspend and resume an approved lesson with the keyboard', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $account);
    $evidence = LessonEvidenceFixture::create($source);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $organisation->id));
    $token = app(CreateApiKeyAction::class)->execute(
        $principal, 'Lesson submission', ScopeTypeEnum::Product, $product->id, RoleEnum::Owner, VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    )['plain'];
    $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'instituta_propose', 'arguments' => [
            'kind' => 'lesson',
            'evidence' => [$evidence],
            'activity_type' => 'support',
            'outcome_kind' => 'mistake',
            'situation' => 'A return reply used an old help article.',
            'what_happened' => 'The draft omitted the eligibility condition.',
            'takeaway' => 'Check eligibility in the current article.',
            'scope' => ['product_id' => $product->id],
            'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
        ]],
    ], [
        'Accept' => 'application/json, text/event-stream',
        'Authorization' => 'Bearer '.$token,
    ])->assertOk()->assertJsonPath('result.structuredContent.status', 'open');

    $lesson = AgentLesson::query()->sole();
    $this->actingAs($account)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product',
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $hash = $this->get(route('review.proposals.show', $lesson->proposal_id))->viewData('page')['props']['lesson']['review_hash'];
    $this->patch(route('review.proposals.update', $lesson->proposal_id), [
        'status' => 'accepted',
        'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash,
    ])->assertSessionHasNoErrors();

    // The approval above gave the account an authenticator, which ended the earlier confirmation.
    $code = browserAuthenticatorCode($account);
    $this->identityProof('recent');
    $pending = visit(route('review.proposals.show', $lesson->proposal_id, absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $suspend = 'button:has-text("Suspend lesson recall")';
    $resume = 'button:has-text("Approve and resume recall")';
    $page->assertVisible($suspend)
        ->keys($suspend, 'Enter');
    confirmBrowserIdentity(chooseBrowserPassword($page));
    $page->waitForText('Lesson recall is suspended.')
        ->assertMissing($suspend)
        ->assertNotPresent('#lesson_check')
        ->keys('button:has-text("Resume recall")', 'Enter')
        ->assertVisible('[role="dialog"]')
        ->assertDisabled($resume)
        ->click('#lesson_check')
        ->click('[role="option"]:has-text("Keeps existing checks and steps")')
        ->assertNotPresent('[data-slot="select-content"]')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-resume-'.$scheme)
        ->keys($resume, 'Enter');
    confirmBrowserIdentityStrongly($page, $code);
    $page->waitForText('Suspend lesson recall')
        ->assertMissing($resume)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
