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
use App\Notifications\GitCredentialExpiringNotification;
use App\Services\BrainSourcesService;
use App\Services\SourceSyncProgressService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Http\PinnedHttpClient;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeOutboundHttpFactory;

/** @return array{User, Organisation} */
function sourceOnboardingAccount(RoleEnum $role): array
{
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

    return [$user, $organisation];
}

/** Reproduce access responses in the browser with the application's network safeguards still active. */
function fakeBrowserSourceProbe(bool $isPrivate = false): void
{
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->withArgs(fn (string $host): bool => in_array($host, ['github.com', 'api.github.com'], true))->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);
    app()->instance(PinnedHttpClient::class, new PinnedHttpClient(
        FakeOutboundHttpFactory::fake(['api.github.com/repos/example/team-handbook' => []]),
        app(RemoteUrlGuard::class),
    ));
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('help', (array) $process->command, true) => Process::result(output: "http.curloptResolve\n"),
        in_array('ls-remote', (array) $process->command, true) => $isPrivate && empty($process->environment['INSTITUTA_GIT_ASKPASS_PASSWORD'])
            ? Process::result(errorOutput: 'Repository not found', exitCode: 128)
            : Process::result(output: "ref: refs/heads/docs\tHEAD\n"),
        in_array('ls-tree', (array) $process->command, true) => Process::result(output: '100644 blob '.str_repeat('a', 40)."\tinstituta.json\0"),
        in_array('-s', (array) $process->command, true) => Process::result(output: "29\n"),
        in_array('blob', (array) $process->command, true) => Process::result(output: '{"trust_level":"reference"}'),
        default => Process::result(),
    });
}

beforeEach(function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
});

it('checks, reviews and adds a public source in place', function (string $route, string $mode, int $width): void {
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe();
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs($user);

    $path = route($route, absolute: false);
    $browser = visit($path);
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $screenshotName = 'guided-source-'.str_replace('.index', '', $route).'-'.($width === 390 ? 'mobile' : $mode);

    $page->resize($width, 844)
        ->assertVisible('header button:has-text("Add source")')
        ->click('header button:has-text("Add source")')
        ->assertSee('Other Git host')
        ->assertDontSee('Folder on this server')
        ->screenshot(false, $screenshotName.'-choose')
        ->click('[role="dialog"] button:has-text("GitHub")')
        ->assertPresent('input[name="remote_url"]:focus')
        ->assertSee('Source')
        ->screenshot(false, $screenshotName.'-connect')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->assertMissing('button:has-text("Continue")')
        ->press('Check access')
        ->waitForText('Instituta can read Team Handbook')
        ->press('Continue')
        ->assertSee('Source')
        ->assertSee('Access / connection')
        ->assertSee('Advanced')
        ->assertSee('Name')
        ->assertValue('input[name="name"]', 'Team Handbook')
        ->assertValue('input[name="ref"]', 'docs')
        ->assertSee('Evidence only.')
        ->assertDontSee('Rules to follow')
        ->assertDontSee('The source declares Background')
        ->assertScript('() => document.documentElement.scrollWidth <= window.innerWidth')
        ->assertVisible('[data-slot="drawer-header"]')
        ->assertVisible('[data-slot="drawer-footer"]')
        ->assertNoAccessibilityIssues(1)
        ->screenshot(false, $screenshotName.'-review')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->waitForText('First sync queued')
        ->assertPathIs($path)
        ->assertMissing('[role="dialog"]');

    $source = Source::query()->sole();
    expect($source->ref)->toBe('docs');
    $source->update(['sync_status' => SyncStatusEnum::Syncing]);
    app(SourceSyncProgressService::class)->record($source, 1, 2);
    $page->waitForText('Indexing files… 1 of 2');

    Item::factory()->create(['organisation_id' => $organisation->id, 'source_id' => $source->id]);
    $source->update(['sync_status' => SyncStatusEnum::Ok]);
    $page->waitForText('Source is ready')
        ->assertSee('1 item indexed')
        ->assertVisible('a:has-text("Open the first item")')
        ->screenshot(false, $screenshotName.'-ready')
        ->assertNoJavaScriptErrors();

    if ($route === 'graph') {
        $page->assertVisible('canvas[role="img"]');
    }
})->with([
    ['explorer.index', 'light', 1440],
    ['graph', 'dark', 1440],
    ['explorer.index', 'light', 390],
    ['repositories.index', 'dark', 1440],
]);

it('checks and saves a private connection without leaving the Dashboard drawer', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe(isPrivate: true);
    [$user] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs(grantInstanceSuperAdmin($user));

    $browser = visit(route('dashboard', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $page->resize(1440, 1000)
        ->waitForText('Add your first source')
        ->click('button:has-text("Add source")')
        ->click('[role="dialog"] button:has-text("GitHub")')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->press('Check access')
        ->waitForText('This repository may be private')
        ->assertPathIs('/dashboard')
        ->assertAttributeContains('a:has-text("Open GitHub token form")', 'href', 'contents=read')
        ->screenshot(false, 'guided-source-private-'.$mode)
        ->fill('input[name="secret"]', 'github_pat_fixture_read_only')
        ->press('Check access')
        ->waitForText('Token expiration date');

    expect(GitCredential::query()->exists())->toBeFalse();
    $page->press('Check access')
        ->waitForText('Instituta can read Team Handbook using github.com · example')
        ->assertMissing('input[name="secret"]')
        ->press('Continue')
        ->assertSee('How agents use it')
        ->assertSee('Rules to follow')
        ->assertSee('The source declares Background')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->waitForText('First sync queued')
        ->assertPathIs('/dashboard')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->sole()->git_credential_id)->toBe(GitCredential::query()->sole()->id);
    $page->navigate(route('repositories.index', ['tab' => 'connections'], absolute: false))
        ->assertSee('github.com · example')
        ->assertSee('Team Handbook')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps source actions hidden from a member even on a drawer deep link', function (): void {
    [$user] = sourceOnboardingAccount(RoleEnum::Member);
    $this->actingAs($user);

    foreach (['explorer.index', 'graph', 'dashboard', 'repositories.index'] as $name) {
        visit(route($name, ['new' => 1], absolute: false))
            ->assertDontSee('Add source')
            ->assertMissing('[role="dialog"]')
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

it('opens a prefilled access step after saving and testing a connection', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$user] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs(grantInstanceSuperAdmin($user));
    fakeBrowserSourceProbe();
    $url = 'https://github.com/example/knowledge';

    $page = visit(route('repositories.index', ['tab' => 'connections'], absolute: false))->inLightMode()
        ->click('Add connection')
        ->fill('#git_credential_name', 'Knowledge')
        ->fill('#git_credential_secret', 'example-test-credential')
        ->fill('[role="dialog"] input[autocomplete="off"][required]', now()->addMonth()->format('m/d/Y'))
        ->fill('#git_credential_test_url', $url)
        ->assertDontSee('Add this repository as a source')
        ->click('[data-test="git-credential-test"]')
        ->waitForText('Add this repository as a source');

    expect(GitCredential::query()->count())->toBe(0);
    $page->click('Add this repository as a source')
        ->assertValue('input[name="remote_url"]', $url)
        ->assertPathIs('/settings/sources')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->count())->toBe(0);
});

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
                if (detail.visit.only.includes('sources')) {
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

it('opens the connection named in a previously delivered expiry notification', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $user = grantInstanceSuperAdmin($user);
    GitCredential::factory()->create(['organisation_id' => $organisation->id, 'name' => 'Other connection']);
    $target = GitCredential::factory()->create(['organisation_id' => $organisation->id, 'name' => 'Handbook connection']);
    $notice = new GitCredentialExpiringNotification($target, $target->expires_at->toIso8601String(), 1);
    $user->notifications()->create([
        'id' => Str::uuid()->toString(),
        'type' => GitCredentialExpiringNotification::class,
        'data' => [...$notice->toArray($user), 'url' => route('integrations.index')],
    ]);
    $this->actingAs($user);

    $browser = visit(route('repositories.index', ['tab' => 'connections'], absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $page->click('[data-test="notifications-bell"]')
        ->click('[data-test="notifications-item"] a')
        ->assertQueryStringHas('edit', $target->id)
        ->assertValue('#git_credential_name', 'Handbook connection')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('does not poll for a dismissed first-sync card after that source is queued again', function (string $route, array $query): void {
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $source = Source::factory()->github()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Dismissed handbook',
        'sync_status' => SyncStatusEnum::Ok,
    ]);
    $this->actingAs($user)->withSession([BrainSourcesService::FIRST_SYNC_SOURCE_SESSION_KEY => $source->id]);
    $path = route($route, $query, absolute: false);

    $page = visit($path)->inLightMode()
        ->waitForText('Source is ready')
        ->press('Dismiss')
        ->assertDontSee('Source is ready');
    $source->update(['sync_status' => SyncStatusEnum::Queued]);
    $page->navigate($path)->assertDontSee('First sync queued');
    $page->script(<<<'JS'
        () => {
            window.firstSyncPollCount = 0;
            document.addEventListener('inertia:start', ({ detail }) => {
                if (detail.visit.only.includes('firstSync')) {
                    window.firstSyncPollCount++;
                }
            });
        }
        JS);

    $page->wait(3.2)->assertScript('window.firstSyncPollCount', 0);
})->with([
    ['explorer.index', []],
    ['repositories.index', ['search' => 'no-matching-source']],
]);

it('wizard form no longer renders password and typeName inline', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $this->actingAs($user);

    $page = visit(route('explorer.index', ['new' => 1], absolute: false))->inLightMode();

    // Open the add source drawer
    $page->click('header button:has-text("Add source")');
    $page->click('[role="dialog"] button:has-text("GitHub")');

    // Fill in the remote URL and check access
    $page->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook');
    $page->press('Check access');
    $page->waitForText('Instituta can read Team Handbook');
    $page->press('Continue');

    // Verify password and typeName fields are NOT inline in the wizard
    // (they have been moved to the confirmation modal on the settings page)
    $page->assertDontSee('Password');
    $page->assertDontSee('Type');

    // Verify the form still has the expected sections
    $page->assertSee('Source');
    $page->assertSee('Access / connection');

    // Click Add source - should proceed without password/typeName inline
    $page->click('[role="dialog"] button:has-text("Add source")');
    $page->waitForText('First sync queued');
    $page->assertPathIs('/explorer');
    $page->assertMissing('[role="dialog"]');
});

