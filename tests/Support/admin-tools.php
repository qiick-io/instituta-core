<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Tests\Support\McpOutputSchemaAssertions;

/* Shared by the tests of the admin tools (#789, #796). They set organisation, owner and plain in beforeEach. */

/** @param list<string> $scopes @param array<string, mixed> $overrides */
function adminKey(?User $creator = null, array $scopes = ['brain:read', 'admin:read'], array $overrides = []): string
{
    $creator ??= test()->owner;

    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => $creator->principals()->where('organisation_id', test()->organisation->id)->firstOrFail(),
        'name' => 'admin agent',
        'scopeType' => ScopeTypeEnum::Organisation,
        'scopeId' => test()->organisation->id,
        // Connected apps hold a guest role, so the creator's ownership is what counts.
        'role' => RoleEnum::Guest,
        'maxVisibility' => VisibilityEnum::Internal,
        'scopes' => $scopes,
        'createdBy' => $creator,
        ...$overrides,
    ])['plain'];
}

/** A key whose stored scopes were widened after it was issued, as no form allows. */
function forcedAdminKey(User $creator, array $overrides = [], string $scope = 'admin:read'): string
{
    $plain = adminKey($creator, ['brain:read'], $overrides);
    ApiKey::query()->latest('id')->firstOrFail()->forceFill(['scopes' => ['brain:read', $scope]])->save();

    return $plain;
}

/** @param array<string, mixed> $parameters */
function adminMcp(string $method, array $parameters = [], ?string $key = null, array $headers = []): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.($key ?? test()->plain),
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        ...$headers,
    ])->assertOk();
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function adminTool(array $arguments, ?string $key = null, string $tool = 'instituta_admin'): array
{
    $response = adminMcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $key);
    expect($response->json('result.isError'))->toBeFalse((string) $response->json('result.content.0.text'));
    McpOutputSchemaAssertions::fromDiscovery(adminMcp('tools/list', key: $key))->assertOutput($tool, $response);

    return $response->json('result.structuredContent');
}

/** @param array<string, mixed> $arguments */
function adminError(array $arguments, ?string $key = null, string $tool = 'instituta_admin'): string
{
    $response = adminMcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $key);
    expect($response->json('result.isError'))->toBeTrue();

    return (string) $response->json('result.content.0.text');
}

/** @return list<string> */
function adminToolNames(?string $key = null): array
{
    return array_column(adminMcp('tools/list', key: $key)->json('result.tools'), 'name');
}

/** A person with one grant in the organisation. @param array<string, mixed> $grant */
function adminPerson(array $grant): User
{
    $person = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => test()->organisation->id, 'user_id' => $person->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => test()->organisation->id, ...$grant]);

    return $person;
}

/** A key made by a super-admin who also owns the organisation. A super-admin holds no other application role. */
/** @param list<string> $scopes */
function superAdminKey(array $scopes = ['brain:read', 'admin:read']): string
{
    $person = adminPerson(['role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);

    return adminKey(grantInstanceSuperAdmin($person), $scopes, overrides: ['role' => RoleEnum::Owner, 'maxVisibility' => VisibilityEnum::Restricted]);
}
