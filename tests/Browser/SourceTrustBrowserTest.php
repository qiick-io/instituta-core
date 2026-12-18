<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('opens a source contents list from its row and links back to Sources', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = Source::factory()->github()->shared()->for($organisation)->create(['name' => 'Operating Handbook']);
    Item::factory()->public()->for($source)->create(['title' => 'Release procedure']);
    $this->actingAs($owner);

    $index = route('repositories.index', absolute: false);
    $contents = route('repositories.items.index', $source, false);
    $pending = visit($index);
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->keys('tbody a[href="'.$contents.'"]', 'Enter')
        ->assertPathIs($contents)
        ->assertSee('Release procedure')
        ->click('nav[aria-label="Breadcrumb"] a[href="'.$index.'"]')
        ->assertPathIs($index)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('requires the repository name and identity confirmation to raise trust from the drawer', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake();
    $organisation = Organisation::factory()->create(['name' => 'Example organisation']);
    $owner = User::factory()->create(['first_name' => 'Example', 'last_name' => 'Operator', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    assignOrganisationRole($owner, ApplicationRoleEnum::Admin, $organisation->id);
    $source = Source::factory()->github()->shared()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Operating Handbook',
        'remote_url' => 'https://github.com/example/operating-handbook',
        'path' => null,
        'maximum_trust_level' => TrustLevelEnum::Reference,
        'last_sync_report' => [Source::DECLARED_TRUST_REPORT_KEY => 'reference'],
        'trust_level' => TrustLevelEnum::Reference,
    ]);

    // Rules to follow refuses the password alone.
    $code = browserAuthenticatorCode($owner);
    $this->actingAs($owner);
    $pending = visit(route('repositories.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('tbody button[aria-label="More actions"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->assertSee('Currently applied to the index: Background.')
        ->click('#source-trust-ceiling')
        ->click('[role="listbox"] [role="option"]:last-child')
        ->press('Save agent use')
        ->assertSee('Raise trust for Operating Handbook?')
        ->assertDisabled('[data-test="confirm-destructive"]');

    $page->script(<<<'JS'
        async () => {
            const dialog = document.querySelector('[role="alertdialog"]');
            await Promise.all(dialog.getAnimations().map((animation) => animation.finished));
        }
        JS);
    $page->assertNoAccessibilityIssues(1)
        ->assertScript("document.querySelector('[data-slot=drawer-content]').scrollLeft === 0")
        ->screenshot(false, 'source-trust-promotion-'.$scheme)
        ->keys('[data-test="confirm-destructive-typed"]', 'Escape')
        ->assertMissing('[role="alertdialog"]')
        ->assertScript('document.activeElement?.id', 'source-trust-ceiling');

    $page->press('Save agent use')
        ->fill('[data-test="confirm-destructive-typed"]', 'Operating Handbook')
        ->press('Raise trust');
    confirmBrowserIdentityStrongly($page, $code)
        ->assertMissing('[role="alertdialog"]')
        ->assertSee('The repository declares Background')
        ->assertSee('Currently applied to the index: Background.')
        ->assertSee('Source trust level saved.')
        ->assertNoJavaScriptErrors();

    // Success message toasts sit over the open drawer overlay; axe then reports
    // contrast against the dimmed backdrop. Dismiss before the drawer a11y check.
    $page->script(<<<'JS'
        () => {
            document.querySelectorAll('[data-sonner-toast]').forEach((toastNode) => {
                toastNode.remove();
            });
        }
        JS);

    $page->assertNoAccessibilityIssues(1)
        ->assertScript("document.querySelector('[data-slot=drawer-header]').getBoundingClientRect().top >= 0");

    $page->script("() => document.querySelector('[data-slot=drawer-body]').scrollTo(0, 0)");
    $page->screenshot(false, 'source-trust-drawer-'.$scheme);

    expect($source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->trust_level)->toBe(TrustLevelEnum::Reference);
    Queue::assertPushed(SyncSourceJob::class);
})->with(['light', 'dark']);
