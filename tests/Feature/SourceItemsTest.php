<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

it('lists only readable files from the selected source and hides foreign sources', function (): void {
    $organisation = Organisation::factory()->create();
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $organisation, RoleEnum::Member);

    $source = Source::factory()->shared()->for($organisation)->create();
    $otherSource = Source::factory()->shared()->for($organisation)->create();
    $foreignSource = Source::factory()->shared()->create();
    $visibleItem = Item::factory()->public()->for($source)->create(['title' => 'Visible notes']);
    Item::factory()->restricted()->for($source)->create(['title' => 'Restricted notes']);
    Item::factory()->public()->for($otherSource)->create(['title' => 'Unrelated notes']);

    $this->actingAs($member)
        ->get(route('repositories.items.index', ['source' => $source, 'search' => 'notes']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('brain/sources/items')
            ->where('source.id', $source->id)
            ->where('items.total', 1)
            ->where('items.data.0.id', $visibleItem->id));

    $this->get(route('repositories.items.index', $foreignSource))->assertNotFound();
});

it('pages source metadata before reading a large sync report', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $diagnostic = str_repeat('invented diagnostic ', 14_000);
    $source = Source::factory()->for($organisation)->create([
        'name' => 'A large report',
        'last_sync_report' => ['message' => $diagnostic, 'declared_trust_level' => 'reference'],
    ]);
    Source::factory()->for($organisation)->count(65)->create(['name' => 'Other source']);

    $database = DB::connection();
    $isMysql = $database->getDriverName() === 'mysql';
    $sortBuffer = $isMysql ? (int) $database->scalar('select @@session.sort_buffer_size') : null;
    if ($isMysql) {
        $database->statement('set session sort_buffer_size = 262144');
    }

    $database->enableQueryLog();
    try {
        $this->actingAs($owner)->get(route('repositories.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('sources', 66)
                ->where('sources.0.id', $source->id)
                ->where('sources.0.last_sync_report.message', $diagnostic));
        $queries = collect($database->getQueryLog())->pluck('query');
    } finally {
        $database->disableQueryLog();
        if ($sortBuffer !== null) {
            $database->statement('set session sort_buffer_size = '.$sortBuffer);
        }
    }

    $sourcePages = $queries->filter(static fn (string $sql): bool => str_starts_with($sql, 'select '.$database->getQueryGrammar()->columnize(['sources.id', 'sources.name']).' from '));
    expect($sourcePages)->toHaveCount(2);
    foreach ($sourcePages as $sql) {
        expect($sql)->toContain('limit 64')->not->toContain('last_sync_report');
    }
});
