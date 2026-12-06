<?php

declare(strict_types=1);

// Review probes for PR #510 (untracked). Each test states the expected safe behaviour.

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\EmailTemplateTypeEnum;
use App\Models\Activity;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\EmailTemplateService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->withoutVite();
});

function probeOwner(): array
{
    $org = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id, 'user_id' => $user->id, 'type' => 'person']);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return [$org, $user];
}

it('P1 export masks a deleted causer like the index does', function (): void {
    [$org, $owner] = probeOwner();
    $gone = User::factory()->create(['email' => 'erased.person@example.com']);
    activity('keys')->causedBy($gone)->event('created')->withProperties(['organisation_id' => $org->id])->log('gone-row');
    $gone->delete();

    $index = $this->actingAs($owner)->get(route('activity.index'));
    expect(json_encode($index->viewData('page')['props']))->not->toContain('erased.person@example.com');

    $csv = $this->actingAs($owner)->get(route('activity.export', ['format' => 'csv']))->streamedContent();
    expect($csv)->not->toContain('erased.person@example.com');
});

it('P2 export exposes only public ids, not database keys (resource rule)', function (): void {
    [$org, $owner] = probeOwner();
    activity('keys')->causedBy($owner)->event('created')->withProperties(['organisation_id' => $org->id])->log('k-row');

    $rows = json_decode($this->actingAs($owner)->get(route('activity.export', ['format' => 'json']))->streamedContent(), true);
    $row = collect($rows)->firstWhere('description', 'k-row');

    expect($row['causer_id'])->not->toBe($owner->id);
});

it('P3 export cap keeps the newest rows (limit + lazyByIdDesc)', function (): void {
    [$org, $owner] = probeOwner();
    foreach (range(1, 5) as $n) {
        activity('keys')->causedBy($owner)->event('created')->withProperties(['organisation_id' => $org->id])->log("row-{$n}");
    }

    $ids = Activity::query()->forOrganisation($org->id)->latest('id')->limit(2)->lazyByIdDesc(1)->pluck('description')->all();
    expect($ids)->toBe(['row-5', 'row-4']);
});

it('P4 csv neutralises formula cells and logs the export', function (): void {
    [$org, $owner] = probeOwner();
    activity('keys')->causedBy($owner)->event('created')->withProperties(['organisation_id' => $org->id])->log('=HYPERLINK("http://evil","x")');

    $csv = $this->actingAs($owner)->get(route('activity.export', ['format' => 'csv']))->streamedContent();
    expect($csv)->toContain("'=HYPERLINK")
        ->and($csv)->not->toMatch('/(^|,)"?=HYPERLINK/m');
    expect(Activity::query()->where('event', 'activity_exported')->where('organisation_id', $org->id)->exists())->toBeTrue();
});

it('P5 non-owner member cannot export', function (): void {
    [$org] = probeOwner();
    $member = User::factory()->create();
    $p = Principal::factory()->create(['organisation_id' => $org->id, 'user_id' => $member->id, 'type' => 'person']);
    createBrainGrant([
        'principal_id' => $p->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $this->actingAs($member)->get(route('activity.export', ['format' => 'csv']))->assertForbidden();
    expect($this->get(route('activity.export'))->status())->toBeIn([302, 401, 403]);
});

it('P6 an SVG with script is rejected or served sandboxed', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Storage::fake('local');
    $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(document.cookie)</script></svg>');

    $response = $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))->put(route('appearance.update'), [
        'theme_preset' => 'salvia', 'default_appearance' => 'system', 'project_logo' => $svg,
    ]);

    $stored = app(SettingsRepositoryService::class)->all()['project_logo'] ?? null;
    // Strict lesson: an SVG carrying <script> must never be stored.
    expect($stored)->toBeNull();
});

it('P6b a stored SVG is served with a sandbox CSP and nosniff', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Storage::fake('local');
    // Clean SVG only: scripted SVGs are rejected at upload (P6), so CSP is defence in depth.
    $svg = UploadedFile::fake()->createWithContent(
        'logo.svg',
        '<svg xmlns="http://www.w3.org/2000/svg"><rect width="10" height="10"/></svg>',
    );
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))->put(route('appearance.update'), [
        'theme_preset' => 'salvia', 'default_appearance' => 'system', 'project_logo' => $svg,
    ]);
    auth()->logout();

    $this->get(route('branding.show', ['asset' => 'logo']))
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");
});

it('P6c an HTML file renamed to .svg or .png is rejected', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Storage::fake('local');
    // A real file, so the mimes rule sniffs content (fake files take the MIME from the name).
    $path = tempnam(sys_get_temp_dir(), 'probe');
    file_put_contents($path, '<html><script>alert(1)</script></html>');
    $html = new UploadedFile($path, 'logo.png', null, null, true);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))->put(route('appearance.update'), [
        'theme_preset' => 'salvia', 'default_appearance' => 'system', 'project_logo' => $html,
    ])->assertSessionHasErrors('project_logo');
    expect(app(SettingsRepositoryService::class)->all()['project_logo'] ?? null)->toBeNull();
});

it('P7 template HTML and placeholder values are escaped in the rendered mail', function (): void {
    app(SettingsRepositoryService::class)->save(['email_templates' => ['invitation' => ['en' => [
        'subject' => 'Hi', 'body' => "<script>alert(1)</script> <img src=x onerror=alert(1)>\n\nJoin {{organization_name}}", 'action_label' => 'Go',
    ]]]]);

    $html = (string) app(EmailTemplateService::class)->mailMessage(EmailTemplateTypeEnum::Invitation, 'en', [
        'app_name' => 'App', 'organization_name' => '<b>Org</b>{{url}}', 'url' => 'https://example.test/accept',
    ])->render();

    expect($html)->not->toContain('<script>alert(1)')
        ->and($html)->not->toContain('<img src=x')
        ->and($html)->not->toContain('<b>Org</b>')
        ->and($html)->toContain('{{url}}'); // placeholder values are not re-expanded
});
