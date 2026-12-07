<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Queue;

it('requires the repository name and password to raise trust from the drawer', function (string $scheme): void {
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

    $this->actingAs($owner);
    $pending = visit(route('repositories.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('button[aria-label="Edit"]')
        ->assertSee('Currently applied to the index: Reference.')
        ->click('#source-trust-ceiling')
        ->click('[role="listbox"] [role="option"]:last-child')
        ->press('Save trust level')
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

    $page->press('Save trust level')
        ->fill('[data-test="confirm-destructive-typed"]', 'Operating Handbook')
        ->press('Raise trust')
        ->assertSee('Enter your current password to confirm.')
        ->fill('[autocomplete="current-password"]', 'password')
        ->press('Raise trust')
        ->assertMissing('[role="alertdialog"]')
        ->assertSee('The repository declares Reference')
        ->assertSee('Currently applied to the index: Reference.')
        ->assertNoJavaScriptErrors()
        ->assertNoAccessibilityIssues(1)
        ->assertScript("document.querySelector('[data-slot=drawer-header]').getBoundingClientRect().top >= 0");

    $page->script("() => document.querySelector('[data-slot=drawer-body]').scrollTo(0, 0)");
    $page->screenshot(false, 'source-trust-drawer-'.$scheme);

    expect($source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->trust_level)->toBe(TrustLevelEnum::Reference);
    Queue::assertPushed(SyncSourceJob::class);
})->with(['light', 'dark']);
