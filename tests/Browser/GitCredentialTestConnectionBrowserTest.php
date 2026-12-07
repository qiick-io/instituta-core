<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\GitCredential;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

it('focuses test validation errors and shows a safe alert for a failed probe', function (string $scheme): void {
    config(['instituta.ingest.git_allowed_hosts' => 'github.com:443,gitlab.com:443']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en']));
    $organisation = Organisation::factory()->create(['name' => 'Example organisation']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    GitCredential::factory()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Example credential',
    ]);

    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    Process::fake(fn (PendingProcess $process) => in_array('help', (array) $process->command, true)
        ? Process::result(output: "http.curloptResolve\n")
        : Process::result(errorOutput: 'Authentication failed (raw probe output)', exitCode: 1));

    $this->actingAs($owner);
    $pending = visit(route('repositories.index', ['tab' => 'connections'], absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->resize(1440, 1000)
        ->click('Add connection')
        ->click('[data-test="git-credential-test"]')
        ->assertSee('Enter a secret to test the connection.')
        ->assertSee('Enter a repository URL to test the connection.')
        ->assertPresent('#git_credential_secret:focus')
        ->fill('#git_credential_secret', 'sample-typed-secret')
        ->click('[data-test="git-credential-test"]')
        ->assertSee('Enter a repository URL to test the connection.')
        ->assertAttribute('#git_credential_test_url', 'aria-invalid', 'true')
        ->assertAttributeContains('#git_credential_test_url', 'aria-describedby', 'git_credential_test_url_error')
        ->assertAttributeMissing('#git_credential_test_url', 'required')
        ->assertPresent('#git_credential_test_url:focus')
        ->assertNotPresent('[data-test="git-credential-test-failure"]')
        ->screenshotElement('[data-slot="drawer-content"]', 'git-credential-test-url-'.$scheme)
        ->fill('#git_credential_test_url', 'https://github.com/example/repo')
        ->fill('#git_credential_secret', '')
        ->click('[data-test="git-credential-test"]')
        ->assertSee('Enter a secret to test the connection.')
        ->assertPresent('#git_credential_secret:focus')
        ->assertAttribute('#git_credential_secret', 'aria-invalid', 'true')
        ->assertNotPresent('[data-test="git-credential-test-failure"]')
        ->screenshotElement('[data-slot="drawer-content"]', 'git-credential-test-secret-'.$scheme)
        ->click('Cancel')
        ->click('button[aria-label="Edit"]')
        ->assertValue('#git_credential_secret', '')
        ->fill('#git_credential_test_url', 'https://github.com/example/repo')
        ->click('#git_credential_host')
        ->click('[role="option"][data-state="unchecked"]')
        ->assertSeeIn('#git_credential_host', 'gitlab.com')
        ->click('[data-test="git-credential-test"]')
        ->assertSee('Select the saved host to test its stored secret.')
        ->assertPresent('button#git_credential_host:focus')
        ->assertAttribute('#git_credential_host', 'aria-invalid', 'true')
        ->assertNotPresent('[data-test="git-credential-test-failure"]')
        ->click('#git_credential_host')
        ->click('[role="option"][data-state="unchecked"]')
        ->assertSeeIn('#git_credential_host', 'github.com')
        ->assertDontSee('Select the saved host to test its stored secret.')
        ->click('[data-test="git-credential-test"]')
        ->assertPresent('[data-test="git-credential-test-failure"][role="alert"]')
        ->assertSee('Authentication failed. Check the secret and username.')
        ->assertDontSee('raw probe output')
        ->assertNoJavaScriptErrors()
        ->screenshotElement('[data-slot="drawer-content"]', 'git-credential-test-failure-'.$scheme);
})->with(['light', 'dark']);
