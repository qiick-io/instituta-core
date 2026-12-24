<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Models\Organisation;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/** An agent asks for more trust and less visibility. */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en']);
    $principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $organisation->id);
    $this->native = app(ProvisionNativeSourceAction::class)->execute($organisation, $this->owner);
    $this->native->forceFill(['trust_level' => TrustLevelEnum::Reference, 'maximum_trust_level' => TrustLevelEnum::Reference])->save();
    $key = app(CreateApiKeyAction::class)->execute(
        $principal, 'Source agent', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value],
    )['plain'];
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_source_update',
        'arguments' => ['source_id' => $this->native->id, 'trust_level' => 'authoritative', 'default_visibility' => 'restricted'],
    ]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key])
        ->assertJsonPath('result.structuredContent.pending_confirmation', ['trust', 'visibility']);
    app('request')->attributes->remove('instituta.api_key');
});

it('asks for the source name only in the confirmation of a trust request', function (string $scheme): void {
    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner);
    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSee('Set source trust to Rules to follow')
        ->assertSee('Set source visibility to Restricted')
        ->assertNotPresent('input[name="source_name_confirmation"]')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'policy-requests-'.$scheme)
        ->click('button[aria-label^="Apply request: Set source trust"]')
        ->assertDisabled('[data-test="confirm-destructive"]')
        ->fill('[data-test="confirm-destructive-typed"]', $this->native->name)
        ->assertEnabled('[data-test="confirm-destructive"]')
        ->screenshot(false, 'policy-confirm-'.$scheme)
        ->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentityStrongly($page, $code);
    $page->waitForText('Source policy decision saved.')->assertNoJavaScriptErrors();

    expect($this->native->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative);
})->with(['light', 'dark']);

it('rejects a request without the name dialog', function (): void {
    $this->actingAs($this->owner);
    $page = visit(route('review.proposals.index', absolute: false))
        ->click('button[aria-label^="Reject request: Set source visibility"]');
    confirmBrowserIdentity($page)->waitForText('Source policy decision saved.')
        ->assertDontSee('Set source visibility to Restricted')
        ->assertSee('Set source trust to Rules to follow')
        ->assertNoJavaScriptErrors();

    expect(SourcePolicyRequest::query()->sole()->kind)->toBe('trust')
        ->and($this->native->refresh()->default_visibility)->not->toBe(VisibilityEnum::Restricted);
});
