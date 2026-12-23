<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;

/**
 * @return array{user: User, source: Source}
 */
function explorerTreeBrowserSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Explorer Tree Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $source = Source::factory()->create([
        'organisation_id' => $org->id,
        'name' => 'Handbook',
    ]);
    Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'Coding rules',
        'area' => 'rules',
        'path' => 'rules/coding.md',
        'stable_key' => 'rules/coding',
        'visibility' => VisibilityEnum::Internal,
    ]);
    Item::factory()->create([
        'organisation_id' => $org->id,
        'source_id' => $source->id,
        'title' => 'ADR 1',
        'area' => 'decisions',
        'path' => 'decisions/adr-1.md',
        'stable_key' => 'decisions/adr-1',
        'visibility' => VisibilityEnum::Internal,
    ]);

    return compact('user', 'source');
}

it('expands and collapses a folder from the keyboard', function (string $mode): void {
    $seed = explorerTreeBrowserSeed();

    $this->actingAs($seed['user']);
    $start = visit(route('explorer.index', absolute: false));
    $page = $mode === 'dark' ? $start->inDarkMode() : $start->inLightMode();
    $sourceTrigger = '[data-slot="collapsible-trigger"]:has-text("Handbook")';

    $page->assertSee('Handbook')
        ->assertDontSee('Coding rules')
        ->click($sourceTrigger)
        ->assertSee('rules')
        ->assertSee('decisions')
        ->keys($sourceTrigger, 'ArrowLeft')
        ->assertDontSee('rules')
        ->keys($sourceTrigger, 'ArrowRight')
        ->assertSee('rules')
        ->keys($sourceTrigger, 'ArrowDown')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
