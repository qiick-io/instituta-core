<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\ActivityEventLoggerService;
use App\Services\BrainRequestScopeService;
use App\Services\ClientExportService;
use App\Services\ContextFreezeService;
use App\Services\PrincipalLifecycleService;
use App\Services\SettingsRepositoryService;
use App\Services\SourceRegistryService;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Qiick\Audit\Audit;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * @return array{org: Organisation, user: User, principal: Principal}
 */
function activityOwnerContext(): array
{
    $org = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return compact('org', 'user', 'principal');
}

it('shows the saved general retention on both activity views', function (): void {
    config(['activitylog.clean_after_days' => 365]);
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 500]);
    ['user' => $owner] = activityOwnerContext();

    foreach ([$owner, User::factory()->create()] as $user) {
        $this->actingAs($user)->get(route('activity.index'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('retention_days', 500));
    }
});

it('logs login and failed login under the auth log', function (): void {
    $user = User::factory()->create([
        'password' => 'password',
    ]);

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'password',
    ])->assertRedirect();

    expect(Activity::query()
        ->where('log_name', 'auth')
        ->where('event', 'login')
        ->where('causer_id', $user->id)
        ->exists())->toBeTrue();

    $this->post(route('logout'));

    $this->post(route('login.store'), [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    expect(Activity::query()
        ->where('log_name', 'auth')
        ->where('event', 'failed')
        ->exists())->toBeTrue();
});

it('logs grant creation and principal deactivation', function (): void {
    ['org' => $org, 'user' => $user, 'principal' => $principal] = activityOwnerContext();
    $this->actingAs($user);

    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
    ]);

    expect(Activity::query()
        ->where('properties->public_id', $grant->publicId)
        ->where('event', 'create')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();

    app(PrincipalLifecycleService::class)->deactivate($principal);

    expect(Activity::query()
        ->where('event', 'principal.deactivated')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();
});

it('logs api key create and revoke with organisation stamp', function (): void {
    ['org' => $org, 'principal' => $principal] = activityOwnerContext();

    $issuer = app(CreateApiKeyAction::class);
    $revoke = app(RevokeApiKeyAction::class);
    $created = $issuer->execute(
        principal: $principal,
        name: 'audit-key',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );

    expect(Activity::query()
        ->where('event', 'created')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();

    $revoke->execute($created['key']);

    expect(Activity::query()
        ->where('event', 'revoked')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();
});

it('logs source add, freeze, unfreeze and export events', function (): void {
    ['org' => $org, 'user' => $user, 'principal' => $principal] = activityOwnerContext();
    $this->actingAs($user);

    $source = app(SourceRegistryService::class)->add(
        organisation: $org,
        name: 'fixture',
        provider: SourceProviderEnum::Local,
        localPath: base_path('tests/Unit/Brain/Fixtures'),
    );

    expect(Activity::query()
        ->where('event', 'source.added')
        ->where('organisation_id', $org->id)
        ->where('subject_id', $source->id)
        ->exists())->toBeTrue();

    $vault = VaultVersion::factory()->create([
        'organisation_id' => $org->id,
    ]);

    $freeze = app(ContextFreezeService::class)->freeze(
        vault: $vault,
        principal: $principal,
        reason: 'audit test',
    );

    expect(Activity::query()
        ->where('event', 'freeze.created')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();

    app(ContextFreezeService::class)->unfreeze($freeze, $principal);

    expect(Activity::query()
        ->where('event', 'freeze.lifted')
        ->where('organisation_id', $org->id)
        ->exists())->toBeTrue();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
    ]);

    $exportRoot = storage_path('framework/testing/activity-export-'.uniqid());
    File::ensureDirectoryExists($exportRoot);

    try {
        $this->actingAs($user);
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $org->id);
        app(ClientExportService::class)->export($client, $perimeter, $exportRoot);

        expect(Activity::query()
            ->where('event', 'export.completed')
            ->where('organisation_id', $org->id)
            ->exists())->toBeTrue();
    } finally {
        File::deleteDirectory($exportRoot);
    }
});

it('logs settings key changes without secret values and proposal helper events', function (): void {
    ['org' => $org, 'user' => $user] = activityOwnerContext();
    $this->actingAs($user);

    $this->patch(route('profile.update'), [
        'first_name' => 'Renamed',
        'last_name' => 'Owner',
        'email' => $user->email,
        'locale' => 'en',
        'timezone' => 'UTC',
    ])->assertRedirect();

    $settings = Activity::query()
        ->where('event', 'settings.updated')
        ->where('organisation_id', $org->id)
        ->latest('id')
        ->first();

    expect($settings)->not->toBeNull();
    $meta = $settings->properties?->toArray() ?? [];
    expect($meta['keys'] ?? null)->toContain('first_name')
        ->and($meta)->not->toHaveKey('first_name');

    $logger = app(ActivityEventLoggerService::class);
    $subject = Source::factory()->create(['organisation_id' => $org->id]);

    $logger->proposalOpened($subject, $user, ['organisation_id' => $org->id, 'proposal_id' => 'p1']);
    $logger->proposalAccepted($subject, $user, ['organisation_id' => $org->id, 'proposal_id' => 'p1']);
    $logger->proposalRejected($subject, $user, ['organisation_id' => $org->id, 'proposal_id' => 'p1']);
    $logger->scannerSkips($subject, [['path' => 'secret.env', 'reason' => 'pii']]);
    $logger->principalExpired($user->principals()->first());
    $logger->twoFactorEnabled($user, $org->id);
    $logger->twoFactorDisabled($user, $org->id);

    foreach ([
        'proposal.opened',
        'proposal.accepted',
        'proposal.rejected',
        'source.scanner_skip',
        'principal.expired',
        'two_factor.enabled',
        'two_factor.disabled',
    ] as $event) {
        expect(Activity::query()->where('event', $event)->where('organisation_id', $org->id)->exists())->toBeTrue();
    }
});

it('logs the files a sync skipped as one entry with the count, reasons and paths', function (): void {
    ['org' => $org] = activityOwnerContext();
    $source = Source::factory()->create(['organisation_id' => $org->id]);

    app(ActivityEventLoggerService::class)->scannerSkips($source, [
        ['path' => 'secret.env', 'reason' => 'pii'],
        ['path' => 'logo.png', 'reason' => 'not_markdown'],
        ['path' => 'icon.png', 'reason' => 'not_markdown'],
    ]);

    $entry = Activity::query()->where('event', 'source.scanner_skip')->sole();

    expect($entry->properties['count'])->toBe(3)
        ->and($entry->properties['reasons'])->toBe(['pii' => 1, 'not_markdown' => 2])
        ->and($entry->properties['paths'])->toBe(['secret.env', 'logo.png', 'icon.png']);
});

it('scopes the activity page to the owner organisation and hides other tenants', function (): void {
    ['org' => $orgA, 'user' => $ownerA] = activityOwnerContext();
    ['org' => $orgB, 'user' => $ownerB] = activityOwnerContext();

    activity('keys')
        ->causedBy($ownerA)
        ->event('created')
        ->withProperties(['organisation_id' => $orgA->id])
        ->log('org-a-only');

    activity('keys')
        ->causedBy($ownerB)
        ->event('created')
        ->withProperties(['organisation_id' => $orgB->id])
        ->log('org-b-only');

    $this->actingAs($ownerA)
        ->get(route('activity.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('activity/index')
            ->where('is_owner', true)
            ->has('activityLogs.data')
            ->where('activityLogs.data', function ($rows) use ($orgA): bool {
                $descriptions = collect($rows)->pluck('description')->all();

                return in_array('org-a-only', $descriptions, true)
                    && ! in_array('org-b-only', $descriptions, true)
                    && collect($rows)->every(fn ($row) => ($row['organisation_id'] ?? null) === $orgA->id
                        || ! array_key_exists('organisation_id', $row));
            }));

    $member = User::factory()->create();
    $memberPrincipal = Principal::factory()->create([
        'organisation_id' => $orgA->id,
        'user_id' => $member->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $memberPrincipal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgA->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $this->actingAs($member)
        ->get(route('activity.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('activity/index')
            ->where('is_owner', false)
            ->where('activityLogs.data', []));
});

it('filters activity logs by log name and event', function (): void {
    ['org' => $org, 'user' => $user] = activityOwnerContext();
    $this->actingAs($user);

    activity('auth')
        ->causedBy($user)
        ->event('login')
        ->withProperties(['organisation_id' => $org->id])
        ->log('login-row');

    activity('keys')
        ->causedBy($user)
        ->event('created')
        ->withProperties(['organisation_id' => $org->id])
        ->log('key-row');

    $this->get(route('activity.index', ['log_name' => 'auth', 'event' => 'login']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('activity/index')
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'login-row'));
});

it('honours allowed per_page sizes and falls back for unsupported values', function (): void {
    ['org' => $org, 'user' => $owner] = activityOwnerContext();
    $this->actingAs($owner);

    for ($index = 0; $index < 25; $index++) {
        activity('default')
            ->causedBy($owner)
            ->event('updated')
            ->withProperties(['organisation_id' => $org->id])
            ->log('page-row-'.$index);
    }

    $this->get(route('activity.index', ['per_page' => 10]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('activityLogs.meta.per_page', 10)
            ->has('activityLogs.data', 10));

    $this->get(route('activity.index', ['per_page' => 15]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('activityLogs.meta.per_page', 20));
});

it('filters activity by multi user_ids and still accepts legacy causer_id', function (): void {
    ['org' => $org, 'user' => $owner] = activityOwnerContext();
    $other = User::factory()->create();
    $otherPrincipal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $other->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $otherPrincipal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    activity('keys')
        ->causedBy($owner)
        ->event('created')
        ->withProperties(['organisation_id' => $org->id])
        ->log('owner-row');

    activity('keys')
        ->causedBy($other)
        ->event('created')
        ->withProperties(['organisation_id' => $org->id])
        ->log('other-row');

    $this->actingAs($owner)
        ->get(route('activity.index', ['user_ids' => $owner->id.','.$other->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('activityLogs.data', 2)
            ->where('filters.user_ids', [$owner->id, $other->id]));

    $this->actingAs($owner)
        ->get(route('activity.index', ['causer_id' => $owner->id]))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('activityLogs.data', 1)
            ->where('activityLogs.data.0.description', 'owner-row')
            ->where('filters.user_ids', [$owner->id]));
});

it('exports filtered activity as json and csv', function (): void {
    ['org' => $org, 'user' => $owner] = activityOwnerContext();

    activity('keys')
        ->causedBy($owner)
        ->event('created')
        ->withProperties(['organisation_id' => $org->id])
        ->log('export-row');

    $json = $this->actingAs($owner)
        ->get(route('activity.export', ['format' => 'json', 'user_ids' => (string) $owner->id]));

    $json->assertOk()
        ->assertHeader('content-type', 'application/json; charset=UTF-8');
    expect($json->streamedContent())->toContain('export-row');

    $csv = $this->actingAs($owner)
        ->get(route('activity.export', ['format' => 'csv']));

    $csv->assertOk()
        ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    expect($csv->streamedContent())->toContain('export-row');

    expect(Activity::query()
        ->where('event', 'activity_exported')
        ->exists())->toBeTrue();
});

it('writes activity csv exports that hold no formula for a reader with any separator', function (string $separator): void {
    ['org' => $org, 'user' => $owner] = activityOwnerContext();
    $payloads = [
        '=1+1', '+1+1', '-1+1', '@SUM(1+1)', "\t=1+1", "\r=1+1", "\n=1+1", "\u{200B}=1+1", "\u{FEFF}=1+1", "\x00=1+1",
        'x;=1+1;y', "x\t=1+1\ty", "x\n=1+1\ny", 'x; "=1+1', 'Mozilla\\",=1+1,"',
    ];

    foreach ($payloads as $payload) {
        activity('keys')
            ->causedBy($owner)
            ->event('created')
            ->withProperties(['organisation_id' => $org->id, 'user_agent' => $payload])
            ->log($payload);
    }

    $body = $this->actingAs($owner)->get(route('activity.export', ['format' => 'csv']))->assertOk()->streamedContent();
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, substr($body, strlen("\u{FEFF}")));
    rewind($stream);
    $rows = [];

    while (($row = fgetcsv($stream, separator: $separator, escape: '')) !== false) {
        $rows[] = $row;
    }

    $formulas = preg_grep('/^[\s"\x00\x{200B}\x{FEFF}]*[=+\-@]/u', array_merge(...$rows));

    expect(count($rows))->toBeGreaterThan(count($payloads))
        ->and($formulas)->toBe([]);

    if ($separator === ',') {
        // The double quote after a backslash stays inside its cell.
        expect(array_unique(array_map(count(...), $rows)))->toBe([count($rows[0])])
            ->and(array_column($rows, array_search('description', $rows[0], true)))->toContain("'=1+1", 'Mozilla\\",=1+1,"');
    }
})->with(['comma' => ',', 'semicolon' => ';', 'tab' => "\t"]);

it('logs a package erasure proof with a translated event type', function (): void {
    $entry = activity()->event('updated')->log('Audit label fixture');

    expect($entry)->not->toBeNull();

    $entry->getConnection()->transaction(fn () => Audit::recordErasure([$entry->public_id]));

    $proofEvent = Activity::query()->where('is_erasure_record', true)->sole()->event;

    expect($this->recordedActivityEvents)->toHaveKey($proofEvent);
});
