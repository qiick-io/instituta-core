<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\Principal;
use App\Models\VaultVersion;

it('rejects malformed command IDs before querying', function (string $command, array $arguments, string $message): void {
    $this->expectsDatabaseQueryCount(0);

    $this->artisan($command, $arguments)->expectsOutput($message)->assertFailed();
})->with([
    'freeze' => ['instituta:freeze', ['vault' => 'invalid-id'], 'Vault version not found.'],
    'unfreeze' => ['instituta:unfreeze', ['freeze' => 'invalid-id'], 'Context freeze not found.'],
    'sync' => ['instituta:sync', ['source' => 'invalid-id'], 'Source not found.'],
    'webhook' => ['instituta:source:webhook', ['source' => 'invalid-id'], 'Source not found.'],
    'source registration' => ['instituta:source:add', ['name' => 'example', '--organisation' => 'invalid-id'], 'Organisation not found.'],
    'erasure' => ['instituta:erase', ['offboarding' => 'invalid-id'], 'Offboarding request not found.'],
    'quota' => ['instituta:quota:set', ['scope_type' => 'organisation', 'scope_id' => 'invalid-id', 'metric' => 'contract_calls', 'limit' => 1], 'Scope ID must be a UUID.'],
]);

it('rejects malformed freeze principal and scope selectors', function (string $option, string $message): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $vault = VaultVersion::factory()->create(['organisation_id' => $organisation->id]);
    $arguments = ['vault' => $vault->id, '--principal' => $principal->id, '--reason' => 'Incident'];
    $arguments[$option] = 'invalid-id';

    $this->artisan('instituta:freeze', $arguments)->expectsOutput($message)->assertFailed();
})->with([
    'principal' => ['--principal', 'Principal not found.'],
    'company' => ['--company', '--company and --product must be UUIDs when supplied.'],
    'product' => ['--product', '--company and --product must be UUIDs when supplied.'],
]);

it('rejects malformed source scope selectors', function (string $option): void {
    $organisation = Organisation::factory()->create();

    $this->artisan('instituta:source:add', ['name' => 'example', '--organisation' => $organisation->id, $option => 'invalid-id'])
        ->expectsOutput('--company-id and --product-id must be UUIDs when supplied.')
        ->assertFailed();
})->with(['--company-id', '--product-id']);
