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
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('shows one lesson as a review screen before and after its approval', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    $account = User::factory()->create(['locale' => 'en']);
    $organisation = Organisation::factory()->create();
    $product = Product::factory()->for(Company::factory()->for($organisation))->create(['name' => 'Returns desk']);
    $principal = app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $account);
    app(SettingsContract::class)->set([
        AgentLessonService::CAPTURE_ENABLED => true, AgentLessonService::RECALL_ENABLED => true, AgentLessonSignalEnum::ReopenedTicket->settingKey() => true,
    ], ScopeRef::of('product', $product->id, $organisation->id));
    $token = app(CreateApiKeyAction::class)->execute(
        $principal, 'Lesson drafts', ScopeTypeEnum::Product, $product->id, RoleEnum::Owner, VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    )['plain'];
    $task = LessonEvidenceFixture::create($source, 'task-records/return-reply.md');
    $takeaway = 'Before you answer a return request, open the current help article and quote its eligibility condition in the first paragraph.';
    $proposal = $this->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_propose', 'arguments' => [
            'evidence' => [$task], 'kind' => 'lesson', 'activity_type' => 'support', 'outcome_kind' => 'mistake',
            'situation' => 'A return reply was drafted from a help article that had been replaced two weeks earlier.',
            'what_happened' => 'The draft left out the eligibility condition, and the customer had to write a second time.',
            'takeaway' => $takeaway, 'scope' => ['product_id' => $product->id],
            'expires_at' => now('UTC')->addDays(20)->format('Y-m-d\TH:i:s\Z'),
            'signal' => 'reopened_ticket', 'occurrence_ref' => $task['item_id'],
        ]],
    ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$token])
        ->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    $this->actingAs($account)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $code = browserAuthenticatorCode($account);
    $this->identityProof('recent');
    $pending = visit(route('review.proposals.show', $proposal, absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $fitsWidth = '() => document.documentElement.scrollWidth <= window.innerWidth';
    $approve = 'button:has-text("Approve lesson")';
    $page->resize(1440, 1000)
        ->assertSeeIn('h2:has-text("Takeaway for recall") + blockquote', $takeaway)
        ->assertSee('Untrusted evidence.')
        ->assertSee('Returns desk')
        ->assertSee('Expires in 20 days')
        ->assertSee('reopened ticket')
        ->assertDisabled($approve)
        // Situation and result share a row on a wide screen.
        ->assertScript('() => { const [first, second] = document.querySelectorAll("dl blockquote"); return first.getBoundingClientRect().top === second.getBoundingClientRect().top; }')
        ->assertScript($fitsWidth)
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-review-open-'.$scheme)
        ->resize(390, 844)
        ->assertScript($fitsWidth)
        ->assertScript('() => { const [first, second] = document.querySelectorAll("dl blockquote"); return first.getBoundingClientRect().bottom < second.getBoundingClientRect().top; }')
        // The decision comes before the records and the history, without scrolling past them.
        ->assertScript('() => { const top = (id) => document.getElementById(id).getBoundingClientRect().top; return top("lesson-decision") < top("lesson-records") && top("lesson-decision") < top("lesson-history"); }')
        ->assertNoAccessibilityIssues()
        ->screenshot(true, 'lesson-review-open-phone-'.$scheme)
        ->resize(1440, 1000)
        ->click('#lesson_check')
        ->click('[role="option"]:has-text("Removes a check or step")')
        ->assertSeeIn('label[for="decision_note"]', 'Reason for removing the check or step')
        ->assertDisabled($approve)
        ->click('#lesson_check')
        ->click('[role="option"]:has-text("Keeps existing checks and steps")')
        ->keys($approve, 'Enter');
    confirmBrowserIdentityStrongly($page, $code);
    $page->waitForText('Lesson recall is available.');

    $lesson = AgentLesson::query()->where('proposal_id', $proposal)->sole();
    $case = LessonEvidenceFixture::create($source, 'task-records/second-reply.md')['item_id'];
    DB::table('agent_lesson_outcomes')->insert([
        'lesson_id' => $lesson->id, 'task_item_id' => $case, 'occurrence_key' => $case, 'outcome' => 'repeated', 'delivery' => 'not_delivered', 'recorded_on' => now('UTC')->toDateString(),
    ]);
    // As after a change of the rules the approval was bound to. Markup in a lesson is text to read, never markup of the page.
    $markup = 'Quote the <b>current</b> eligibility condition in the first paragraph.';
    DB::table('agent_lessons')->where('id', $lesson->id)->update(['approval_fingerprint' => str_repeat('0', 64), 'takeaway' => $markup]);
    $headerButtons = '() => [...document.querySelectorAll("header button")].map((button) => button.textContent.trim()).filter((label) => /lesson/.test(label)).join("|")';
    $page->navigate(route('review.proposals.show', $proposal, absolute: false))
        ->waitForText('Needs a new review')
        ->assertSeeIn('h2:has-text("Takeaway for recall") + blockquote', $markup)
        ->assertSee('Suspend recall, then approve and resume')
        ->assertScript('() => [...document.querySelectorAll("dt")].find((term) => term.textContent === "Repeats reported").nextElementSibling.textContent', '1')
        ->assertVisible('header button:has-text("Suspend lesson recall")')
        ->assertVisible('header button:has-text("Close this lesson")')
        ->assertNotPresent('#decision_note')
        ->assertDontSee($lesson->id)
        ->keys('button:has-text("Technical details")', 'Enter')
        ->assertSee($lesson->id)
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-review-published-'.$scheme)
        ->assertScript($headerButtons, 'Propose lesson removal|Close this lesson|Suspend lesson recall')
        ->resize(390, 844)
        // The header bar scrolls on a phone, so the control that stops recall comes first and can be tapped without scrolling.
        ->assertScript($headerButtons, 'Suspend lesson recall|Propose lesson removal|Close this lesson')
        ->assertScript('() => { const button = [...document.querySelectorAll("header button")].find((item) => item.textContent.includes("Suspend lesson recall")); const { left, top, width, height } = button.getBoundingClientRect(); return button.contains(document.elementFromPoint(left + width / 2, top + height / 2)); }')
        ->assertScript($fitsWidth)
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'lesson-review-published-phone-'.$scheme)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
