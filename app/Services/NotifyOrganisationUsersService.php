<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\RoleEnum;
use App\Enums\GapReportStatusEnum;
use App\Jobs\NotifyOrganisationUsersJob;
use App\Models\ApiKey;
use App\Models\ContextFreeze;
use App\Models\GapReport;
use App\Models\GitCredential;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\FreezeActivatedNotification;
use App\Notifications\GapReportedNotification;
use App\Notifications\ProposalOpenedNotification;
use App\Notifications\ProposalResolvedNotification;
use App\Notifications\SyncFailedNotification;
use App\Notifications\SyncFinishedNotification;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Mcp\McpActingCredentialService;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Ramsey\Uuid\Uuid;

/**
 * Fans out a database notification to active users with a principal in an organisation.
 *
 * Perimeter scoping: only users bound to that organisation receive the event; never
 * cross-tenant. Company / product ids travel in the notification payload for links.
 */
final class NotifyOrganisationUsersService
{
    /**
     * @return Collection<int, User>
     */
    public function usersForOrganisation(string $organisationId): Collection
    {
        return $this->activeUsers($organisationId)->get();
    }

    /** @return Builder<User> */
    private function activeUsers(string $organisationId): Builder
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas(
                'principals',
                static function ($query) use ($organisationId): void {
                    $query->where('organisation_id', $organisationId)
                        ->whereNull('deactivated_at');
                },
            );
    }

    /**
     * Queues the announcement of a proposal to the people who can read the item it changes (#334): a
     * grant there whose areas and folders reach it. The title travels in the notification, so
     * someone limited to other areas must not get it. A proposal without an area takes the area
     * of the item it changes; when none is known, area-limited users are left out.
     */
    public function notifyAboutProposal(Proposal $proposal, ProposalOpenedNotification|ProposalResolvedNotification $notification): void
    {
        $this->queue($proposal->organisation_id, $notification);
    }

    /** Queues the notice for the same owners who can open the report in the review list. */
    public function notifyAboutGap(GapReport $gap, GapReportedNotification $notification): void
    {
        $this->queue($gap->organisation_id, $notification);
    }

    public function notifyAboutSource(Source $source, SyncFinishedNotification|SyncFailedNotification $notification): void
    {
        $this->queue($source->organisation_id, $notification);
    }

    public function notifyAboutFreeze(ContextFreeze $freeze): void
    {
        $this->queue($freeze->organisation_id, new FreezeActivatedNotification($freeze));
    }

    /**
     * No request waits for the fan-out.
     *
     * shortcut: each member's access takes about 0.1 s to check, so 3,000 members take minutes in the
     * worker. Check people with the same grants together when an organisation needs it faster.
     */
    private function queue(string $organisationId, Notification $notification): void
    {
        NotifyOrganisationUsersJob::dispatch($organisationId, $notification)->afterCommit();
    }

    /**
     * The next people to check, in id order. {@see deliver()} decides who may receive the event.
     *
     * @return list<int>
     */
    public function candidateIds(string $organisationId, Notification $notification, int $afterUserId, int $limit): array
    {
        $users = $this->activeUsers($organisationId)->where('users.id', '>', $afterUserId);

        if ($notification instanceof GapReportedNotification) {
            // Only owners can receive a gap report. This leaves out members without checking each one.
            app(BrainGrantService::class)->whereMayOwn($users, $organisationId);
        }

        return array_values($users->orderBy('users.id')->limit($limit)->pluck('users.id')->all());
    }

    /**
     * The people an earlier attempt did not reach, keyed by the id their notification will have.
     *
     * @param  list<int>  $userIds
     * @return array<string, int>
     */
    public function withoutDelivered(string $fanOutId, array $userIds): array
    {
        $pending = [];
        foreach ($userIds as $userId) {
            $pending[Uuid::uuid5($fanOutId, (string) $userId)->toString()] = $userId;
        }

        return array_diff_key($pending, DatabaseNotification::query()->useWritePdo()->whereKey(array_keys($pending))->pluck('id', 'id')->all());
    }

    /** Checks one person's access now, not when the batch was read, and stores their notification. */
    public function deliver(string $organisationId, int $userId, Notification $notification, string $notificationId): void
    {
        $user = $this->activeUsers($organisationId)->useWritePdo()->find($userId);

        if ($user === null || ! $this->canReceive($user, $notification)) {
            return;
        }

        $notification = clone $notification;
        $notification->id = $notificationId;
        $user->notifyNow($notification, ['database']);

        // Live updates keep their own job: a broadcast server that is down must not stop the others.
        $channels = method_exists($notification, 'via') ? (array) $notification->via($user) : [];
        if (in_array('broadcast', $channels, true)) {
            dispatch(new SendQueuedNotifications(new EloquentCollection([$user]), $notification, ['broadcast']));
        }
    }

    private function canReceive(User $user, Notification $notification): bool
    {
        return match (true) {
            $notification instanceof ProposalOpenedNotification,
            $notification instanceof ProposalResolvedNotification => $this->canReceiveProposal($user, $notification->proposal),
            $notification instanceof GapReportedNotification => $this->canReceiveGap($user, $notification->gapReport),
            $notification instanceof SyncFinishedNotification,
            $notification instanceof SyncFailedNotification => $this->canReceiveSource($user, $notification->source),
            $notification instanceof FreezeActivatedNotification => true,
            default => false,
        };
    }

    private function canReceiveProposal(User $user, Proposal $proposal): bool
    {
        $principal = $user->principals()->active()->where('organisation_id', $proposal->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->first();
        $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, $proposal->scope_type, $proposal->scope_id);

        return $perimeter !== null && app(BrainPerimeterActorResolverService::class)->forRecipient(
            $user,
            fn (): bool => app(BrainPerimeterQueryService::class)->canReadProposal($perimeter, $proposal),
        );
    }

    public function canReceiveGap(User $user, GapReport $gap): bool
    {
        $principal = $user->principals()->active()->where('organisation_id', $gap->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->first();
        $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, $gap->scope_type, $gap->scope_id);

        return $user->is_active && $perimeter?->role === RoleEnum::Owner
            && app(BrainPerimeterActorResolverService::class)->forRecipient(
                $user,
                fn (): bool => app(GapReportQueryService::class)->findInPerimeter($perimeter, $gap->id) !== null,
            );
    }

    private function canReceiveSource(User $user, Source $source): bool
    {
        $principal = $user->principals()->active()->where('organisation_id', $source->organisation_id)
            ->where('type', Principal::HUMAN_TYPE)->first();
        $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, $source->scope_type, $source->scopeId());

        return $perimeter !== null && app(BrainPerimeterActorResolverService::class)->forRecipient(
            $user,
            fn (): bool => app(BrainSourcesService::class)->canView($source, $perimeter),
        );
    }

    /**
     * Recheck restricted details at display time, including notifications stored before scope checks.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function visiblePayload(User $user, array $data): array
    {
        $type = $data['type'] ?? null;
        if ($type === 'gap_answered') {
            return $this->visibleGapAnswer($user, $data);
        }

        $canRead = match ($type) {
            'gap_reported' => is_string($data['gap_report_id'] ?? null)
                && ($gap = GapReport::query()->find($data['gap_report_id'])) instanceof GapReport
                && $this->canReceiveGap($user, $gap),
            'sync_finished', 'sync_failed' => is_string($data['source_id'] ?? null)
                && ($source = Source::query()->find($data['source_id'])) instanceof Source
                && $this->canReceiveSource($user, $source),
            'api_key_expiring' => is_string($data['api_key_id'] ?? null)
                && ($key = ApiKey::query()->find($data['api_key_id'])) instanceof ApiKey
                && Gate::forUser($user)->allows('view', $key),
            'git_credential_expiring' => is_string($data['git_credential_id'] ?? null)
                && ($credential = GitCredential::query()->find($data['git_credential_id'])) instanceof GitCredential
                && Gate::forUser($user)->allows('view', $credential),
            default => true,
        };
        if ($type === 'freeze_activated') {
            unset($data['reason']);
        }

        return $canRead ? $data : ['type' => $type];
    }

    /**
     * The answer stays on the gap and is read through the reporter's current grants.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function visibleGapAnswer(User $user, array $data): array
    {
        $gap = is_string($data['gap_report_id'] ?? null) ? GapReport::query()->find($data['gap_report_id']) : null;
        if ($gap === null || $gap->status !== GapReportStatusEnum::Answered || ! $user->is_active
            || ! $user->principals()->active()->whereKey($gap->reported_by_principal_id)->exists()) {
            return [];
        }

        $perimeter = app(McpActingCredentialService::class)
            ->perimeterOf($user, $gap->organisation_id, $gap->scope_type, $gap->scope_id);
        if ($perimeter === null) {
            return [];
        }

        $answer = app(BrainPerimeterActorResolverService::class)->forRecipient($user, fn (): ?string => app(GapReportQueryService::class)
            ->findInPerimeter($perimeter, $gap->id) === null ? null : app(GapReplyAudienceService::class)->answerFor($gap, $perimeter));

        return $answer === null ? [] : [...$data, 'title' => $answer];
    }

    /**
     * Notify the organisation's active users who can receive the event.
     *
     * @param  (Closure(User): bool)|null  $canReceive
     */
    public function notify(string $organisationId, Notification $notification, ?Closure $canReceive = null): int
    {
        $users = $this->usersForOrganisation($organisationId)->filter($canReceive);

        foreach ($users as $user) {
            $user->notify($notification);
        }

        return $users->count();
    }
}
