<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use Illuminate\Support\Facades\DB;

/** An account with a key held by an agent it owns, and one audit row per way a row can be theirs. */
beforeEach(function (): void {
    useSharedLockStore();
    $this->organisation = Organisation::factory()->create();
    $this->person = User::factory()->create(['first_name' => 'Zelda', 'last_name' => 'Quill', 'email' => 'zelda.quill@example.com', 'username' => 'zeldaquill']);
    $principal = Principal::factory()->create(['user_id' => $this->person->id, 'organisation_id' => $this->organisation->id, 'name' => 'Zelda Quill']);
    $agent = Principal::factory()->create(['user_id' => null, 'type' => 'agent', 'owner_principal_id' => $principal->id, 'organisation_id' => $this->organisation->id]);
    $this->agentKey = ApiKey::factory()->create(['owner_principal_id' => $agent->id, 'organisation_id' => $this->organisation->id, 'created_by' => $this->person->id]);
    $this->other = User::factory()->create();

    activity('ai')->causedBy($this->person)->event('legacy prompt')->withProperties(['organisation_id' => $this->organisation->id, 'prompt' => 'My salary is secret'])->log('legacy prompt');
    app(ActivityEventLoggerService::class)->logDurably('settings', 'durable', 'Changed by Zelda Quill', $this->person, ['organisation_id' => $this->organisation->id, 'last_login_ip' => '203.0.113.9']);
    request()->attributes->set('instituta.api_key', $this->agentKey);
    activity('brain')->event('agent')->withProperties(['organisation_id' => $this->organisation->id, 'note' => 'for zelda.quill@example.com'])->log('agent');
    request()->attributes->remove('instituta.api_key');
    activity('default')->causedBy($this->other)->event('other')->withProperties(['name' => 'Someone Else'])->log('other');
    activity('default')->causedBy($this->person)->event('held')->withProperties(['email' => 'zelda.quill@example.com'])->log('held');
    DB::table('activity_log')->where('event', 'held')->update(['retain_until' => now('UTC')->addYear()]);
});

it('erases a person from sealed activity, leaves legal holds alone and keeps the chains verifiable', function (): void {
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $row = static fn (string $event): object => DB::table('activity_log')->where('event', $event)->sole();
    $held = $row('held');
    $other = $row('other');
    expect($held->content_hash)->not->toBeNull()
        ->and($row('durable')->chain_key)->toBe($this->organisation->id)
        ->and($row('agent')->owner_principal_public_id)->not->toBeNull();

    app(DeleteUserAction::class)->execute($this->person);

    expect($row('held'))->toEqual($held)->and($row('other'))->toEqual($other);

    $erased = DB::table('activity_log')->whereNotIn('event', ['held', 'other'])->get();
    foreach (['Zelda', 'zeldaquill', 'zelda.quill', 'My salary is secret', '203.0.113.9'] as $value) {
        expect($erased->toJson())->not->toContain($value);
    }
    expect($row('legacy prompt')->anonymised_at)->not->toBeNull()
        ->and(json_decode($row('agent')->properties, true)['api_key_prefix'])->toBe('erased')
        ->and(DB::table('activity_log')->where('is_erasure_record', true)->count())->toBe(1);

    $this->artisan('audit:verify')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('erases an entry with the account backfill once its legal hold has ended', function (): void {
    app(DeleteUserAction::class)->execute($this->person);
    expect(Activity::query()->where('event', 'held')->sole()->properties['email'])->toBe('zelda.quill@example.com');

    DB::table('activity_log')->where('event', 'held')->update(['retain_until' => now('UTC')->subDay()]);
    $this->artisan('instituta:backfill-account-erasure')->expectsOutput('Scrubbed 1 activity entries.')->assertSuccessful();
    $this->artisan('instituta:backfill-account-erasure')->expectsOutput('Scrubbed 0 activity entries.')->assertSuccessful();

    expect(Activity::query()->where('event', 'held')->sole()->properties['email'])->toBe('erased');
});
