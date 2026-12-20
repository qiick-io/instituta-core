<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('confirms the policy with a password and labels the indexed item in the explorer', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake();
    $organisation = Organisation::factory()->create(['name' => 'Example organisation']);
    $owner = User::factory()->create(['first_name' => 'Example', 'last_name' => 'Operator', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    assignOrganisationRole($owner, ApplicationRoleEnum::Admin, $organisation->id);
    $root = storage_path('framework/testing/screenshot-personal-data-'.Str::uuid7());
    config(['instituta.ingest.local_source_roots' => [storage_path('framework/testing')]]);
    File::ensureDirectoryExists($root);

    try {
        File::put($root.'/directory.md', "# Staff directory\n\nThis entry contains a sample email address from the test fixture.");
        $source = app(SourceRegistryService::class)->add(
            $organisation, 'Operating Handbook', SourceProviderEnum::Local,
            localPath: $root, ref: null, isShared: true,
        );

        $this->actingAs($owner);
        $pending = visit(route('repositories.index', absolute: false));
        $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
        $page->click('tbody button[aria-label="More actions"]')
            ->click('[role="menuitem"]:has-text("Edit")')
            ->assertSee('This source may contain personal data')
            ->assertSee('Files containing personal data are skipped.')
            ->press('Allow personal data')
            ->assertSee('Allow personal data in Operating Handbook?')
            ->assertSee('Secrets are always skipped.')
            ->assertSee('Current password');
        $page->script(<<<'JS'
            async () => {
                const dialog = document.querySelector('[role="alertdialog"]');
                await Promise.all(dialog.getAnimations().map((animation) => animation.finished));
            }
            JS);
        $page->assertNoAccessibilityIssues(1)
            ->screenshotElement('[role="alertdialog"]', 'source-personal-data-confirm-'.$scheme)
            ->fill('[role="alertdialog"] [autocomplete="current-password"]', 'password')
            ->click('[role="alertdialog"] button[type="submit"]')
            ->assertMissing('[role="alertdialog"]')
            ->assertSee('Disabling hides affected items immediately.')
            ->screenshotElement('div:has(> p:text-is("This source may contain personal data"))', 'source-personal-data-enabled-'.$scheme);

        // Use a reserved fixture domain in the screenshot.
        File::append($root.'/directory.md', "\n\nContact: coordinator@fixture.localhost");
        app(SourceSyncService::class)->sync($source);
        $item = Item::query()->where('source_id', $source->id)->where('path', 'directory.md')->sole();
        $page->navigate(route('explorer.show', $item->id, absolute: false))
            ->assertSee('Staff directory')
            ->assertSee('Contains personal data')
            ->assertNoJavaScriptErrors()
            ->screenshot(false, 'source-personal-data-item-'.$scheme);
    } finally {
        File::deleteDirectory($root);
    }
})->with(['light', 'dark']);
