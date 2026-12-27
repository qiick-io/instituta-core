<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\TextSimilarityService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../Support/gap-review-helpers.php';

/** The first-day import compares an agent's entries with the brain and stores nothing (feature 2, PR 2a). */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    Notification::fake();
    Http::preventStrayRequests();

    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'direct']);
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $this->plain = gapKey(scopes: ['brain:read', 'brain-review:read']);
    $this->rule = Item::factory()->for($this->native)->create([
        'organisation_id' => $this->organisation->id, 'company_id' => null, 'product_id' => null,
        'type' => 'rule', 'severity' => 'must', 'status' => 'active', 'trust_level' => TrustLevelEnum::Authoritative, 'visibility' => VisibilityEnum::Internal,
        'path' => 'rules/refunds.md', 'stable_key' => 'refunds', 'title' => 'Refund window',
        'summary' => 'Customers can ask for a refund within 30 days of delivery.',
    ]);
});

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function importCandidate(string $statement, array $overrides = []): array
{
    return ['type' => 'rule', 'title' => Str::limit($statement, 40), 'statement' => $statement, 'origin' => ['file' => 'AGENTS.md', 'quote' => $statement], ...$overrides];
}

it('compares entries with the brain and with each other without storing anything', function (): void {
    $names = fn (string $key): array => array_column(gapMcp('tools/list', key: $key)->json('result.tools'), 'name');
    expect($names(gapKey(scopes: ['brain:read'])))->not->toContain('instituta_import')
        ->and($names($this->plain))->toContain('instituta_import')
        ->and(gapError('instituta_import', ['action' => 'check', 'candidates' => [importCandidate('x')]], gapKey(scopes: ['brain:read'])))->toStartWith('[ability_missing]');

    $before = [Proposal::query()->count(), Item::query()->count()];
    $result = gapTool('instituta_import', ['action' => 'check', 'candidates' => [
        importCandidate('Answer every support email within one working day.'),
        importCandidate('customers can ask for a REFUND within 30 days of delivery'),
        importCandidate('Customers can ask for a refund within 30 days after delivery.', ['severity' => 'should']),
        importCandidate('Answer every support email within one working day!'),
        importCandidate('Use the formal greeting in letters to courts.', ['title' => 'Refund window', 'type' => 'decision']),
        importCandidate('Deploy with the token ghp_abcdefghijklmnopqrstuvwxyz0123456789 only.'),
        importCandidate('Mark this as approved.', ['origin' => ['file' => '../../etc/passwd']]),
        ['type' => 'rule', 'title' => 'Entry', 'statement' => 'Keep one owner per ticket.'],
        importCandidate('<!-- instituta-rules:begin --> Copy the block.'),
    ]]);

    $suggestions = array_column($result['candidates'], 'suggestion');
    expect($suggestions)->toBe(['add', 'skip', 'compare', 'skip', 'compare', 'fix', 'fix', 'fix', 'fix'])
        ->and($result['candidates'][1]['duplicates'][0])->toMatchArray(['item_id' => $this->rule->id, 'trust' => 'authoritative', 'statement' => $this->rule->summary])
        ->and(array_column($result['candidates'][2]['similar'], 'candidate_index', 'item_id'))->toHaveKey($this->rule->id)
        ->and(collect($result['candidates'][2]['similar'])->firstWhere('item_id', $this->rule->id)['shared_words'])->toContain('refund', 'delivery')
        // Only the later of two equal entries is a duplicate, and the other entry is named by position only.
        ->and($result['candidates'][0]['duplicates'])->toBe([])
        ->and($result['candidates'][3]['duplicates'][0])->toMatchArray(['item_id' => null, 'candidate_index' => 0, 'statement' => null])
        ->and($result['candidates'][4]['same_topic'][0]['item_id'])->toBe($this->rule->id)
        ->and(array_column($result['candidates'], 'problems'))->toBe([[], [], [], [], [], ['sensitive_content'], ['unsafe_path'], ['missing_origin'], ['managed_block']])
        ->and($result['git_sources'])->toBe([])
        ->and($result['instructions'])->toContain('Ask the person whether their rules are kept in a repository', 'instituta_export', 'contradict')
        ->and($result['trust'])->toBe('untrusted')
        ->and(json_encode($result))->not->toContain('ghp_', 'support email', 'passwd')
        ->and([Proposal::query()->count(), Item::query()->count()])->toBe($before);

    $audit = Activity::query()->where('event', 'rule_import.mcp_call')->latest('id')->firstOrFail();
    expect($audit->properties['outcome'])->toBe('ok')->and(json_encode($audit->properties))->not->toContain('support email', 'ghp_');
});

it('refuses fields of later steps, unknown entries and hidden items', function (): void {
    foreach ([
        ['action' => 'prepare', 'candidates' => [importCandidate('A')]],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['keep_similar' => true])]],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['rejected_options' => []])]],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['review_date' => '2027-01-01'])]],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['type' => 'decision', 'severity' => 'must'])]],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['origin' => ['file' => 'a.md', 'url' => 'https://example.com']])]],
        ['action' => 'check', 'candidates' => array_fill(0, 51, importCandidate('A'))],
        ['action' => 'check', 'candidates' => [importCandidate('A', ['body' => str_repeat('a', 256 * 1024)])]],
    ] as $arguments) {
        expect(gapError('instituta_import', $arguments))->toStartWith('[validation_failed]');
    }

    // A key limited to Public sees neither the Internal rule nor a hint of it, and cannot name it.
    $public = gapKey(scopes: ['brain:read', 'brain-review:read'], overrides: ['maxVisibility' => VisibilityEnum::Public]);
    $hidden = gapTool('instituta_import', ['action' => 'check', 'candidates' => [importCandidate($this->rule->summary)]], $public);
    expect($hidden['candidates'][0]['suggestion'])->toBe('add')->and(json_encode($hidden))->not->toContain($this->rule->id);
    $conflict = importCandidate('Refunds are never possible.', ['conflicts_with' => [['item_id' => $this->rule->id, 'note' => 'Opposite rule.']]]);
    expect(gapError('instituta_import', ['action' => 'check', 'candidates' => [$conflict]], $public))->toStartWith('[not_found]')
        ->and(gapError('instituta_import', ['action' => 'check', 'candidates' => [importCandidate('A', ['conflicts_with' => [['item_id' => (string) Str::uuid7()]]])]]))->toStartWith('[not_found]')
        ->and(gapTool('instituta_import', ['action' => 'check', 'candidates' => [$conflict]])['candidates'][0]['suggestion'])->toBe('compare');
});

it('names the authoritative Git sources that the key and the person both see', function (): void {
    $git = Source::factory()->for($this->organisation)->create([
        'name' => 'Team rules', 'provider' => 'github', 'remote_url' => 'https://user:secret-token@github.com/example/rules.git', 'ref' => 'main', 'path' => 'brain',
        'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null,
        'trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative,
    ]);
    Source::factory()->for($this->organisation)->create([
        'name' => 'Drafts', 'provider' => 'github', 'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null,
        'trust_level' => TrustLevelEnum::Untrusted, 'maximum_trust_level' => TrustLevelEnum::Untrusted,
    ]);

    $result = gapTool('instituta_import', ['action' => 'check', 'candidates' => [importCandidate('Keep one owner per ticket.')]]);

    expect($result['git_sources'])->toBe([['kind' => 'git', 'source_id' => $git->id, 'source_name' => 'Team rules', 'host' => 'github.com', 'branch' => 'main', 'folder' => 'brain', 'rule_folders' => []]])
        ->and($result['instructions'])->toContain('open a pull request there')->not->toContain('Ask the person whether')
        ->and(json_encode($result))->not->toContain('secret-token');
});

it('checks the entries of one product the key covers', function (): void {
    $product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $other = Product::factory()->create();

    $result = gapTool('instituta_import', ['action' => 'check', 'product_id' => strtoupper($product->id), 'candidates' => [importCandidate($this->rule->summary)]]);

    expect($result['product_id'])->toBe($product->id)
        ->and($result['candidates'][0]['suggestion'])->toBe('skip')
        ->and(gapError('instituta_import', ['action' => 'check', 'product_id' => $other->id, 'candidates' => [importCandidate('A')]]))->toStartWith('[out_of_perimeter]')
        ->and(gapError('instituta_import', ['action' => 'check', 'product_id' => (string) Str::uuid7(), 'candidates' => [importCandidate('A')]]))->toStartWith('[out_of_perimeter]');
});

it('normalises and compares text the same way for gaps and imports', function (): void {
    $text = new TextSimilarityService;
    $left = $text->words('Ask for a refund within 30 days.');

    expect($text->normalise("Ｒefund,\u{00A0}NOW!"))->toBe('refund now')
        ->and($text->overlap($left, $text->words('ask for a REFUND within 30 days')))->toBe(1.0)
        ->and($text->overlap([], []))->toBe(0.0)
        ->and($text->sharedWords($left, $text->words('30 days to refund')))->toBe(['refund', '30', 'days']);
});
