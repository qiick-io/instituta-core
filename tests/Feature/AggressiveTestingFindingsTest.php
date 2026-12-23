<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\User;
use App\Notifications\GapReportedNotification;
use App\Services\NotifyOrganisationUsersService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Failing tests for problems found by hands-on testing before 1.0. Each one fails on the current
 * code and passes once the problem is fixed.
 */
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

it('notifies owners about a gap without a query per organisation member', function (): void {
    Notification::fake();
    $gap = GapReport::query()->create([
        'organisation_id' => $this->organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation->value,
        'scope_id' => $this->organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Missing rollback steps',
        'reported_by_principal_id' => $this->ownerPrincipal->id,
    ]);
    $queriesFor = function () use ($gap): int {
        $count = 0;
        DB::listen(static function () use (&$count): void {
            $count++;
        });
        app(NotifyOrganisationUsersService::class)->notifyAboutGap($gap, new GapReportedNotification($gap));
        DB::getEventDispatcher()->forget(QueryExecuted::class);

        return $count;
    };

    $withOneMember = $queriesFor();
    foreach (User::factory()->count(20)->create() as $member) {
        app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);
    }
    $withTwentyOneMembers = $queriesFor();

    // Twenty more members who are not owners must not multiply the work of one gap report.
    expect($withTwentyOneMembers)->toBeLessThan($withOneMember + 20);
});
