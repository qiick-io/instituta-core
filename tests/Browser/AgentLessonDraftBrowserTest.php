<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ApiKeyScopeEnum;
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

it('reviews similar drafts individually and allows removal after an origin disappears', function (string $scheme): void {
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
    $proposals = [];
    foreach (['Check eligibility in the current article.', 'Link the current article in the reply.'] as $index => $takeaway) {
        Item::factory()->create([
            'source_id' => $source->id, 'company_id' => $product->company_id, 'product_id' => $product->id,
            'stable_key' => 'ticket-'.$index, 'path' => 'tasks/ticket-'.$index.'.md',
        ]);
        $proposals[] = $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'instituta_propose', 'arguments' => [
                'evidence' => [$evidence],
                'kind' => 'lesson', 'activity_type' => 'support', 'outcome_kind' => 'mistake',
                'situation' => 'A return reply used an old help article.',
                'what_happened' => 'The draft omitted the eligibility condition.',
                'takeaway' => $takeaway,
                'scope' => ['product_id' => $product->id],
                'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
                'signal' => 'reopened_ticket', 'occurrence_ref' => 'ticket-'.$index,
            ]],
        ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$token])
            ->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');
    }

    $this->actingAs($account)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product',
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $code = browserAuthenticatorCode($account);
    $this->identityProof('recent');
    $pending = visit(route('review.proposals.show', $proposals[0], absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSee('Drafted from')
        ->assertSee('reopened ticket')
        ->assertSee('Reported from 2 separate tasks.')
        ->assertSee('1 similar draft waiting for review')
        ->assertSee('Link the current article in the reply.')
        ->click('#lesson_check')
        ->click('[role="option"]:has-text("Keeps existing checks and steps")')
        ->click('Approve lesson');
    confirmBrowserIdentityStrongly($page, $code);
    $page->waitForText('Accepted')
        ->assertSee('1 similar draft waiting for review')
        ->assertNoAccessibilityIssues()
        ->keys('a:has-text("Review this draft")', 'Enter')
        ->waitForText('Approve lesson')
        ->assertPathIs('/review/proposals/'.$proposals[1])
        ->assertNoJavaScriptErrors();
    expect(Proposal::query()->findOrFail($proposals[0])->status)->toBe(ProposalStatusEnum::Accepted)
        ->and(Proposal::query()->findOrFail($proposals[1])->status)->toBe(ProposalStatusEnum::Open);

    Item::query()->where('source_id', $source->id)->where('stable_key', 'ticket-0')->sole()->delete();
    $page->navigate(route('review.proposals.show', $proposals[0], absolute: false))
        ->click('Propose lesson removal')
        ->waitForText('Open')
        ->assertVisible('button:text-is("Accept")')
        ->click('button:text-is("Accept")')
        ->waitForText('Accepted');
    expect(Proposal::query()->where('action', 'delete')->sole()->status)->toBe(ProposalStatusEnum::Accepted);
})->with(['light', 'dark']);
