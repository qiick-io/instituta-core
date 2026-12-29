<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;

/**
 * A review status with no rows keeps its filter bar and chip, so the user can go back to Open (#364);
 * with no proposal at all the bar stays in place, disabled.
 * Runs in the `ui-quality` browser job, not in `php artisan test`.
 */
it('keeps the status chip on an empty status and goes back to open', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);

    visit(route('review.proposals.index', ['status' => 'accepted'], absolute: false))
        // No results: the bar stays enabled (app-ui docs/list-page.md, "Empty list").
        ->assertSee('No results for these filters')
        ->assertPresent('[data-slot="filter-bar"]')
        ->assertAttributeMissing('input[aria-label="Search review items…"]', 'aria-disabled')
        ->assertPresent('[role="group"][aria-label="Active filters"]')
        ->assertSee('Accepted')
        ->assertNotPresent('[aria-label="Accepted"][data-state="on"]')
        ->press('Clear all filters')
        // No proposal at all (first use): the same bar stays in place, disabled.
        ->assertSee('No review items')
        ->assertPresent('[data-slot="filter-bar"]')
        ->assertAttribute('input[aria-label="Search review items…"]', 'aria-disabled', 'true')
        ->assertQueryStringMissing('status')
        ->click('[role="tab"]:has-text("Lessons")')
        ->assertSee('No lesson drafts')
        ->assertPresent('input[placeholder="Search lessons…"]')
        ->assertNoJavaScriptErrors();
});
