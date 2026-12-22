<?php

declare(strict_types=1);

use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\ScopeTypeEnum;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use App\Services\AgentLessonService;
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

it('removes lesson prose left by earlier submitter, issuer and reviewer erasures', function (): void {
    $owner = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $owner);
    $active = Principal::factory()->for($organisation)->for($owner)->create();
    $erased = Principal::factory()->for($organisation)->create([
        'user_id' => null, 'name' => 'Erased user', 'deactivated_at' => now(),
        'deactivation_reason' => DeactivationReasonEnum::Erased,
    ]);
    $erasedAgent = Principal::factory()->agent()->for($organisation)->create([
        'owner_principal_id' => null, 'name' => 'Erased owner', 'deactivated_at' => now(),
        'deactivation_reason' => DeactivationReasonEnum::OwnerDeactivated,
    ]);
    $agentKey = ApiKey::factory()->create(['owner_principal_id' => $erasedAgent->id, 'revoked_at' => now()]);
    $formerIssuer = User::factory()->create();
    $issuedKey = ApiKey::factory()->create(['owner_principal_id' => $active->id, 'created_by' => $formerIssuer->id]);
    $formerIssuer->forceFill(['email' => 'deleted+'.$formerIssuer->public_id.'@example.invalid'])->saveQuietly();
    $formerIssuer->delete();

    $createLesson = function (array $attribution) use ($active, $organisation, $company, $product, $source): AgentLesson {
        $id = (string) Str::uuid7();
        $proposal = Proposal::factory()->accepted()->create([
            'organisation_id' => $organisation->id, 'company_id' => $company->id, 'product_id' => $product->id,
            'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id, 'source_id' => $source->id,
            'proposed_by_principal_id' => $active->id, 'path' => AgentLessonService::path($id), 'stable_key' => $id,
            'body' => AgentLessonService::SHELL, 'decision_note' => 'Details from the original review.',
            ...$attribution,
        ]);
        $lesson = new AgentLesson;
        $lesson->forceFill([
            'id' => $id, 'organisation_id' => $organisation->id, 'product_id' => $product->id, 'source_id' => $source->id,
            'proposal_id' => $proposal->id, 'activity_type' => 'support', 'outcome_kind' => 'mistake',
            'situation' => 'Drafting a reply.', 'what_happened' => 'A check was missed.',
            'takeaway' => 'Check the applicable condition.', 'scope' => ['product_id' => $product->id],
            'expires_at' => now()->addDay(),
        ])->save();

        return $lesson;
    };

    $purged = [
        $createLesson(['proposed_by_principal_id' => $erased->id]),
        $createLesson(['decided_by_principal_id' => $erased->id]),
        $createLesson(['api_key_id' => $agentKey->id]),
        $createLesson(['api_key_id' => $issuedKey->id]),
    ];
    $retained = $createLesson([]);

    $this->artisan('instituta:backfill-account-erasure')->expectsOutput('Removed 4 lesson records.')->assertSuccessful();
    foreach ($purged as $lesson) {
        $this->assertDatabaseMissing('agent_lessons', ['id' => $lesson->id]);
        $this->assertDatabaseHas('proposals', ['id' => $lesson->proposal_id, 'decision_note' => null]);
    }
    $this->assertDatabaseHas('agent_lessons', ['id' => $retained->id]);
    $this->artisan('instituta:backfill-account-erasure')->expectsOutput('Removed 0 lesson records.')->assertSuccessful();
});
