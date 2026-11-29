<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;

/**
 * A review status with no rows keeps its filter bar and chip, so the user can go back to Open (#364).
 * Runs in the `ui-quality` browser job, not in `php artisan test`.
 */
it('keeps the status chip on an empty status and goes back to open', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    visit(route('review.proposals.index', ['status' => 'accepted'], absolute: false))
        ->assertSee('No matching proposals')
        ->assertPresent('[data-slot="filter-bar"]')
        ->assertPresent('[role="group"][aria-label="Active filters"]')
        ->assertSee('Accepted')
        ->assertNotPresent('[aria-label="Accepted"][data-state="on"]')
        ->press('Clear filters')
        ->assertSee('No proposals in this filter')
        ->assertQueryStringMissing('status')
        ->assertNoJavaScriptErrors();
});
