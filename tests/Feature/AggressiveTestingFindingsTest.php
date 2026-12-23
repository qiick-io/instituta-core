<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;
use App\Models\UserGroup;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;

/** Regression tests for problems found by hands-on testing before 1.0. */
beforeEach(function (): void {
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->ownerPrincipal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
});

it('answers a list filter sent as an array without a server error', function (string $route, string $filter): void {
    $status = $this->actingAs($this->owner)->get(route($route, [$filter => ['x']]))->getStatusCode();

    expect($status)->toBeLessThan(500);
})->with([
    'gaps search' => ['review.gaps.index', 'search'],
    'proposals search' => ['review.proposals.index', 'search'],
    'explorer search' => ['explorer.index', 'search'],
    'graph area' => ['graph', 'area'],
    'resolved product' => ['resolved', 'product'],
    'activity event' => ['activity.index', 'event'],
    'agent calls date' => ['activity.agent-calls', 'date_from'],
]);

it('grants organisation access to a person whose two names each fill their column', function (): void {
    $person = User::factory()->create(['first_name' => str_repeat('W', 255), 'last_name' => str_repeat('L', 255)]);

    $principal = app(GrantOrganisationAccessAction::class)->execute($person, $this->organisation, RoleEnum::Member);

    // principals.name holds 255 characters: MySQL and PostgreSQL refuse a longer value (SQLite does not).
    expect(mb_strlen((string) $principal->name))->toBeLessThanOrEqual(255);
});

it('keeps the principal name in step with a renamed person', function (): void {
    $this->owner->update(['first_name' => 'Grace', 'last_name' => 'Hopper']);

    expect($this->ownerPrincipal->refresh()->name)->toBe('Grace Hopper');
});

it('refuses a name with control or text-direction characters', function (string $name): void {
    $this->actingAs($this->owner)->patch(route('profile.update'), ['first_name' => $name, 'email' => $this->owner->email, 'locale' => 'en', 'timezone' => 'UTC'])
        ->assertSessionHasErrors('first_name');
})->with(['right-to-left override' => "\u{202E}live", 'isolate' => "a\u{2066}b", 'NUL' => "a\0b"]);

it('accepts names in right-to-left and accented scripts', function (string $name): void {
    $this->actingAs($this->owner)->patch(route('profile.update'), ['first_name' => $name, 'email' => $this->owner->email, 'locale' => 'en', 'timezone' => 'UTC'])
        ->assertSessionHasNoErrors();
})->with(['محمد', 'Zoë', "O'Brien"]);

it('answers the second of two simultaneous creates with the message of the unique rule', function (string $model, string $route, string $field, array $input): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    grantInstanceSuperAdmin($this->owner);
    $isFirst = true;
    $model::creating(function (Model $record) use (&$isFirst): void {
        if ($isFirst) {
            $isFirst = false;
            $record->replicate()->saveQuietly();
        }
    });

    $this->actingAs($this->owner)->from('/')->post(route($route), $input)->assertRedirect('/')->assertSessionHasErrors($field);
})->with([
    'group name' => [UserGroup::class, 'groups.store', 'name', ['name' => 'Editors']],
    'client slug' => [Company::class, 'clients.store', 'slug', ['name' => 'Acme', 'slug' => 'acme']],
]);

it('records when and from where a person signed in', function (): void {
    $this->freezeSecond();
    $changedAt = $this->owner->refresh()->updated_at;

    $this->post(route('login.store'), ['email' => $this->owner->email, 'password' => 'password'], ['REMOTE_ADDR' => '203.0.113.7']);

    $this->assertAuthenticatedAs($this->owner);
    expect($this->owner->refresh()->last_login_at?->equalTo(now()))->toBeTrue()
        ->and($this->owner->last_login_ip)->toBe('203.0.113.7')
        ->and($this->owner->updated_at->equalTo($changedAt))->toBeTrue();
});
