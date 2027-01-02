<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Notifications\GapReportedNotification;
use App\Services\ActivityRetentionService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Auth\Events\Failed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PersonalDataExportFixture;

/*
 * "Export my data" (fleet F37, GDPR Art. 15 / 20): one JSON document of Instituta's stores; the
 * person's own data in every organisation, other people's records as references only, no secrets
 * or digests, nothing written but the audit entry, and no document at all when a store fails.
 */

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisationA = Organisation::factory()->create();
    $this->organisationB = Organisation::factory()->create();
});

function exportOperatorCredential(Organisation $organisation): string
{
    $operator = grantInstanceSuperAdmin(User::factory()->create());
    $principal = app(GrantOrganisationAccessAction::class)->execute($operator, $organisation, RoleEnum::Owner);

    return app(CreateApiKeyAction::class)->execute($principal, 'Privacy operator', ScopeTypeEnum::Organisation, $organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted, isOwnerEquivalent: true)['plain'];
}

function exportSubject(Organisation ...$organisations): User
{
    $user = User::factory()->create([
        'email' => 'export-me@example.test',
        'username' => 'export-me',
        'first_name' => 'Exporta',
        'last_login_ip' => '198.51.100.7',
        'two_factor_secret' => encrypt('TOTPSECRETVALUE'),
        'two_factor_recovery_codes' => encrypt(json_encode(['RECOVERY-CODE-ONE'])),
        'two_factor_confirmed_at' => now(),
        'remember_token' => 'REMEMBER-TOKEN-VALUE',
    ]);

    foreach ($organisations as $organisation) {
        assignOrganisationRole($user, AppRoleEnum::Admin->value, $organisation->id);
    }

    DB::table('sessions')->insert(['id' => 'SESSION-ID-VALUE', 'user_id' => $user->id, 'ip_address' => '198.51.100.8', 'user_agent' => 'Firefox', 'payload' => 'PAYLOAD', 'last_activity' => now()->timestamp]);
    DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'RESET-TOKEN-DIGEST', 'created_at' => now()]);

    return $user;
}

function otherPerson(Organisation $organisation): User
{
    $other = User::factory()->create(['email' => 'someone-else@example.test', 'first_name' => 'Otherina', 'last_login_ip' => '203.0.113.99']);
    assignOrganisationRole($other, AppRoleEnum::Admin->value, $organisation->id);
    DB::table('sessions')->insert(['id' => 'OTHER-SESSION', 'user_id' => $other->id, 'ip_address' => '203.0.113.98', 'user_agent' => 'Opera', 'payload' => 'PAYLOAD', 'last_activity' => now()->timestamp]);

    return $other;
}

function principalIn(User $user, Organisation $organisation): Principal
{
    return $user->principals()->where('organisation_id', $organisation->id)->sole();
}

/**
 * @param  array<string, mixed>  $attributes
 */
function gapReport(Principal $reporter, array $attributes = []): string
{
    $id = (string) Str::uuid();
    DB::table('gap_reports')->insert([
        'id' => $id, 'organisation_id' => $reporter->organisation_id, 'scope_type' => 'organisation', 'scope_id' => $reporter->organisation_id,
        'kind' => 'missing', 'status' => 'open', 'summary' => 'Gap summary', 'reported_by_principal_id' => $reporter->id,
        'created_at' => now(), 'updated_at' => now(), ...$attributes,
    ]);

    return $id;
}

it('exports the person\'s data in every organisation in the F37 shape', function (): void {
    $user = exportSubject($this->organisationA, $this->organisationB);
    $principalA = principalIn($user, $this->organisationA);
    $principalB = principalIn($user, $this->organisationB);
    ApiKey::factory()->create(['owner_principal_id' => $principalA->id, 'name' => 'Exporta laptop']);
    Proposal::factory()->create(['proposed_by_principal_id' => $principalB->id, 'title' => 'Exporta proposal', 'body' => 'Exporta draft body']);
    gapReport($principalA, ['summary' => 'Exporta gap']);
    ContextFreeze::factory()->create(['frozen_by_principal_id' => $principalB->id, 'reason' => 'Exporta freeze']);
    $this->actingAs($user);
    app(SettingsRepositoryService::class)->save(['app_name' => 'Instance setting value']);

    $document = PersonalDataExportFixture::document($user, 'cli');

    expect($document['product'])->toBe('instituta')
        ->and($document['exported_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/')
        ->and(array_keys($document['packages']))->toBe(['instituta', 'qiick/laravel-mcp-oauth', 'qiick/laravel-settings']);

    $settingReferences = $document['packages']['qiick/laravel-settings']['settings']['rows'];
    expect($settingReferences)->toHaveCount(1)
        ->and($settingReferences[0])->toMatchArray(['key' => 'app_name'])
        ->and($settingReferences[0])->not->toHaveKey('value');

    foreach ($document['packages']['instituta'] as $store) {
        expect($store['basis'])->toBeIn(['provided', 'observed'])
            ->and(array_is_list($store['rows']))->toBeTrue();

        foreach ($store['rows'] as $row) {
            expect($row['basis'] ?? 'observed')->toBeIn(['provided', 'observed']);
        }
    }

    $instituta = $document['packages']['instituta'];
    expect($instituta['users']['rows'][0])->toMatchArray(['basis' => 'provided', 'email' => 'export-me@example.test', 'first_name' => 'Exporta'])
        ->and($instituta['users']['rows'][1])->toMatchArray(['basis' => 'observed', 'last_login_ip' => '198.51.100.7'])
        ->and(array_slice($instituta['users']['rows'], 2))->toBe([
            ['basis' => 'provided', 'field' => 'password', 'value' => null, 'is_secret' => true],
            ['basis' => 'provided', 'field' => 'two_factor_secret', 'value' => null, 'is_secret' => true],
            ['basis' => 'provided', 'field' => 'two_factor_recovery_codes', 'value' => null, 'is_secret' => true],
        ])
        ->and(collect($instituta['principals']['rows'])->pluck('organisation_id')->sort()->values()->all())
        ->toBe(collect([$this->organisationA->id, $this->organisationB->id])->sort()->values()->all())
        ->and($instituta['sessions']['rows'])->toHaveCount(1)
        ->and($instituta['password_reset_tokens']['rows'])->toHaveCount(1)
        ->and($instituta['api_keys']['rows'][0])->toMatchArray(['basis' => 'provided', 'name' => 'Exporta laptop'])
        ->and($instituta['proposals']['rows'][0])->toMatchArray(['organisation_id' => $this->organisationB->id, 'body' => 'Exporta draft body'])
        ->and($instituta['gap_reports']['rows'][0])->toMatchArray(['organisation_id' => $this->organisationA->id, 'summary' => 'Exporta gap'])
        ->and($instituta['context_freezes']['rows'][0]['reason'])->toBe('Exporta freeze')
        ->and($instituta)->toHaveKeys(['agent_conversations', 'agent_conversation_messages', 'activity_log']);
});

it('redacts legacy gap notification text outside the export subject’s client perimeter', function (): void {
    $clientA = Company::factory()->client()->create(['organisation_id' => $this->organisationA->id]);
    $clientB = Company::factory()->client()->create(['organisation_id' => $this->organisationA->id]);
    $reporter = principalIn(otherPerson($this->organisationA), $this->organisationA);
    $guest = User::factory()->create();
    $principal = Principal::factory()->create(['user_id' => $guest->id, 'organisation_id' => $this->organisationA->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientB->id,
        'role' => RoleEnum::Guest,
    ]);
    $gap = gapReport($reporter, [
        'company_id' => $clientA->id,
        'scope_type' => ScopeTypeEnum::Company->value,
        'scope_id' => $clientA->id,
        'summary' => 'Private wording from client A',
    ]);
    $guest->notifications()->create([
        'id' => Str::uuid()->toString(),
        'type' => GapReportedNotification::class,
        'data' => ['type' => 'gap_reported', 'gap_report_id' => $gap, 'title' => 'Private wording from client A'],
    ]);

    $this->actingAs($guest);
    $document = PersonalDataExportFixture::document($guest, 'cli');
    $notification = $document['packages']['instituta']['notifications']['rows'][0];

    expect(json_decode($notification['data'], true))->toBe(['type' => 'gap_reported']);
    expect(json_encode($document))->not->toContain('Private wording from client A');
});

it('exports the records of the agents the person owns', function (): void {
    $user = exportSubject($this->organisationA);
    $agent = Principal::factory()->agent()->create(['organisation_id' => $this->organisationA->id, 'owner_principal_id' => principalIn($user, $this->organisationA)->id]);
    ApiKey::factory()->create(['owner_principal_id' => $agent->id, 'name' => 'Agent key']);
    Proposal::factory()->create(['proposed_by_principal_id' => $agent->id, 'body' => 'Agent draft body']);

    $instituta = PersonalDataExportFixture::document($user, 'cli')['packages']['instituta'];

    expect(collect($instituta['principals']['rows'])->pluck('id'))->toContain($agent->id)
        ->and(collect($instituta['api_keys']['rows'])->pluck('name'))->toContain('Agent key')
        ->and(collect($instituta['proposals']['rows'])->pluck('body'))->toContain('Agent draft body');
});

it('leaves out other people\'s data, secrets and internal digests', function (): void {
    $user = exportSubject($this->organisationA);
    $other = otherPerson($this->organisationA);
    $otherPrincipal = principalIn($other, $this->organisationA);
    $ownKey = ApiKey::factory()->create(['owner_principal_id' => principalIn($user, $this->organisationA)->id, 'previous_key_hash' => str_repeat('f', 64)]);
    // Records of another person: their own key, a key the person issued for them, a report the person decided.
    ApiKey::factory()->create(['owner_principal_id' => $otherPrincipal->id, 'name' => 'Otherina key']);
    $issuedKey = ApiKey::factory()->create(['owner_principal_id' => $otherPrincipal->id, 'name' => 'Issued for Otherina', 'created_by' => $user->id]);
    Proposal::factory()->create(['proposed_by_principal_id' => $otherPrincipal->id, 'body' => 'Otherina draft body']);
    $decidedReport = gapReport($otherPrincipal, ['summary' => 'Otherina gap', 'question' => 'Otherina question', 'decided_by_user_id' => $user->id, 'decided_at' => now()]);
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'EXPORT-ME@example.test'])->log('Failed login attempt');
    event(new Failed('web', null, ['email' => ' Export-Me@example.test', 'password' => 'typed']));
    event(new Failed('web', null, ['email' => $other->email, 'password' => 'typed']));
    expect(DB::table('activity_log')->where('event', 'failed')->latest('id')->value('properties'))->toContain('identifier_hash')->not->toContain($other->email);
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => $other->email])->log('Failed login attempt');
    activity()->causedBy($user)->performedOn($other)->event('updated')->withProperties(['attributes' => ['first_name' => 'Otherina']])->log('updated');

    $document = PersonalDataExportFixture::document($user, 'cli');
    $instituta = $document['packages']['instituta'];
    $json = json_encode($document, JSON_THROW_ON_ERROR);

    expect(collect($instituta['api_keys']['rows'])->firstWhere('type', 'api_keys'))->toMatchArray(['id' => $issuedKey->id, 'action' => 'created'])
        ->and(collect($instituta['gap_reports']['rows'])->firstWhere('type', 'gap_reports'))->toMatchArray(['id' => $decidedReport, 'action' => 'decided', 'basis' => 'observed'])
        ->and(collect($instituta['activity_log']['rows'])->where('event', 'failed'))->toHaveCount(2)
        ->and(collect($instituta['activity_log']['rows'])->firstWhere('event', 'updated'))->toMatchArray(['subject_type' => 'User', 'caused_by_you' => true]);

    foreach ([
        // Another person.
        $other->email, $other->public_id, 'Otherina', '203.0.113.99', '203.0.113.98', 'OTHER-SESSION', $otherPrincipal->id,
        // Secrets and digests of the person.
        $user->getRawOriginal('password'), $user->getRawOriginal('two_factor_secret'), $user->getRawOriginal('two_factor_recovery_codes'),
        // The plaintext behind the 2FA ciphertext: a decrypting regression would leak these.
        'TOTPSECRETVALUE', 'RECOVERY-CODE-ONE',
        'REMEMBER-TOKEN-VALUE', 'SESSION-ID-VALUE', 'PAYLOAD', 'RESET-TOKEN-DIGEST', $ownKey->key_hash, str_repeat('f', 64),
    ] as $forbidden) {
        expect($json)->not->toContain(trim(json_encode($forbidden, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), '"'));
    }
});

it('writes nothing but one audit entry without the content', function (): void {
    $user = exportSubject($this->organisationA);
    otherPerson($this->organisationA);
    $tables = ['users', 'api_keys', 'principals', 'sessions', 'password_reset_tokens'];
    $before = collect($tables)->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->get()->toJson()]);
    $activityCount = Activity::query()->count();

    PersonalDataExportFixture::document($user, 'profile', $user);

    foreach ($tables as $table) {
        expect(DB::table($table)->get()->toJson())->toBe($before[$table]);
    }

    $audit = Activity::query()->where('event', 'personal_data.exported')->sole();
    expect($audit->subject_id)->toBe((string) $user->id)
        ->and($audit->causer_id)->toBe((string) $user->id)
        ->and($audit->properties['surface'])->toBe('profile')
        ->and(json_encode($audit->properties))->not->toContain('export-me')
        ->and(Activity::query()->count())->toBe($activityCount + 1);
});

it('lets only the signed-in person download their own data after confirming their identity', function (): void {
    $user = exportSubject($this->organisationA);
    $other = otherPerson($this->organisationA);

    $this->get(route('profile.export'))->assertRedirect(route('login'));
    $this->withoutAutomaticIdentityConfirmation()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('profile.export'))->assertRedirect(route('password.confirm'));

    $context = $this->getJson(route('profile.export'))->assertStatus(423)->json('context');
    $proof = $this->identityProof($context)['proof'];
    $response = $this->get(route('profile.export'), ['X-Identity-Confirmation' => $proof]);

    $response->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertDownload('instituta-personal-data-'.now()->utc()->format('Y-m-d').'.json');
    $json = $response->streamedContent();
    expect(data_get(json_decode($json, true, flags: JSON_THROW_ON_ERROR), 'packages.instituta.users.rows.0.email'))->toBe('export-me@example.test')
        ->and($json)->not->toContain($other->email);
});

it('throttles the download', function (): void {
    $user = exportSubject($this->organisationA);
    $this->actingAs($user);
    $request = fn () => $this->get(route('profile.export'));

    foreach (range(1, 5) as $attempt) {
        $request()->assertOk();
    }

    $request()->assertTooManyRequests();
});

it('exports one user from the command and refuses an unknown one', function (): void {
    $user = exportSubject($this->organisationA);
    $this->artisan('instituta:export-personal-data', ['user' => $user->public_id])->assertFailed();
    putenv('INSTITUTA_API_KEY='.exportOperatorCredential($this->organisationA));

    try {
        $this->artisan('instituta:export-personal-data', ['user' => $user->public_id])
            ->expectsOutputToContain('"email": "export-me@example.test"')
            ->assertSuccessful();
        $this->artisan('instituta:export-personal-data', ['user' => (string) Str::uuid()])->assertFailed();
    } finally {
        putenv('INSTITUTA_API_KEY');
    }

    expect(Activity::query()->where('event', 'personal_data.exported')->sole()->properties['surface'])->toBe('cli');
});

it('leaves out failed sign-ins from before the account existed', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'export-me@example.test', 'password' => 'typed']));
        // Entries from before the typed value was hashed.
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'export-me'])->log('Failed login attempt');
    };
    $this->freezeSecond();
    $attempt();
    app(DeleteUserAction::class)->execute(exportSubject($this->organisationA));

    $this->travel(1)->days();
    $attempt();
    $this->travel(1)->seconds();
    $user = exportSubject($this->organisationA);
    $attempt();
    $this->travel(1)->hours();
    $attempt();

    $failedSignIns = collect(PersonalDataExportFixture::document($user, 'cli')['packages']['instituta']['activity_log']['rows'])->where('event', 'failed');

    expect($failedSignIns)->toHaveCount(4)
        ->and($failedSignIns->pluck('at')->unique()->values()->all())->toBe([
            $user->created_at?->toRfc3339String(), $user->created_at?->addHour()->toRfc3339String(),
        ]);
});

it('leaves out failed sign-ins from before the account got its current email or username', function (): void {
    $attempt = static function (): void {
        event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
        activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
    };
    $failedSignIns = static fn (User $user): array => collect(PersonalDataExportFixture::document($user->refresh(), 'cli')['packages']['instituta']['activity_log']['rows'])
        ->where('event', 'failed')->pluck('at')->all();
    $this->freezeSecond();
    $user = exportSubject($this->organisationA);
    $this->travel(1)->hours();
    $attempt();

    // The username follows later, so the attempts on it stay out for longer.
    $this->travel(1)->hours();
    $user->update(['email' => 'freed@example.test']);
    $this->travel(1)->hours();
    $attempt();
    $sinceEmail = now('UTC')->toRfc3339String();
    expect($failedSignIns($user))->toBe([$sinceEmail]);

    $this->travel(1)->hours();
    $user->update(['username' => 'freed-name']);
    // Another change of the account does not move the date.
    $this->travel(1)->hours();
    $attempt();
    $sinceUsername = now('UTC')->toRfc3339String();
    $this->travel(1)->hours();
    $user->update(['first_name' => 'Renamed']);

    expect($failedSignIns($user))->toBe([$sinceEmail, $sinceUsername, $sinceUsername]);
});

/** One failed sign-in on `freed@example.test`, hashed, and one on `freed-name` as older releases stored it. */
function failOnFreedIdentifiers(): void
{
    event(new Failed('web', null, ['email' => 'freed@example.test', 'password' => 'typed']));
    activity()->causedByAnonymous()->useLog('auth')->event('failed')->withProperties(['identifier' => 'freed-name'])->log('Failed login attempt');
}

function exportedFailures(User $user): int
{
    return collect(PersonalDataExportFixture::document($user->refresh(), 'cli')['packages']['instituta']['activity_log']['rows'])->where('event', 'failed')->count();
}

it('tells attempts in the second of the change apart by their order, and leaves them out once that is unknown', function (bool $isNewAccount): void {
    $this->freezeSecond();
    $user = $isNewAccount ? null : exportSubject($this->organisationA);
    failOnFreedIdentifiers();
    $user === null
        ? $user = User::factory()->create(['email' => 'freed@example.test', 'username' => 'freed-name'])
        : $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    failOnFreedIdentifiers();

    expect(exportedFailures($user))->toBe(2);

    // What the purge does after a year. Failed sign-ins stay for two.
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
})->with(['new account' => true, 'changed account' => false]);

it('leaves out attempts from before a change whose activity entry was purged', function (): void {
    useSharedLockStore();
    app(SettingsRepositoryService::class)->save(['activity_keep_latest' => 0, 'activity_max_rows' => null]);
    app(ActivityRetentionService::class)->applyPolicy();
    $user = exportSubject($this->organisationA);
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    $this->travel(1)->days();
    failOnFreedIdentifiers();

    $this->travel(400)->days();
    $this->artisan('audit:prune')->assertSuccessful();

    expect(DB::table('activity_log')->whereIn('event', ['created', 'updated'])->count())->toBe(0)
        ->and(DB::table('activity_log')->where('event', 'failed')->count())->toBe(4)
        ->and(exportedFailures($user))->toBe(2);
});

it('never lists attempts from before the account existed, even when its other dates say so', function (): void {
    $user = exportSubject($this->organisationA);
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    DB::table('activity_log')->whereIn('event', ['created', 'updated'])->delete();
    DB::table('users')->where('id', $user->id)->update(['created_at' => now('UTC'), 'email_set_at' => now('UTC')->subDays(2), 'username_set_at' => now('UTC')->subDays(2)]);
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(0);

    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
});

it('starts existing accounts at the migration, whatever their activity says', function (): void {
    $this->freezeSecond();
    $user = exportSubject($this->organisationA);
    $withoutUsername = User::factory()->create(['username' => null]);
    // An old entry can outlive the entry of the last change, for example under legal hold.
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('activity_log')->update(['retain_until' => now('UTC')->addYears(5)]);
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    DB::table('users')->update(['email_set_at' => null, 'username_set_at' => null]);
    expect(exportedFailures($user))->toBe(0);

    (require database_path('migrations/2026_12_23_080000_add_identifier_dates_to_users.php'))->up();

    expect($user->refresh()->email_set_at?->equalTo(now()))->toBeTrue()
        ->and($user->username_set_at?->equalTo(now()))->toBeTrue()
        ->and($withoutUsername->refresh()->username_set_at)->toBeNull()
        ->and(exportedFailures($user))->toBe(0);
    $this->travel(1)->seconds();
    failOnFreedIdentifiers();
    expect(exportedFailures($user))->toBe(2);
});

it('dates accounts the previous release creates, and follows its changes while their entry exists', function (): void {
    $columns = array_diff_key((array) DB::table('users')->find(User::factory()->create()->id), array_flip(['id', 'email_set_at', 'username_set_at']));
    // The test transaction is older than this, and must not give the date.
    sleep(2);
    $insertedAt = now()->startOfSecond();
    $id = DB::table('users')->insertGetId([...$columns, 'public_id' => (string) Str::uuid7(), 'email' => 'previous@example.test', 'username' => 'previous-release']);
    $user = User::query()->findOrFail($id);

    // The database clock, in UTC. PostgreSQL rounds to the second.
    foreach ([$user->email_set_at, $user->username_set_at] as $setAt) {
        expect($setAt?->betweenIncluded($insertedAt, $insertedAt->addSeconds(5)))->toBeTrue();
    }

    $dates = $user->only(['email_set_at', 'username_set_at']);
    $this->travel(1)->days();
    failOnFreedIdentifiers();
    $this->travel(1)->days();
    $user->update(['email' => 'freed@example.test', 'username' => 'freed-name']);
    DB::table('users')->where('id', $id)->update($dates);
    failOnFreedIdentifiers();

    expect(exportedFailures($user))->toBe(2);
});

it('fails closed: a store error yields no document and no audit entry', function (): void {
    $user = exportSubject($this->organisationA);
    $operatorCredential = exportOperatorCredential($this->organisationA);
    // The proposals store fails mid-document, after the earlier stores were already read.
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_contains($query, 'proposals')) {
            throw new RuntimeException('Proposals store unreadable.');
        }
    });

    $response = $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->get(route('profile.export'));

    $response->assertServerError()->assertHeaderMissing('Content-Disposition');
    putenv('INSTITUTA_API_KEY='.$operatorCredential);
    try {
        expect(fn () => $this->artisan('instituta:export-personal-data', ['user' => $user->public_id])->run())
            ->toThrow(RuntimeException::class, 'Proposals store unreadable.');
    } finally {
        putenv('INSTITUTA_API_KEY');
    }
    expect(Activity::query()->where('event', 'personal_data.exported')->exists())->toBeFalse();
});

it('writes all session rows across the export batch boundary', function (): void {
    $user = exportSubject($this->organisationA);
    $ids = range(1, 1002);
    foreach (array_chunk($ids, 100) as $chunk) {
        DB::table('sessions')->insert(array_map(fn (int $sequence): array => [
            'id' => str_pad((string) $sequence, 40, '0', STR_PAD_LEFT),
            'user_id' => $user->id,
            'payload' => 'session secret',
            'user_agent' => 'fixture-'.$sequence,
            'last_activity' => $sequence,
        ], $chunk));
    }

    $sessions = array_values(array_filter(
        PersonalDataExportFixture::document($user, 'cli')['packages']['instituta']['sessions']['rows'],
        fn (array $row): bool => str_starts_with((string) $row['user_agent'], 'fixture-'),
    ));
    expect($sessions)->toHaveCount(1002)
        ->and($sessions[1000]['user_agent'])->toBe('fixture-1001')
        ->and($sessions[1001])->not->toHaveKey('id')->not->toHaveKey('payload');
});
