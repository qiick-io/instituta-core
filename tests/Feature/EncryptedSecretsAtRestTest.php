<?php

declare(strict_types=1);

use App\Models\Source;
use App\Models\User;
use App\Services\SourceWebhookService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Fleet core hardening: secrets at rest use Laravel encryption (encrypted cast or Fortify).
 */
it('stores webhook verifiers encrypted and refuses a verifier copied into another source channel', function (): void {
    $source = Source::factory()->create();
    $other = Source::factory()->create();
    $webhooks = app(SourceWebhookService::class);
    $secret = $webhooks->rotateSecret($source);
    $webhooks->rotateSecret($other);
    $raw = DB::table('connector_channels')->where('source_id', $source->id)->value('verification_config_ciphertext');
    $signature = 'sha256='.hash_hmac('sha256', 'fixture body', $secret);

    DB::table('connector_channels')->where('source_id', $other->id)->update(['verification_config_ciphertext' => $raw]);

    expect($raw)->toBeString()->not->toContain($secret)
        ->and($webhooks->isSignatureValid($source, 'fixture body', $signature))->toBeTrue()
        ->and($webhooks->isSignatureValid($other, 'fixture body', $signature))->toBeFalse();
});

it('stores fortify two-factor secrets encrypted at rest', function (): void {
    $user = User::factory()->withTwoFactor()->create();

    $rawSecret = DB::table('users')->where('id', $user->id)->value('two_factor_secret');
    $rawCodes = DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');

    expect($rawSecret)->not->toBe('secret')
        ->and($rawSecret)->not->toBeNull()
        ->and(Crypt::decrypt($rawSecret))->toBe('secret')
        ->and($rawCodes)->not->toBeNull()
        ->and($rawCodes)->not->toContain('recovery-code-1');
});
