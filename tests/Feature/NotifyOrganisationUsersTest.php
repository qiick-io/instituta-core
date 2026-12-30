<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Jobs\NotifyOrganisationUsersJob;
use App\Models\ContextFreeze;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use App\Notifications\GapReportedNotification;
use App\Notifications\ProposalOpenedNotification;
use App\Notifications\SyncFinishedNotification;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\NotifyOrganisationUsersService;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\Access\Enums\GrantSubjectEnum;

test('users for organisation excludes inactive users and deactivated principals', function () {
    $organisation = Organisation::factory()->create();

    $active = User::factory()->create(['is_active' => true]);
    $inactive = User::factory()->inactive()->create();
    $deactivatedPrincipalUser = User::factory()->create(['is_active' => true]);

    Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => $active->id,
    ]);
    Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => $inactive->id,
    ]);
    Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => $deactivatedPrincipalUser->id,
        'deactivated_at' => now(),
    ]);

    $users = app(NotifyOrganisationUsersService::class)
        ->usersForOrganisation($organisation->id);

    expect($users->pluck('id')->all())->toBe([$active->id]);
});

/** A gap report in the organisation, reported by one of its owners. */
function gapForFanOut(Organisation $organisation, Principal $reporter): GapReport
{
    return GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation->value,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Missing rollback steps',
        'reported_by_principal_id' => $reporter->id,
    ]);
}

function ownerPrincipal(Organisation $organisation, RoleEnum $role = RoleEnum::Owner): Principal
{
    return app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, $role);
}

it('notifies owners about a gap without a query per organisation member', function (): void {
    $organisation = Organisation::factory()->create();
    $gap = gapForFanOut($organisation, ownerPrincipal($organisation));
    $queriesFor = function () use ($gap): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(NotifyOrganisationUsersService::class)->notifyAboutGap($gap, new GapReportedNotification($gap));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $withOneMember = $queriesFor();
    foreach (range(1, 20) as $ignored) {
        ownerPrincipal($organisation, RoleEnum::Member);
    }

    expect($queriesFor())->toBe($withOneMember);
});

it('only queues the fan-out of a proposal, a gap, a source and a freeze', function (): void {
    Queue::fake();
    $organisation = Organisation::factory()->create();
    $gap = gapForFanOut($organisation, ownerPrincipal($organisation));
    $proposal = Proposal::factory()->create(['organisation_id' => $organisation->id]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $freeze = new ContextFreeze(['organisation_id' => $organisation->id]);
    $notifier = app(NotifyOrganisationUsersService::class);

    DB::enableQueryLog();
    $notifier->notifyAboutGap($gap, new GapReportedNotification($gap));
    $notifier->notifyAboutProposal($proposal, new ProposalOpenedNotification($proposal));
    $notifier->notifyAboutSource($source, new SyncFinishedNotification($source, 1));
    $notifier->notifyAboutFreeze($freeze);

    expect(DB::getQueryLog())->toBe([]);
    Queue::assertPushed(NotifyOrganisationUsersJob::class, 4);
});

it('reaches an owner through a group and gives every owner one notification however often the job runs', function (): void {
    $organisation = Organisation::factory()->create();
    $direct = ownerPrincipal($organisation);
    $member = ownerPrincipal($organisation, RoleEnum::Member);
    $grouped = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $group = UserGroup::factory()->create(['organisation_id' => $organisation->id]);
    writeGroupFixture($group, fn ($write) => $write->addMember($group, User::query()->findOrFail($grouped->user_id), isProvisioning: true));
    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Group, $group->public_id, $organisation->id,
        new BrainGrantData($organisation->id, ScopeTypeEnum::Organisation, RoleEnum::Owner, VisibilityEnum::Restricted), isProvisioning: true,
    ));
    $gap = gapForFanOut($organisation, $direct);
    $job = new NotifyOrganisationUsersJob($organisation->id, new GapReportedNotification($gap));

    $job->handle(app(NotifyOrganisationUsersService::class));
    $direct->user->notifications()->delete();
    $job->handle(app(NotifyOrganisationUsersService::class));
    $job->handle(app(NotifyOrganisationUsersService::class));

    expect($direct->user->notifications()->count())->toBe(1)
        ->and($grouped->user->notifications()->count())->toBe(1)
        ->and($member->user->notifications()->count())->toBe(0);
});

it('checks access when it delivers, not when it reads the batch', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = ownerPrincipal($organisation);
    $gap = gapForFanOut($organisation, $owner);
    $owner->user->forceFill(['is_active' => false])->save();

    app(NotifyOrganisationUsersService::class)->deliver($organisation->id, $owner->user_id, new GapReportedNotification($gap), Str::uuid7()->toString());

    expect($owner->user->notifications()->count())->toBe(0);
});

it('continues after the last person of the job before it', function (): void {
    $organisation = Organisation::factory()->create();
    [$first, $second] = [ownerPrincipal($organisation), ownerPrincipal($organisation)];
    $gap = gapForFanOut($organisation, $first);

    (new NotifyOrganisationUsersJob($organisation->id, new GapReportedNotification($gap), afterUserId: $first->user_id))
        ->handle(app(NotifyOrganisationUsersService::class));

    expect($first->user->notifications()->count())->toBe(0)
        ->and($second->user->notifications()->count())->toBe(1);
});

it('sends the live update as its own job with the id of the stored notification', function (): void {
    Queue::fake();
    config(['broadcasting.default' => 'reverb']);
    $organisation = Organisation::factory()->create();
    $owner = ownerPrincipal($organisation);
    $gap = gapForFanOut($organisation, $owner);

    (new NotifyOrganisationUsersJob($organisation->id, new GapReportedNotification($gap)))->handle(app(NotifyOrganisationUsersService::class));

    $stored = $owner->user->notifications()->sole();
    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->channels === ['broadcast']
        && $job->notification->id === $stored->id && $job->notifiables->sole()->is($owner->user));
});
