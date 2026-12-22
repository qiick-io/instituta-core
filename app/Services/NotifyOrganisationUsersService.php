<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\GitCredential;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use Closure;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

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
        return User::query()
            ->where('is_active', true)
            ->whereHas(
                'principals',
                static function ($query) use ($organisationId): void {
                    $query->where('organisation_id', $organisationId)
                        ->whereNull('deactivated_at');
                },
            )
            ->get();
    }

    /**
     * Notify the users of the organisation who can read the item a proposal changes (#334): a
     * grant there whose areas and folders reach it. The title travels in the notification, so
     * someone limited to other areas must not get it. A proposal without an area takes the area
     * of the item it changes; when none is known, area-limited users are left out.
     */
    public function notifyAboutProposal(Proposal $proposal, Notification $notification): int
    {
        $users = $this->usersForOrganisation($proposal->organisation_id)
            ->filter(function (User $user) use ($proposal): bool {
                $principal = $user->principals()->active()->where('organisation_id', $proposal->organisation_id)->where('type', Principal::HUMAN_TYPE)->first();
                $perimeter = $principal === null ? null : app(BrainRequestScopeService::class)->forScope($principal, $proposal->scope_type, $proposal->scope_id);

                return $perimeter !== null && app(BrainPerimeterActorResolverService::class)->forRecipient($user, fn (): bool => app(BrainPerimeterQueryService::class)
                    ->canReadProposal($perimeter, $proposal) && app(GapDraftPolicyService::class)->hasReadableEvidence($perimeter, $proposal));
            });

        foreach ($users as $user) {
            $user->notify($notification);
        }

        return $users->count();
    }

    /** Notify the same owners who can open the report in the review list. */
    public function notifyAboutGap(GapReport $gap, Notification $notification): void
    {
        foreach ($this->usersForOrganisation($gap->organisation_id) as $user) {
            if ($this->canReceiveGap($user, $gap)) {
                $user->notify($notification);
            }
        }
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

    public function notifyAboutSource(Source $source, Notification $notification): void
    {
        $this->notify($source->organisation_id, $notification, fn (User $user): bool => $this->canReceiveSource($user, $source));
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
