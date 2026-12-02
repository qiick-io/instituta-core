<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Principal;
use App\Models\Proposal;
use App\Models\User;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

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
                    ->restrict(Proposal::query(), $perimeter)->whereKey($proposal->id)->exists());
            });

        foreach ($users as $user) {
            $user->notify($notification);
        }

        return $users->count();
    }

    /**
     * Notify every active user with a principal in the organisation.
     */
    public function notify(string $organisationId, Notification $notification): int
    {
        $users = $this->usersForOrganisation($organisationId);

        foreach ($users as $user) {
            $user->notify($notification);
        }

        return $users->count();
    }
}
