<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Organisation;
use App\Models\Principal;

/**
 * A lone NUL byte (or any control character) in a free-text filter must fail with
 * 422, not slip past validation and reach PostgreSQL (which rejects it with a 500).
 */
beforeEach(function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $this->scope = $organisation->id;
    $this->headers = ['Authorization' => 'Bearer '.app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'reader',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    )['plain']];
});

function itemsQuery(string $filter, string $value): string
{
    return '/api/v1/items?'.http_build_query(['scope' => 'x', $filter => $value]);
}

it('rejects a lone NUL byte in the area and type filters with 422', function (): void {
    $this->getJson(itemsQuery('area', "\0"), $this->headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['area']);

    $this->getJson(itemsQuery('type', "\0"), $this->headers)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['type']);
});

it('rejects control characters that survive the trim middleware with 422', function (): void {
    foreach (["\x01", "\x7F", "ru\0les", "rules\x01here"] as $value) {
        $this->getJson(itemsQuery('area', $value), $this->headers)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['area']);
    }
});

it('rejects control characters in the free-text filters of the other list requests', function (): void {
    $cases = [
        ['/api/v1/search', ['scope' => 'x', 'q' => "teal\0", 'area' => 'rules']],
        ['/api/v1/search', ['scope' => 'x', 'q' => 'teal', 'mode' => "\x01"]],
        ['/api/v1/context', ['scope' => 'x', 'q' => "teal\0"]],
        ['/api/v1/changes', ['scope' => 'x', 'since' => "2026-01-01\0"]],
    ];

    foreach ($cases as [$path, $query]) {
        $this->getJson($path.'?'.http_build_query($query), $this->headers)
            ->assertStatus(422);
    }
});

it('never repeats an unknown query key in the refusal', function (string $path): void {
    $this->getJson($path.'?'.http_build_query(['scope' => 'x', 'q' => 'teal', 'password:hunter2-not-real' => "\0"]), $this->headers)
        ->assertStatus(422)
        ->assertJsonPath('message', 'A field contains control characters.')
        ->assertJsonValidationErrors(['query'])
        ->assertDontSee('hunter2');
})->with(['/api/v1/search', '/api/v1/items', '/api/v1/context', '/api/v1/changes']);

it('accepts clean filter values without a validation error', function (): void {
    $this->getJson('/api/v1/items?'.http_build_query(['scope' => $this->scope, 'area' => 'rules']), $this->headers)
        ->assertOk();

    $this->getJson('/api/v1/search?'.http_build_query(['scope' => $this->scope, 'q' => 'città']), $this->headers)
        ->assertOk();
});
