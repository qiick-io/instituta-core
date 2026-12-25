<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Data\ReadRequestData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Brain\Readers\BrainReader;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\GitSourceLinkService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\File;

/** A made-up Obsidian vault, read as it is (#371). */
beforeEach(function (): void {
    $this->vault = storage_path('framework/testing/obsidian-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/obsidian'), $this->vault);
    $this->organisation = Organisation::factory()->create();
    $this->source = app(SourceRegistryService::class)->add($this->organisation, 'Vault', SourceProviderEnum::Local, localPath: $this->vault, isShared: true);
    $this->report = app(SourceSyncService::class)->sync($this->source->fresh());

    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $this->organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $this->key = app(CreateApiKeyAction::class)->execute($principal, 'vault', ScopeTypeEnum::Organisation, $this->organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted)['plain'];
    $this->item = fn (string $path): Item => Item::query()->where('path', $path)->sole();
});

afterEach(fn () => File::deleteDirectory($this->vault));

it('indexes the notes and attachments and reports everything it skips', function (): void {
    expect(Item::query()->orderBy('path')->pluck('path')->all())->toBe(['Home.md', 'attachments/diagram.png', 'projects/Launch plan.md'])
        ->and(collect($this->report['skipped'])->pluck('reason', 'path')->all())->toEqual([
            '.obsidian/app.json' => 'path_hygiene:.obsidian/',
            '.obsidian/plugins/sample-sync/README.md' => 'path_hygiene:.obsidian/',
            '.obsidian/plugins/sample-sync/data.json' => 'path_hygiene:.obsidian/',
            '.trash/Old plan.md' => 'path_hygiene:.trash/',
            'Board.canvas' => 'unsupported:obsidian-canvas',
            'Notes.base' => 'unsupported:obsidian-base',
        ]);
});

it('resolves links, embeds, aliases and bare attachment names', function (): void {
    $plan = ($this->item)('projects/Launch plan.md')->id;
    $links = ItemLink::query()->where('from_item_id', ($this->item)('Home.md')->id)->get()
        ->map(fn (ItemLink $link): array => [$link->target, $link->relation, $link->to_item_id])->sort()->values()->all();

    expect($links)->toEqual([
        ['Go-live plan', 'links_to', $plan],
        ['Launch plan', 'embeds', $plan],
        ['Launch plan', 'links_to', $plan],
        ['Launch plan#Risks', 'links_to', $plan],
        ['Launch plan#^date-risk', 'links_to', $plan],
        ['diagram.png', 'embeds', ($this->item)('attachments/diagram.png')->id],
    ]);
});

it('prefers a title over an alias of the same name in both sync paths', function (): void {
    File::put($this->vault.'/A first.md', "---\naliases: [Launch plan]\n---\n\n# A first\n");
    app(SourceSyncService::class)->sync($this->source->fresh());

    expect(ItemLink::query()->where('target', 'Launch plan')->pluck('to_item_id')->unique()->all())->toBe([($this->item)('projects/Launch plan.md')->id]);

    $items = BrainReader::withDefaults()->read(new ReadRequestData(path: $this->vault))->items;
    $names = [];
    foreach ($items as $item) {
        foreach (app(GitSourceLinkService::class)->keys($item) as $key) {
            $names[$key] ??= $item->path;
        }
    }

    expect(GitSourceLinkService::named('launch plan', $names))->toBe('projects/Launch plan.md')
        ->and(GitSourceLinkService::named('go-live plan', $names))->toBe('projects/Launch plan.md');
});

it('gives agents the section that a heading or block link names', function (): void {
    $edges = $this->withToken($this->key)->getJson('/api/v1/items/'.($this->item)('Home.md')->id.'/neighbours')->assertOk()->json('edges');

    expect(collect($edges)->pluck('to_section')->filter()->unique()->values()->all())->toBe(['launch-plan/risks'])
        ->and(collect($edges)->whereNotNull('to_section'))->toHaveCount(2);
});

it('finds and filters notes by tag and alias', function (): void {
    $search = fn (array $query) => $this->withToken($this->key)->getJson('/api/v1/search?'.http_build_query(['scope' => $this->organisation->id, 'mode' => 'keyword', ...$query]))->assertOk();
    $list = fn (string $tag) => $this->withToken($this->key)->getJson('/api/v1/items?'.http_build_query(['scope' => $this->organisation->id, 'tag' => $tag]))->assertOk()->json('items.*.title');

    expect(($this->item)('projects/Launch plan.md')->frontmatter['all_tags'])->toBe(['project', 'area/launch', 'status/draft'])
        ->and(($this->item)('Home.md')->frontmatter['all_tags'])->toBe(['handbook', 'area/topic'])
        ->and($search(['q' => 'handbook'])->json('results.0.title'))->toBe('Home')
        ->and($search(['q' => 'go-live'])->json('results.*.title'))->toContain('Launch plan')
        ->and($search(['q' => 'plan', 'tag' => 'status/draft'])->json('results.*.title'))->each->toBe('Launch plan')
        ->and($search(['q' => 'plan', 'tag' => 'unknown'])->json('results'))->toBe([])
        ->and($list('area/topic'))->toBe(['Home'])
        ->and($list('#project'))->toBe(['Launch plan']);
});

it('keeps the markdown of the opening section as written', function (): void {
    $section = ItemSection::query()->where('item_id', ($this->item)('Home.md')->id)->orderBy('position')->first();

    expect($section->body)->toContain('Aliases: Start here')->toContain('Tags: handbook')
        ->and($section->markdown)->not->toContain('Aliases:');
});

it('stores a callout as a typed block', function (): void {
    $blocks = ItemSection::query()->where('anchor', 'home/callouts')->sole()->blocks;

    expect($blocks)->toEqual([
        ['type' => 'callout', 'payload' => ['kind' => 'warning', 'title' => 'Check the date', 'text' => 'The launch date is not final. See [[Launch plan]].']],
        ['type' => 'callout', 'payload' => ['kind' => 'tip', 'title' => 'More help', 'text' => 'Ask the team.']],
        ['type' => 'callout', 'payload' => ['kind' => 'note', 'title' => null, 'text' => 'Notes have no title here.']],
    ]);
});

it('renders embeds, section links and callouts in the reading view', function (): void {
    $plan = '/explorer/'.($this->item)('projects/Launch plan.md')->id;
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, RoleEnum::Owner);
    $page = fn (string $path): string => implode("\n", array_column($this->actingAs($owner)->get(route('explorer.show', ($this->item)($path)->id))->assertOk()->inertiaProps('item.sections'), 'html'));
    $html = $page('Home.md');

    expect($html)
        ->toContain('<img src="/brain-assets/'.($this->item)('attachments/diagram.png')->id.'" alt="diagram.png" />')
        ->toContain('<a rel="noreferrer" data-embed="card" href="'.$plan.'">Launch plan</a>')
        ->toContain('<a href="'.$plan.'#launch-plan/risks">risks</a>')
        ->toContain('<a href="'.$plan.'#launch-plan/risks">the date risk</a>')
        ->toContain('<a href="#home/callouts">Callouts</a>')
        ->toContain('<div data-callout="warning" role="note"><p><strong>Warning</strong> Check the date</p>')
        ->toContain('<details data-callout="success"><summary><strong>Tip</strong> More help</summary>')
        ->toContain('<div data-callout="info" role="note"><p><strong>Note</strong></p>')
        ->toContain("<blockquote>\n<p>An ordinary quote.</p>\n</blockquote>")
        ->not->toContain('[!')
        ->and($page('projects/Launch plan.md'))->toContain('The date can move.')->not->toContain('^date-risk');
});
