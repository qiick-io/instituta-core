<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\SetSourceTrustAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use App\Services\SessionPerimeterService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Laravel\Fortify\Fortify;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake();
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $this->organisation->id);
    $this->source = Source::factory()->github()->shared()->create([
        'organisation_id' => $this->organisation->id,
        'name' => 'Operating Handbook',
    ]);
});

/** @return array<string, mixed> */
function repositoryTrustPromotionPayload(Source $source, TrustLevelEnum $level = TrustLevelEnum::Authoritative): array
{
    return [
        'trust_level' => $level->value,
        'trust_configuration' => $source->refresh()->trustConfigurationFingerprint(),
        'confirmed' => true,
        'password' => 'password',
        'source_name_confirmation' => $source->name,
    ];
}

it('refuses an organisation member without the trust permission', function (): void {
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);

    $this->actingAs($member)->patchJson(route('repositories.trust.update', $this->source), repositoryTrustPromotionPayload($this->source))
        ->assertForbidden();
    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
});

it('refuses a company-scoped owner raising trust on an organisation-wide source', function (): void {
    $company = Company::factory()->for($this->organisation)->create();
    $companyOwner = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id, 'user_id' => $companyOwner->id, 'type' => 'person']);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company->id], isOwner: true);

    $response = $this->actingAs($companyOwner)
        ->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'company', SessionPerimeterService::SESSION_SCOPE_ID => $company->id])
        ->patchJson(route('repositories.trust.update', $this->source), repositoryTrustPromotionPayload($this->source));

    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
    $response->assertForbidden();
});

it('refuses an admin of another organisation who is only a member here', function (): void {
    $other = Organisation::factory()->create();
    $user = assignOrganisationRole(User::factory()->create(), ApplicationRoleEnum::Admin, $other->id);
    app(GrantOrganisationAccessAction::class)->execute($user, $this->organisation, RoleEnum::Member);

    $this->actingAs($user)
        ->withSession([SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $this->organisation->id])
        ->patchJson(route('repositories.trust.update', $this->source), repositoryTrustPromotionPayload($this->source))
        ->assertForbidden();
    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
});

it('ignores trust fields when a repository is created', function (): void {
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('github.com')->once()->andReturn(['8.8.8.8']);
    $this->app->instance(HostResolverContract::class, $resolver);
    $this->app->forgetInstance(RemoteUrlGuard::class);
    Process::fake(fn (PendingProcess $process) => in_array('help', (array) $process->command, true)
        ? Process::result(output: "http.curloptResolve\n")
        : Process::result());

    $this->actingAs($this->owner)->postJson(route('repositories.store'), [
        'name' => 'Injected',
        'provider' => 'github',
        'remote_url' => 'https://github.com/example/injected.git',
        'adapter' => 'instituta',
        'default_visibility' => 'internal',
        'trust_level' => 'authoritative',
        'maximum_trust_level' => 'authoritative',
    ])->assertValid();

    $created = Source::query()->where('name', 'Injected')->first();
    expect($created)->not->toBeNull()
        ->and($created->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($created->trust_level)->toBe(TrustLevelEnum::Untrusted);
});

it('rejects a promotion confirmed against a ceiling that changed meanwhile', function (): void {
    $this->source->update(['maximum_trust_level' => TrustLevelEnum::Reference, 'trust_level' => TrustLevelEnum::Reference]);
    $stale = repositoryTrustPromotionPayload($this->source);
    app(SetSourceTrustAction::class)->execute($this->source, TrustLevelEnum::Untrusted);

    $this->actingAs($this->owner)->patchJson(route('repositories.trust.update', $this->source), $stale)
        ->assertUnprocessable()->assertJsonValidationErrors('trust_configuration');
    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
});

it('refuses to promote a source to Rules to follow with the password alone, whatever the form carries', function (mixed $password): void {
    $url = route('repositories.trust.update', $this->source);
    $draft = [...repositoryTrustPromotionPayload($this->source), 'password' => $password];
    $this->withoutAutomaticIdentityConfirmation()->actingAs($this->owner);

    // The typed source name is in the draft: a sole password still cannot confirm it.
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    $this->patchJson($url, $draft)->assertStatus(423);

    // With an authenticator app the password counts only together with a valid code.
    $this->owner->forceFill([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now(),
    ])->save();
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password_and_totp'])->assertOk()->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'code' => '000000'])->assertUnprocessable();
    $this->patchJson($url, $draft)->assertStatus(423);

    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
    Queue::assertNothingPushed();
})->with(['blank' => '', 'spaces' => '   ', 'array' => [['password']], 'correct' => 'password']);

it('keeps password and typed name out of the audit record and names the actor', function (): void {
    $this->actingAs($this->owner)->patch(route('repositories.trust.update', $this->source), repositoryTrustPromotionPayload($this->source))
        ->assertSessionHasNoErrors();

    $event = Activity::query()->where('event', 'source.trust_changed')->sole();
    expect($event->causer_id)->toBe((string) $this->owner->id)
        ->and($event->properties->only(['from', 'to'])->all())->toBe(['from' => 'untrusted', 'to' => 'authoritative'])
        ->and($event->properties->toJson())->not->toContain('password')
        ->and($event->properties->toJson())->not->toContain($this->source->remote_url);
});

it('caps the effective level to the ceiling at once when demoted', function (): void {
    $this->source->update(['maximum_trust_level' => TrustLevelEnum::Authoritative, 'trust_level' => TrustLevelEnum::Authoritative]);

    $this->actingAs($this->owner)->patch(route('repositories.trust.update', $this->source), [
        'trust_level' => 'reference',
        'trust_configuration' => $this->source->refresh()->trustConfigurationFingerprint(),
    ])->assertSessionHasNoErrors();

    expect($this->source->fresh()->trust_level)->toBe(TrustLevelEnum::Reference);
    Queue::assertNothingPushed();
});

it('records no actor for a CLI ceiling change', function (): void {
    $this->artisan('instituta:source-trust', ['source' => $this->source->id, 'level' => 'authoritative'])->assertSuccessful();

    $event = Activity::query()->where('event', 'source.trust_changed')->sole();
    expect($event->causer_id)->toBeNull();
});

it('requires the dedicated permission for either direction at every brain owner scope', function (ScopeTypeEnum $scopeType): void {
    $brainOwner = User::factory()->create();
    $scopeId = $this->organisation->id;
    $source = $this->source;

    if ($scopeType === ScopeTypeEnum::Company) {
        $company = Company::factory()->for($this->organisation)->create();
        $scopeId = $company->id;
        $source = Source::factory()->github()->for($this->organisation)->for($company)->create([
            'scope_type' => ScopeTypeEnum::Company,
            'name' => 'Company Handbook',
        ]);
    }

    $principal = Principal::factory()->create([
        'organisation_id' => $this->organisation->id,
        'user_id' => $brainOwner->id,
        'type' => 'person',
    ]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId], isOwner: true);

    $source->update(['maximum_trust_level' => TrustLevelEnum::Reference, 'trust_level' => TrustLevelEnum::Reference]);
    $target = route('repositories.trust.update', $source);

    $this->actingAs($brainOwner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => $scopeType->value,
        SessionPerimeterService::SESSION_SCOPE_ID => $scopeId,
    ])->patchJson($target, repositoryTrustPromotionPayload($source))->assertForbidden();

    $this->patchJson($target, [
        'trust_level' => TrustLevelEnum::Untrusted->value,
        'trust_configuration' => $source->refresh()->trustConfigurationFingerprint(),
    ])->assertForbidden();

    expect($brainOwner->can(PermissionEnum::CanManageSourceTrust->value))->toBeFalse()
        ->and($source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference);
    Queue::assertNothingPushed();
})->with([ScopeTypeEnum::Organisation, ScopeTypeEnum::Company]);
