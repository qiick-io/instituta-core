<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('erases owned key data and removes only the account attribution and known identifiers from shared keys', function (): void {
    useSharedLockStore();
    $person = User::factory()->create(['first_name' => 'Morgan', 'last_name' => 'Lane', 'email' => 'morgan@example.com', 'last_login_ip' => '203.0.113.15']);
    $owner = Principal::factory()->create(['user_id' => $person->id]);
    $other = User::factory()->create();
    $otherOwner = Principal::factory()->create(['user_id' => $other->id]);
    $owned = ApiKey::factory()->create(['owner_principal_id' => $owner->id, 'created_by' => $person->id, 'name' => 'Morgan’s key', 'description' => 'A laptop', 'last_used_ip' => '203.0.113.15']);
    $description = 'Morgan Lane | MORGAN@EXAMPLE.COM | 203.0.113.15 | '.strtoupper($owned->id).' | team.morgan@example.com | 203.0.113.150 | '.$other->public_id;
    $shared = ApiKey::factory()->create([
        'owner_principal_id' => $otherOwner->id,
        'created_by' => $person->id,
        'name' => 'Operations key',
        'description' => $description,
        'metadata' => ['onboarding' => ['contact' => 'morgan@example.com', 'label' => 'Morgan Lane']],
    ]);
    $revoked = ApiKey::factory()->revoked()->create([
        'owner_principal_id' => $otherOwner->id,
        'created_by' => $other->id,
        'revoked_by' => $person->id,
        'revocation_note' => 'Rotated during maintenance',
    ]);
    $unlinked = ApiKey::factory()->create(['owner_principal_id' => $otherOwner->id, 'created_by' => $other->id, 'description' => $description]);
    $unlinkedValues = $unlinked->refresh()->getRawOriginal();

    app(DeleteUserAction::class)->execute($person);

    expect($owned->refresh()->revoked_at)->not->toBeNull()
        ->and($owned->revocation_reason)->toBe('system')
        ->and($owned->revoked_by)->toBeNull()
        ->and($owned->name)->toBe('Deleted key '.$person->public_id)
        ->and($owned->description)->toBeNull()
        ->and($owned->last_used_ip)->toBeNull()
        ->and($owned->created_by)->toBeNull()
        ->and($shared->refresh()->created_by)->toBeNull()
        ->and($shared->revoked_at)->toBeNull()
        ->and($shared->description)->toBe('Morgan Lane | * | * | * | team.morgan@example.com | 203.0.113.150 | '.$other->public_id)
        ->and($shared->metadata)->toBe(['onboarding' => ['contact' => '*', 'label' => 'Morgan Lane']])
        ->and($revoked->refresh()->created_by)->toBe($other->id)
        ->and($revoked->revoked_by)->toBeNull()
        ->and(DB::table('api_keys')->where('id', $revoked->id)->value('revocation_note'))->toBeNull()
        ->and($unlinked->refresh()->getRawOriginal())->toEqual($unlinkedValues);
});
