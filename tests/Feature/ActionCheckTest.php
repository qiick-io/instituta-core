<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Activity;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use App\Services\ActionCheckService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Laravel\Ai\Embeddings;
use Laravel\Mcp\Enums\ProtocolVersion;
use Tests\Support\McpOutputSchemaAssertions;

/**
 * "Check before acting" (PR 4a of the five agent features): advice found by the retrieval of
 * instituta_context, never a permission, and no stored text.
 */
beforeEach(function (): void {
    skipUnlessKeywordSearchSupported();
    config(['instituta.mcp.enabled' => true, 'ai.embeddings.enabled' => false]);

    $this->brainPath = storage_path('framework/testing/action-check-'.uniqid());
    $documents = [
        'rules/refund-approval.md' => "---\ntitle: Refund approval\ntype: rule\nseverity: must\narea: support\nvisibility: internal\n---\n\n# Refund approval\n\nA refund above the agreed threshold needs the approval of a team lead before the money is returned to the customer.\n",
        'decisions/supplier-contracts.md' => "---\ntitle: Supplier contract cancellation\ntype: decision\narea: legal\nvisibility: internal\n---\n\n## Decision\n\nCancel a supplier contract only after the legal team has confirmed the notice period in writing.\n",
        'rules/payroll-export.md' => "---\ntitle: Payroll export\ntype: rule\nseverity: must\narea: administration\nvisibility: restricted\n---\n\n# Payroll export\n\nExport the payroll spreadsheet only to the accountant mailbox named in the finance handbook.\n",
        'rules/rule-export.md' => "---\ntitle: Rule export\ntype: rule\nseverity: must\narea: agents\nvisibility: internal\n---\n\n# Rule export\n\nExport approved rules only after the agent opens a pull request for a person on the team to approve.\n",
        'rules/self-hosted-release.md' => "---\ntitle: Self-hosted release\ntype: rule\nseverity: must\narea: product-operations\nvisibility: internal\n---\n\n# Self-hosted release\n\nA self-hosted release starts from a tagged commit after the team merges the release pull request from a feature branch.\n",
        'rules/open-pull-request.md' => "---\ntitle: Open a pull request into develop\ntype: rule\nseverity: must\narea: agents\nvisibility: internal\n---\n\n# Open a pull request into develop\n\nOpen a pull request and let a person approve it before anything is merged.\n",
    ];
    foreach ($documents as $path => $content) {
        File::ensureDirectoryExists(dirname($this->brainPath.'/'.$path));
        File::put($this->brainPath.'/'.$path, $content);
    }

    $this->organisation = Organisation::factory()->create();
    $source = app(SourceRegistryService::class)->add($this->organisation, 'Handbook', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null);
    $source->forceFill(['trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative])->save();
    app(SourceSyncService::class)->sync($source->fresh());

    $this->principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $this->principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $this->plain = app(CreateApiKeyAction::class)->execute(principal: $this->principal, name: 'checker', scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id, role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, expiresAt: now()->addDay())['plain'];
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

/** @param array<string, mixed> $arguments */
function checkAction(string $plainKey, array $arguments): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_check', 'arguments' => $arguments]], [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0],
        'Authorization' => 'Bearer '.$plainKey,
    ])->assertOk();
}

it('returns the governing rule for a covered action and never a permission', function (): void {
    $schemas = McpOutputSchemaAssertions::fromDiscovery(test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0], 'Authorization' => 'Bearer '.$this->plain,
    ]));
    $response = checkAction($this->plain, ['action_description' => 'Return a refund above the threshold to the customer', 'activity_type' => 'support']);
    $schemas->assertOutput('instituta_check', $response);
    $answer = $response->json('result.structuredContent');

    expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_GUIDANCE_FOUND)
        ->and(array_column(array_column($answer['rules'], 'citation'), 'path'))->toBe(['rules/refund-approval.md'])
        ->and($answer['next_step'])->toBe(ActionCheckService::NEXT_STEP_GUIDANCE_FOUND)
        ->and($answer)->toHaveKeys(['lessons', 'session', 'snapshot'])
        ->and($answer)->not->toHaveKeys(['allowed', 'permitted', 'q', 'sections']);

    $audit = Activity::query()->where('event', 'action_check.mcp_call')->sole();
    expect($audit->properties['outcome'])->toBe('guidance_found')
        ->and($audit->properties['rule_count'])->toBe(1)
        ->and(ContractCall::query()->where('tool_or_endpoint', 'instituta_check')->count())->toBe(1);
});

it('returns a governing decision that matches as strictly as a rule', function (): void {
    $answer = checkAction($this->plain, ['action_description' => 'Cancel the supplier contract with the packaging vendor'])->json('result.structuredContent');

    expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_GUIDANCE_FOUND)
        ->and($answer['rules'])->toBe([])
        ->and(array_column(array_column($answer['decisions'], 'citation'), 'path'))->toBe(['decisions/supplier-contracts.md']);
});

it('returns a rule written in the same common words as the action it governs', function (string $action): void {
    $answer = checkAction($this->plain, ['action_description' => $action])->json('result.structuredContent');

    expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_GUIDANCE_FOUND)
        ->and(array_column(array_column($answer['rules'], 'citation'), 'path'))->toBe(['rules/open-pull-request.md']);
})->with([
    'Open a pull request',
    'Push a feature branch and open a pull request into develop',
    'Open a pull request into develop for review',
    'Open the pull request into develop',
    'open pull request into develop',
]);

it('answers needs_person for a weak match, a missing rule and a hidden rule alike', function (): void {
    $answers = array_map(fn (string $action): array => checkAction($this->plain, ['action_description' => $action])->json('result.structuredContent'), [
        'weak' => 'Send the monthly newsletter to every customer',
        'missing' => 'Rename the shared design folder',
        'hidden' => 'Export the payroll spreadsheet to the accountant mailbox',
        'pull-request' => 'Push a feature branch and open a pull request about develop',
    ]);

    foreach ($answers as $answer) {
        expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_NEEDS_PERSON)
            ->and($answer['rules'])->toBe([])
            ->and($answer['decisions'])->toBe([])
            ->and($answer['next_step'])->toBe(ActionCheckService::NEXT_STEP_NEEDS_PERSON)
            ->and(json_encode($answer))->not->toContain('payroll-export');
    }
});

it('keeps unrelated rules out of a scratch-file archive check', function (): void {
    checkAction($this->plain, ['action_description' => 'Archive local scratch files in a local directory'])
        ->assertJsonPath('result.structuredContent.outcome', ActionCheckService::OUTCOME_NEEDS_PERSON)
        ->assertJsonPath('result.structuredContent.rules', []);
});

it('keeps no description text in the database, logs or audit, also when it refuses one', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.json_encode($event->context);
    });

    checkAction($this->plain, ['action_description' => 'Return a refund above the threshold to the customer zephyrquill']);
    checkAction($this->plain, ['action_description' => str_repeat('zephyrquill ', 100)])->assertJsonPath('result.isError', true);
    checkAction($this->plain, ['action_description' => 'Refund zephyrquill', 'allowed' => true])->assertJsonPath('result.isError', true);

    $stored = '';
    foreach (DB::select("select name from sqlite_master where type = 'table'") as $table) {
        $stored .= json_encode(DB::table($table->name)->get());
    }

    expect($stored)->not->toContain('zephyrquill')
        ->and(implode("\n", $logged))->not->toContain('zephyrquill')
        ->and(Activity::query()->where('event', 'action_check.mcp_call')->orderBy('id')->get()->map(fn (Activity $row): mixed => $row->properties['outcome'])->all())
        ->toBe(['guidance_found', 'validation_failed', 'validation_failed']);
});

it('checks an action from the Resolved page without lessons, sessions or a gap', function (): void {
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $this->organisation, RoleEnum::Owner);

    $answer = $this->actingAs($user)->postJson(route('resolved.check'), ['action_description' => 'Return a refund above the threshold to the customer'])
        ->assertOk()->json();

    expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_GUIDANCE_FOUND)
        ->and($answer)->not->toHaveKeys(['lessons', 'session'])
        ->and(DB::table('gap_reports')->count())->toBe(0);

    $this->actingAs($user)->postJson(route('resolved.check'), ['action_description' => str_repeat('a', ActionCheckService::MAX_DESCRIPTION_LENGTH + 1)])
        ->assertUnprocessable();
});

it('refuses an invalid form post with JSON and flashes no description into the session', function (): void {
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $this->organisation, RoleEnum::Owner);

    $response = $this->actingAs($user)->post(route('resolved.check'), [
        'action_description' => str_repeat('zephyrquill ', 100),
    ])->assertStatus(422);

    expect($response->headers->get('Location'))->toBeNull()
        ->and(json_encode(session()->all()))->not->toContain('zephyrquill');
});

it('keeps action descriptions local and returns lexical context without provider error text', function (): void {
    config(['ai.embeddings.enabled' => true, 'ai.embeddings.dimensions' => 2]);
    Embeddings::fake(function (): never {
        throw new RequestException(new Response(new Psr7Response(400, [], '{"error":"cannot embed zephyrquill"}')));
    });
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event;
    });

    // Keyword only: a semantic hit has no absolute floor, so it never makes the outcome guidance_found.
    $answer = checkAction($this->plain, ['action_description' => 'Rename the shared design folder zephyrquill'])->json('result.structuredContent');
    expect($answer['outcome'])->toBe(ActionCheckService::OUTCOME_NEEDS_PERSON);
    Embeddings::assertNothingGenerated();

    $task = 'Return a refund above the agreed threshold to the customer zephyrquill';
    test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_context', 'arguments' => ['q' => $task]]], [
        'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0], 'Authorization' => 'Bearer '.$this->plain,
    ])->assertOk()
        ->assertJsonPath('result.isError', false)
        ->assertJsonPath('result.structuredContent.mode', 'keyword')
        ->assertJsonPath('result.structuredContent.rules.0.citation.path', 'rules/refund-approval.md')
        ->assertDontSee('cannot embed zephyrquill');

    $failure = collect($logged)->sole('message', 'brain.query_embedding_failed');
    expect($failure->context)->toMatchArray(['exception_type' => RequestException::class])
        ->and(json_encode($logged))->not->toContain('zephyrquill');
});

it('selects the exception of a product whose name contains a function word', function (): void {
    $company = Company::factory()->create(['organisation_id' => $this->organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'slug' => 'torre-della-luce', 'name' => 'Torre della Luce']);
    $sibling = Product::factory()->create(['company_id' => $company->id, 'slug' => 'torre-luce', 'name' => 'Torre Luce']);
    foreach (['fleet' => null, 'torre' => $product, 'luce' => $sibling] as $name => $owner) {
        $path = $this->brainPath.'/products/'.$name;
        File::ensureDirectoryExists($path);
        File::put($path."/shade-{$name}.md", "---\ntitle: Shade storage {$name}\ntype: rule\nseverity: must\narea: shade-policy\nresolution_key: shade.storage\n---\n\n## Shade storage\n\nStore the shade the {$name} way.\n");
        $source = app(SourceRegistryService::class)->add($this->organisation, 'Shade '.$name, SourceProviderEnum::Local, localPath: $path, ref: null,
            scopeType: $owner === null ? ScopeTypeEnum::Organisation : ScopeTypeEnum::Product,
            companyId: $owner === null ? null : $company->id, productId: $owner?->id);
        $source->forceFill(['trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative])->save();
        app(SourceSyncService::class)->sync($source->fresh());
    }

    $paths = fn (string $action): array => array_column(array_column(
        checkAction($this->plain, ['action_description' => $action])->json('result.structuredContent.rules'), 'citation'), 'path');

    // The filtered text reads "Torre Luce", which names the sibling. Product inference uses the original text.
    expect($paths('Plan the Torre della Luce shade storage'))->toBe(['shade-torre.md'])
        ->and($paths('Plan the shade storage'))->toBe(['shade-fleet.md']);
});

it('ignores the change verbs of a Git workflow action but keeps a rule on its subject', function (): void {
    $export = 'An agent opens the pull request that puts approved rules into a repository. Before every push, check who can read the target repository. Read the full rule for its other conditions.';
    $refunds = 'A refund above 200 euros needs the approval of a team lead before the money is returned.';

    expect(ActionCheckService::coversAction('Fix the read tool, push the branch and open a PR', $export, 'Export approved rules'))->toBeFalse()
        ->and(ActionCheckService::coversAction('Fix the export of approved rules and open a PR', $export, 'Export approved rules'))->toBeTrue()
        // One subject word in the statement still applies when the action also pushes and opens a PR.
        ->and(ActionCheckService::coversAction('Issue a refund to the customer', $refunds, 'Payout approval'))->toBeTrue()
        ->and(ActionCheckService::coversAction('Issue a refund to the customer, then push the branch and open a PR', $refunds, 'Payout approval'))->toBeTrue()
        ->and(ActionCheckService::coversAction('Add a password to the repository for the tests', 'Never store API keys or passwords in the repository.', 'Secrets in code'))->toBeTrue();
});
