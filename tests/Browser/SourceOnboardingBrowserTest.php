<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\GitCredential;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/** @return array{User, Organisation} */
function sourceOnboardingAccount(RoleEnum $role): array
{
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

    return [$user, $organisation];
}

/** Reproduce GitHub access responses with the application's network safeguards still active. */
function fakeBrowserSourceProbe(bool $requiresCredential = false): void
{
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('help', (array) $process->command, true) => Process::result(output: "http.curloptResolve\n"),
        $requiresCredential => Process::result(errorOutput: 'fatal: could not read Username for https://github.com: terminal prompts disabled', exitCode: 128),
        default => Process::result(),
    });
}

it('opens the same repository drawer in place, with visible header and footer', function (string $route, string $mode, int $width): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$user] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs(grantInstanceSuperAdmin($user));

    $path = route($route, absolute: false);
    $browser = visit($path);
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $screenshotName = 'add-source-'.str_replace('.index', '', $route).'-'.($width === 390 ? '390' : $mode);

    $page->resize($width, 844)
        ->assertSee('A source is a repository the brain reads and indexes.')
        ->assertVisible('header button:has-text("Add source")')
        ->assertAriaAttribute('[data-slot="filter-bar"] input[type="search"]', 'disabled', 'true')
        ->assertScript('() => document.documentElement.scrollWidth <= window.innerWidth')
        ->assertScript(<<<'JS'
            () => {
                const header = document.querySelector('header:has([data-slot="sidebar-trigger"])');
                const leading = header.firstElementChild.querySelector('[data-slot="sidebar-trigger"]').parentElement;
                return leading.getBoundingClientRect().right <= header.lastElementChild.getBoundingClientRect().left;
            }
            JS)
        ->screenshot(false, $screenshotName);

    $page->click('header button:has-text("Add source")')
        ->assertSeeIn('[role="dialog"]', 'Add a repository')
        ->assertPathIs($path)
        ->fill('#source_remote_url', 'https://github.com/example/knowledge')
        ->assertVisible('[role="dialog"] a[href$="/settings/integrations"]')
        ->assertVisible('[data-slot="drawer-footer"] button[type="submit"]')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors()
        ->screenshot(false, $screenshotName.'-drawer');
})->with([
    ['explorer.index', 'light', 1440],
    ['explorer.index', 'dark', 1440],
    ['explorer.index', 'light', 390],
    ['graph', 'light', 390],
]);

it('keeps source actions hidden from a member even on a drawer deep link', function (): void {
    [$user] = sourceOnboardingAccount(RoleEnum::Member);
    $this->actingAs($user);

    foreach (['explorer.index', 'graph', 'dashboard'] as $name) {
        visit(route($name, ['new' => 1], absolute: false))
            ->assertDontSee('Add source')
            ->assertMissing('#source_name')
            ->assertNoJavaScriptErrors();
    }
});

it('keeps the filtered empty state separate from first use', function (string $route): void {
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    Item::factory()->create(['organisation_id' => $organisation->id, 'source_id' => $source->id]);
    $this->actingAs($user);

    visit(route($route, absolute: false))->inLightMode()
        ->fill('[data-slot="filter-bar"] input[type="search"]', 'nothing-matches-this-search')
        ->waitForText('No results for these filters')
        ->assertDontSee('Add your first source')
        ->assertVisible('header button:has-text("Add source")')
        ->assertNoJavaScriptErrors();
})->with(['explorer.index', 'graph']);

it('links the Dashboard first step to the Explorer drawer and updates status when content arrives', function (): void {
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe(requiresCredential: true);
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $credential = GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Knowledge',
        'host' => 'github.com',
    ]);
    $this->actingAs($user);

    $page = visit(route('dashboard', absolute: false))->inLightMode()
        ->waitForText('Add your first source')
        ->screenshot(false, 'add-source-dashboard-light')
        ->click('a:has-text("Add source")')
        ->assertVisible('#source_name')
        ->assertPathIs('/explorer')
        ->fill('#source_name', 'Team knowledge')
        ->fill('#source_remote_url', 'https://github.com/example/knowledge')
        ->assertValue('input[name="git_credential_id"]', $credential->id);

    $page->click('#source_git_credential_id')
        ->click('[role="option"]:has-text("None")')
        ->click('[data-slot="drawer-footer"] button[type="submit"]')
        ->waitForText('This repository needs a Git credential: choose Knowledge or add one.')
        ->assertAriaAttribute('#source_git_credential_id', 'invalid', 'true')
        ->click('#source_git_credential_id')
        ->click('[role="option"]:has-text("Knowledge")')
        ->click('[data-slot="drawer-footer"] button[type="submit"]')
        ->waitForText('Source added. First sync queued.')
        ->assertSeeIn('[data-slot="page-header"] [role="status"]', 'First sync queued')
        ->assertPathIs('/explorer')
        ->assertMissing('#source_name');

    $source = Source::query()->sole();
    $source->update(['sync_status' => SyncStatusEnum::Ok]);
    Item::factory()->create(['organisation_id' => $organisation->id, 'source_id' => $source->id]);

    $page->waitForText('Source synced')
        ->assertSeeIn('[data-slot="page-header"] [role="status"]', 'Team knowledge')
        ->assertDontSee('Add your first source')
        ->screenshot(false, 'add-source-explorer-synced')
        ->assertNoJavaScriptErrors();
});

it('shows first-sync progress on Graph and redraws with the imported items', function (string $mode): void {
    Queue::fake([SyncSourceJob::class]);
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    GitCredential::factory()->create(['organisation_id' => $organisation->id, 'host' => 'github.com']);
    $this->actingAs($user);

    $browser = visit(route('graph', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $status = '[data-slot="page-header"] [role="status"]';

    $page->click('header button:has-text("Add source")')
        ->fill('#source_name', 'Team knowledge')
        ->fill('#source_remote_url', 'https://github.com/example/knowledge')
        ->click('[data-slot="drawer-footer"] button[type="submit"]')
        ->waitForText('Source added. First sync queued.')
        ->assertPathIs('/graph')
        ->assertSeeIn($status, 'First sync queued');

    $source = Source::query()->sole();
    $source->update(['sync_status' => SyncStatusEnum::Syncing]);
    $page->waitForText('Syncing source');

    $source->update(['sync_status' => SyncStatusEnum::Restarting]);
    $page->waitForText('Restarting sync');

    Item::factory()->create(['organisation_id' => $organisation->id, 'source_id' => $source->id]);
    $source->update(['sync_status' => SyncStatusEnum::Ok]);

    $page->waitForText('Source synced')
        ->assertSeeIn($status, 'Team knowledge')
        ->waitForText('Notes')
        ->assertVisible('canvas[role="img"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('refreshes a manually queued repository through restart and completion', function (string $mode): void {
    Queue::fake([SyncSourceJob::class]);
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $source = Source::factory()->github()->failed()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Repository sync fixture',
    ]);
    $this->actingAs($user);

    $browser = visit(route('repositories.index', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $status = 'tr:has-text("Repository sync fixture") [role="status"]';
    $page->assertSeeIn($status, 'Failed')->click('button[aria-label="Sync now"]')
        ->assertSeeIn($status, 'Queued');

    $page->script(<<<'JS'
        () => {
            window.sourcePollCount = 0;
            document.addEventListener('inertia:start', ({ detail }) => {
                if (detail.visit.only.join() === 'sources') {
                    window.sourcePollCount++;
                }
            });
            Object.defineProperty(document, 'hidden', { value: true, configurable: true });
            document.dispatchEvent(new Event('visibilitychange'));
        }
        JS);

    $source->update(['sync_status' => SyncStatusEnum::Syncing]);
    $page->wait(3.2)->assertScript('window.sourcePollCount', 0)
        ->assertSeeIn($status, 'Queued');

    $page->script(<<<'JS'
        () => {
            Object.defineProperty(document, 'hidden', { value: false, configurable: true });
            document.dispatchEvent(new Event('visibilitychange'));
        }
        JS);
    $page->waitForText('Syncing')->assertSeeIn($status, 'Syncing')
        ->assertScript('window.sourcePollCount > 0');
    $source->update(['sync_status' => SyncStatusEnum::Restarting]);
    $page->waitForText('Restarting sync')->assertSeeIn($status, 'Restarting sync');
    $source->update(['sync_status' => SyncStatusEnum::Ok]);
    $page->waitForText('Ok')->assertSeeIn($status, 'Ok')->assertNoJavaScriptErrors();

    $page->script('window.sourcePollCount = 0');
    $page->wait(3.2)->assertScript('window.sourcePollCount', 0);
})->with(['light', 'dark']);

it('offers a prefilled repository drawer after testing and saving a credential', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$user] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs(grantInstanceSuperAdmin($user));
    fakeBrowserSourceProbe();
    $url = 'https://github.com/example/knowledge';

    $page = visit(route('instance.integrations.edit', absolute: false))->inLightMode()
        ->click('Add credential')
        ->fill('#git_credential_name', 'Knowledge')
        ->fill('#git_credential_secret', 'example-test-credential')
        ->fill('[role="dialog"] input[autocomplete="off"][required]', now()->addMonth()->format('m/d/Y'))
        ->fill('#git_credential_test_url', $url)
        ->assertDontSee('Add this repository as a source')
        ->click('[data-test="git-credential-test"]')
        ->waitForText('Add this repository as a source');

    expect(GitCredential::query()->count())->toBe(0);

    $page->click('Add this repository as a source')
        ->assertValue('#source_remote_url', $url)
        ->assertValue('input[name="git_credential_id"]', GitCredential::query()->sole()->id)
        ->assertPathIs('/settings/repositories')
        ->assertSee('A Git credential grants access to a repository')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->count())->toBe(0);
});
