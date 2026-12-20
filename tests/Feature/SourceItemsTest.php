<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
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
