<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\SyncStatusEnum;
use App\Http\Requests\Brain\OnboardSourceRequest;
use App\Jobs\SyncSourceJob;
use App\Models\Company;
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

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/** @return array{User, Organisation} */
function sourceOnboardingAccount(RoleEnum $role): array
{
    $organisation = Organisation::factory()->create(['name' => 'Example Organisation']);
    $user = User::factory()->create(['first_name' => 'Example', 'last_name' => 'User', 'locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, $role);

    return [$user, $organisation];
}

/** Reproduce access responses in the browser with the application's network safeguards still active. */
function fakeBrowserSourceProbe(bool $isPrivate = false, string $declaredTrust = 'reference'): void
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
        in_array('blob', (array) $process->command, true) => Process::result(output: json_encode(['trust_level' => $declaredTrust], JSON_THROW_ON_ERROR)),
        default => Process::result(),
    });
}

beforeEach(function (): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
});

it('lists the managed native store without repository controls', function (string $mode): void {
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation);
    $this->actingAs($user);

    $browser = visit(route('repositories.index', absolute: false));
    $page = $mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode();
    $row = 'tr:has-text("Native store")';
    $page->assertVisible($row)
        ->assertMissing($row.' button[aria-label="Sync now"]')
        ->assertMissing($row.' button[aria-label="Edit"]')
        ->assertMissing($row.' button[aria-label="Remove"]');
})->with(['light', 'dark']);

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
        ->assertVisible('[role="dialog"] h3:text-is("Source")')
        ->screenshot(false, $screenshotName.'-connect')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->assertMissing('button:has-text("Continue")')
        ->press('Check access')
        ->waitForText('Instituta can read Team Handbook')
        ->press('Continue')
        ->assertSee('This source will be linked to: Example Organisation')
        ->assertVisible('[role="dialog"] h3:text-is("Source")')
        ->assertVisible('[role="dialog"] h3:text-is("Access / connection")')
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
        ->assertPresent('[role="dialog"] nav[aria-label="Add source steps"] li[aria-current="step"]:has-text("Review")')
        ->fill('input[name="name"]', 'Team Handbook notes')
        ->click('[role="dialog"] nav[aria-label="Add source steps"] button:has-text("Connect")')
        ->assertValue('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->press('Continue')
        ->assertValue('input[name="name"]', 'Team Handbook notes')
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

it('creates a client and its product in Review and moves the source with confirmation', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe();
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    $destination = Company::factory()->client()->for($organisation)->create(['name' => 'Second Client']);
    $this->actingAs(grantInstanceSuperAdmin($user));

    $page = visit(route('repositories.index', absolute: false))
        ->press('Add source')
        ->press('GitHub')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->press('Check access')
        ->waitForText('Instituta can read Team Handbook')
        ->press('Continue')
        ->press('New client company')
        ->fill('[role="dialog"]:has(button:text-is("Create client")) input[id$="-name"]', 'Example Client')
        ->press('Create client')
        ->waitForText('This source will be linked to: Example Organisation / Example Client')
        ->press('New product')
        ->fill('[role="dialog"]:has(button:text-is("Create product")) input[id$="-name"]', 'Example Product')
        ->press('Create product')
        ->waitForText('This source will be linked to: Example Organisation / Example Client / Example Product')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->waitForText('First sync queued');

    $source = Source::query()->syncable()->sole();
    expect($source->product?->name)->toBe('Example Product');
    $page->click('tbody button[aria-label="More actions"]')
        ->click('[role="menuitem"]:has-text("Edit")')
        ->press('Move to another client or product')
        ->click('button[role="combobox"]:has-text("Choose a company or client")')
        ->click('[role="option"]:has-text("Second Client")')
        ->press('Review move')
        ->assertSee('Access will follow the destination scope')
        ->click('[role="alertdialog"] button:has-text("Move source")');
    confirmBrowserIdentity($page)
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();

    expect($source->refresh()->company_id)->toBe($destination->id)->and($source->product_id)->toBeNull();
});

it('creates a product under the own company from source Review', function (): void {
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe();
    [$user, $organisation] = sourceOnboardingAccount(RoleEnum::Owner);
    Company::factory()->own()->for($organisation)->create(['name' => 'Qiick']);
    $this->actingAs($user);

    visit(route('repositories.index', absolute: false))
        ->press('Add source')
        ->press('GitHub')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->press('Check access')
        ->waitForText('Instituta can read Team Handbook')
        ->press('Continue')
        ->click('button[role="combobox"]:has-text("Example Organisation")')
        ->click('[role="option"]:has-text("Qiick (your company)")')
        ->press('New product')
        ->fill('[role="dialog"]:has(button:text-is("Create product")) input[id$="-name"]', 'Excubia')
        ->press('Create product')
        ->waitForText('This source will be linked to: Example Organisation / Qiick / Excubia')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->waitForText('First sync queued');

    $source = Source::query()->syncable()->sole();
    expect($source->company?->name)->toBe('Qiick')->and($source->product?->name)->toBe('Excubia');
});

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
        ->press('Check access');
    // A check that carries a token may save it as a credential, so it is confirmed.
    confirmBrowserIdentity($page)->waitForText('Token expiration date');

    expect(GitCredential::query()->exists())->toBeFalse();
    $page->press('Check access');
    confirmBrowserIdentity($page)
        ->waitForText('Instituta can read Team Handbook using github.com · example')
        ->assertMissing('input[name="secret"]')
        ->press('Continue')
        ->assertSee('How agents use it')
        ->assertSee('Rules to follow')
        ->assertSee('The source declares Background')
        ->click('[role="dialog"] button:has-text("Add source")');
    // Binding the new credential to the source is confirmed as well.
    confirmBrowserIdentity($page)
        ->waitForText('First sync queued')
        ->assertPathIs('/dashboard')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->sole()->connection_id)->toBe(GitCredential::query()->sole()->id);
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

/** Opens the review step for the faked public repository as an owner who may raise trust. */
function openSourceReviewForStepUp(string $declaredTrust = 'reference'): mixed
{
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake([SyncSourceJob::class]);
    fakeBrowserSourceProbe(declaredTrust: $declaredTrust);
    [$user] = sourceOnboardingAccount(RoleEnum::Owner);
    test()->actingAs(grantInstanceSuperAdmin($user));

    return visit(route('explorer.index', absolute: false))->inLightMode()
        ->click('header button:has-text("Add source")')
        ->click('[role="dialog"] button:has-text("GitHub")')
        ->fill('input[name="remote_url"]', 'https://github.com/example/team-handbook')
        ->press('Check access')
        ->waitForText('Instituta can read Team Handbook')
        ->press('Continue')
        ->assertVisible('[role="dialog"] h3:text-is("Source")')
        ->assertVisible('[role="dialog"] h3:text-is("Access / connection")');
}

it('asks to confirm identity only after the confirmation dialog when trust is raised', function (): void {
    $page = openSourceReviewForStepUp()
        ->click('[role="dialog"] label:has-text("Background")')
        ->assertMissing('input[autocomplete="current-password"]')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->assertVisible('[role="alertdialog"]')
        ->assertSee('Confirm settings for Team Handbook');
    // Axe reads the colours of a dialog that is still fading in as too faint.
    $page->script(<<<'JS'
        async () => {
            const dialog = document.querySelector('[role="alertdialog"]');
            await Promise.all(dialog.getAnimations({ subtree: true }).map((animation) => animation.finished));
        }
        JS);
    $page->assertNoAccessibilityIssues(1)
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")')
        ->waitForText('Confirm it’s you');
    confirmBrowserIdentity($page)
        ->waitForText('First sync queued')
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->sole()->maximum_trust_level->value)->toBe('reference');
});

it('saves nothing when the step-up confirmation is cancelled', function (): void {
    openSourceReviewForStepUp()
        ->click('[role="dialog"] label:has-text("Include with Restricted access only")')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->assertVisible('[role="alertdialog"]')
        ->click('[role="alertdialog"] button:has-text("Cancel")')
        ->assertMissing('[role="alertdialog"]')
        ->assertVisible('[role="dialog"] button:has-text("Add source")')
        ->wait(1);

    expect(Source::query()->count())->toBe(0);
});

it('shows a rejected password inside the identity confirmation dialog', function (): void {
    openSourceReviewForStepUp()
        ->click('[role="dialog"] label:has-text("Include with Restricted access only")')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")')
        ->waitForText('Confirm it’s you')
        ->fill('[role="alertdialog"] input[autocomplete="current-password"]', 'not-the-password')
        ->click('[role="alertdialog"] form:has(input[autocomplete="current-password"]) button[type="submit"]')
        ->waitForText('We couldn’t verify your credentials. Try again.');

    expect(Source::query()->count())->toBe(0);
});

it('sends the typed source name so the server rejects a mismatch', function (): void {
    $page = openSourceReviewForStepUp('authoritative');
    // Rules to follow refuses the password alone, and each confirmation needs a code of its own.
    $user = auth()->user();
    expect($user)->toBeInstanceOf(User::class);
    $code = browserAuthenticatorCode($user);
    $page->click('[role="dialog"] label:has-text("Rules to follow")')
        ->assertMissing('input[name="source_name_confirmation"]')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->fill('[role="alertdialog"] input[name="source_name_confirmation"]', 'Team Handbok')
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")');
    confirmBrowserIdentityStrongly($page, $code)
        ->waitForText('Type the exact repository name to confirm.')
        ->assertVisible('[role="alertdialog"]')
        ->assertValue('[role="alertdialog"] input[name="source_name_confirmation"]', 'Team Handbok');

    expect(Source::query()->count())->toBe(0);

    // The corrected draft is a different request, so it is confirmed again.
    $page->fill('[role="alertdialog"] input[name="source_name_confirmation"]', 'Team Handbook')
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")');
    confirmBrowserIdentityStrongly($page, browserAuthenticatorCode($user, 1))
        ->waitForText('First sync queued')
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->sole()->maximum_trust_level->value)->toBe('authoritative');
});

it('opens field help by tap or keyboard within a narrow viewport', function (): void {
    openSourceReviewForStepUp()
        ->resize(390, 844)
        ->click('[role="dialog"] button[aria-label="About trust"]')
        ->assertSee('Trust controls whether agents treat statements')
        ->assertScript('() => { const r = document.querySelector(\'[data-slot="popover-content"]\').getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth; }')
        ->keys('[data-slot="popover-content"]', 'Escape')
        ->assertDontSee('Trust controls whether agents treat statements');
});

it('keeps visibility, sharing and sync in the collapsed advanced section', function (): void {
    $advanced = '[data-slot="collapsible-trigger"]:has-text("Advanced")';
    openSourceReviewForStepUp()
        ->assertSee('Visibility, sharing and sync schedule')
        ->assertAttribute($advanced, 'aria-expanded', 'false')
        ->assertDontSee('Who can read it')
        ->click($advanced)
        ->assertAttribute($advanced, 'aria-expanded', 'true')
        ->assertSee('Who can read it')
        ->assertSee('Owners and members. Guests only if they were given Internal access.')
        ->click('button[aria-label="About who can read it"]')
        ->assertSee('Public for a public repository such as a UI kit')
        ->assertSee('Every 15 minutes');
});

it('reveals and focuses a rejected visibility choice inside Advanced', function (): void {
    $advanced = '[data-slot="collapsible-trigger"]:has-text("Advanced")';
    $page = openSourceReviewForStepUp()->assertAttribute($advanced, 'aria-expanded', 'false');
    app()->resolving(OnboardSourceRequest::class, function (OnboardSourceRequest $request): void {
        $request->merge(['default_visibility' => 'invalid']);
    });

    $page->click('[role="dialog"] button:has-text("Add source")')
        ->assertAttribute($advanced, 'aria-expanded', 'true')
        ->assertVisible('#add-source-default_visibility-error')
        ->assertPresent('#add-source-validation-summary a[href="#add-source-default_visibility"]')
        ->wait(0.5)
        ->assertScript(<<<'JS'
            () => {
                const error = document.getElementById('add-source-default_visibility-error');
                const focusedRadio = document.querySelector('#add-source-default_visibility [role="radio"]:focus');
                const description = focusedRadio?.getAttribute('aria-describedby')?.split(' ') ?? [];
                return description.includes(error.id)
                    && document.getElementById('app-live-assertive')?.textContent?.includes(error.textContent.trim());
            }
            JS);

    expect(Source::query()->count())->toBe(0);
});

it('focuses the branch field after step-up when the server rejects the ref', function (): void {
    $page = openSourceReviewForStepUp()
        ->resize(390, 560)
        ->assertValue('input[name="ref"]', 'docs')
        ->fill('input[name="ref"]', 'missing-branch')
        ->click('[role="dialog"] label:has-text("Background")')
        ->assertScript(
            '() => { window.__refScrollCount = 0; const original = Element.prototype.scrollIntoView; Element.prototype.scrollIntoView = function (...args) { if (this instanceof HTMLInputElement && this.name === "ref") { window.__refScrollCount += 1; } return original.apply(this, args); }; const body = document.querySelector(\'[data-slot="drawer-body"]\'); if (body) { body.scrollTop = body.scrollHeight; } const field = document.querySelector(\'input[name="ref"]\'); const rect = field.getBoundingClientRect(); const bounds = body.getBoundingClientRect(); return rect.bottom <= bounds.top || rect.top >= bounds.bottom; }',
        );

    // Keep the access-check fakes, but fail the review re-probe for the typed branch.
    Process::fake(fn (PendingProcess $process) => match (true) {
        in_array('help', (array) $process->command, true) => Process::result(output: "http.curloptResolve\n"),
        in_array('ls-remote', (array) $process->command, true) => Process::result(output: "ref: refs/heads/docs\tHEAD\n"),
        in_array('fetch', (array) $process->command, true) && in_array('missing-branch', (array) $process->command, true) => Process::result(errorOutput: "fatal: couldn't find remote ref missing-branch", exitCode: 128),
        in_array('ls-tree', (array) $process->command, true) => Process::result(output: '100644 blob '.str_repeat('a', 40)."\tinstituta.json\0"),
        in_array('-s', (array) $process->command, true) => Process::result(output: "29\n"),
        in_array('blob', (array) $process->command, true) => Process::result(output: '{"trust_level":"reference"}'),
        default => Process::result(),
    });

    $page->click('[role="dialog"] button:has-text("Add source")')
        ->assertVisible('[role="alertdialog"]')
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")');
    confirmBrowserIdentity($page)
        ->waitForText('Choose a branch or tag that exists in this repository.')
        ->assertMissing('[role="alertdialog"]')
        ->assertSee('Fix the highlighted fields')
        ->assertPresent('input[name="ref"][aria-invalid="true"]')
        ->assertPresent('#add-source-validation-summary')
        ->wait(0.5);

    expect($page->script(<<<'JS'
        async () => {
            const field = document.querySelector('input[name="ref"]');
            const drawerBody = field.closest('[data-slot="drawer-body"]');
            const deadline = performance.now() + 1000;
            const isInView = () => {
                const rect = field.getBoundingClientRect();
                const bounds = drawerBody.getBoundingClientRect();
                return rect.top >= bounds.top && rect.bottom <= bounds.bottom;
            };
            while (!isInView() && performance.now() < deadline) {
                await new Promise(requestAnimationFrame);
            }
            const error = document.getElementById('add-source-ref-error');
            const announcement = document.getElementById('app-live-assertive')?.textContent ?? '';
            return {
                focused: document.activeElement === field,
                inView: isInView(),
                described: field.getAttribute('aria-describedby') === error.id,
                announced: announcement.includes(error.textContent.trim()),
                scrollCount: window.__refScrollCount,
            };
        }
        JS))->toEqual([
        'focused' => true,
        'inView' => true,
        'described' => true,
        'announced' => true,
        'scrollCount' => 1,
    ]);

    expect(Source::query()->count())->toBe(0);
});

it('submits a blank Branch or tag and keeps the checked default', function (): void {
    $page = openSourceReviewForStepUp()
        ->assertValue('input[name="ref"]', 'docs')
        ->fill('input[name="ref"]', '')
        ->click('[role="dialog"] label:has-text("Background")')
        ->click('[role="dialog"] button:has-text("Add source")')
        ->assertVisible('[role="alertdialog"]')
        ->click('[role="alertdialog"] button:has-text("Confirm and add source")');
    confirmBrowserIdentity($page)
        ->waitForText('First sync queued')
        ->assertMissing('[role="alertdialog"]')
        ->assertNoJavaScriptErrors();

    expect(Source::query()->sole()->ref)->toBe('docs');
});

it('focuses once after an ordinary rejection and leaves user focus alone on edits', function (): void {
    $page = openSourceReviewForStepUp()
        ->resize(390, 600)
        ->fill('input[name="name"]', str_repeat('x', 256))
        ->click('[role="dialog"] button:has-text("Add source")')
        ->assertPresent('input[name="name"][aria-invalid="true"]')
        ->wait(0.6)
        ->assertScript('() => document.activeElement?.getAttribute("name") === "name"')
        ->fill('input[name="ref"]', 'new-draft-branch')
        ->wait(0.6)
        ->assertScript('() => document.activeElement?.getAttribute("name") === "ref"');

    expect(Source::query()->count())->toBe(0);
});
