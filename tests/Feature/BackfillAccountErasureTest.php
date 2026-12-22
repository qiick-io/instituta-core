<?php

declare(strict_types=1);

use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Str;
use Qiick\Access\Enums\DeactivationReasonEnum;

it('cleans identifiable leftovers for erased accounts and is safe to rerun', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $softDeleted = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $invitation = OrganisationInvitation::query()->create([
        'organisation_id' => $organisation->id,
        'email' => $user->email,
        'roles' => [],
        'token_hash' => hash('sha256', Str::random()),
        'invited_by_user_id' => $other->id,
        'expires_at' => now()->subDay(),
        'accepted_at' => now()->subDays(2),
    ]);
    activity('auth')->causedBy($user)->event('organisation_invitation_accepted')
        ->withProperties(['public_id' => $invitation->public_id])->log('Organisation invitation accepted');

    $user->passkeys()->create(['name' => 'Erased passkey', 'credential_id' => 'erased-account-key', 'credential' => []]);
    $other->passkeys()->create(['name' => 'Other passkey', 'credential_id' => 'other-account-key', 'credential' => []]);
    $softDeleted->passkeys()->create(['name' => 'Retained passkey', 'credential_id' => 'retained-account-key', 'credential' => []]);
    $softDeleted->delete();
    $user->forceFill(['email' => 'deleted+'.$user->public_id.'@example.invalid'])->saveQuietly();
    $user->delete();

    $erasedPrincipal = Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => null,
        'name' => 'Erased user',
        'deactivated_at' => now(),
        'deactivation_reason' => DeactivationReasonEnum::Erased,
    ]);
    $key = ApiKey::factory()->create([
        'owner_principal_id' => $erasedPrincipal->id,
        'name' => 'Deleted key '.$user->public_id,
        'revoked_at' => now(),
        'last_used_ip' => '203.0.113.1',
    ]);
    $otherKey = ApiKey::factory()->create(['last_used_ip' => '203.0.113.2']);
    $erasedAgent = Principal::factory()->agent()->create([
        'organisation_id' => $organisation->id,
        'user_id' => null,
        'owner_principal_id' => null,
        'name' => 'Erased owner',
        'deactivated_at' => now(),
        'deactivation_reason' => DeactivationReasonEnum::OwnerDeactivated,
    ]);
    $agentKey = ApiKey::factory()->create([
        'owner_principal_id' => $erasedAgent->id,
        'revoked_at' => now(),
        'last_used_ip' => '203.0.113.3',
    ]);

    $this->artisan('instituta:backfill-account-erasure')->assertSuccessful();
    expect($user->passkeys()->exists())->toBeFalse()
        ->and(OrganisationInvitation::query()->whereKey($invitation->getKey())->exists())->toBeFalse()
        ->and($key->refresh()->last_used_ip)->toBeNull()
        ->and($agentKey->refresh()->last_used_ip)->toBeNull()
        ->and($other->passkeys()->exists())->toBeTrue()
        ->and($softDeleted->passkeys()->exists())->toBeTrue()
        ->and($otherKey->refresh()->last_used_ip)->toBe('203.0.113.2');
    $this->artisan('instituta:backfill-account-erasure')
        ->expectsOutput('Removed 0 passkeys and 0 invitations and cleared 0 API key IPs.')
        ->assertSuccessful();
});
